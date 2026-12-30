<?php

declare(strict_types=1);

namespace Fedijet\Repo;

use Fedijet\Db\Connection;

final class MediaRepo
{
    private const int MAX_BYTES = 16777216; // 16 MiB per file

    public function __construct(private readonly Connection $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->queryOne(
            'SELECT id, domain_id, account_id, status_id, file_name, mime_type, byte_size, description, created_at, remote_url, meta
             FROM media WHERE id = :i',
            ['i' => $id]
        );
    }

    public function data(int $id): ?string
    {
        $row = $this->db->queryOne('SELECT data, remote_url, cached_at FROM media WHERE id = :i', ['i' => $id]);
        if ($row === null) {
            return null;
        }
        /** @var string $data */
        $data = is_resource($row['data']) ? stream_get_contents($row['data']) : $row['data'];
        if ($row['remote_url'] === null) {
            return $data;
        }
        $ttlHours = $this->setting('media.proxy_cache_ttl_hours', 720);
        $expired = $ttlHours > 0
            && $row['cached_at'] !== null
            && (new \DateTimeImmutable((string) $row['cached_at'])) < (new \DateTimeImmutable('now'))->modify("-{$ttlHours} hours");
        if ($data !== '' && !$expired) {
            return $data;
        }
        // Remote attachment: fetch through this server (proxying also
        // helps with hotlink protection) and cache for next time.
        $res = \Fedijet\Fed\Http::send('GET', (string) $row['remote_url'], ['Accept' => '*/*']);
        if ($res['status'] !== 200 || $res['body'] === '') {
            return $data !== '' ? $data : null;
        }
        $this->db->execute(
            "UPDATE media SET data = decode(:d, 'hex'), byte_size = :b, cached_at = now() WHERE id = :i",
            ['d' => bin2hex($res['body']), 'b' => strlen($res['body']), 'i' => $id]
        );
        $this->enforceCacheBudget();

        return $res['body'];
    }

    /**
     * Keeps the proxy cache within media.proxy_cache_max_mb by resetting
     * the oldest cached remote attachments (they refetch on next view).
     */
    private function enforceCacheBudget(): void
    {
        $maxMb = $this->setting('media.proxy_cache_max_mb', 512);
        if ($maxMb <= 0) {
            return;
        }
        $budget = $maxMb * 1024 * 1024;
        $used = 0;
        $evict = [];
        $rows = $this->db->query(
            "SELECT id, byte_size FROM media
             WHERE remote_url IS NOT NULL AND byte_size > 0 AND cached_at IS NOT NULL
             ORDER BY cached_at DESC"
        );
        foreach ($rows as $r) {
            $used += (int) $r['byte_size'];
            if ($used > $budget) {
                $evict[] = (int) $r['id'];
            }
        }
        foreach ($evict as $evictId) {
            $this->db->execute(
                "UPDATE media SET data = '', byte_size = 0, cached_at = NULL WHERE id = :i",
                ['i' => $evictId]
            );
        }
        if ($evict !== []) {
            \Fedijet\Log\Log::info('media: proxy cache over budget, evicted', ['count' => count($evict)]);
        }
    }

    /** Reads a global setting without the repo needing DomainRepo. */
    private function setting(string $key, mixed $default): mixed
    {
        $row = $this->db->queryOne('SELECT value FROM config WHERE domain_id = 0 AND key = :k', ['k' => $key]);
        if ($row === null) {
            return $default;
        }
        $decoded = json_decode((string) $row['value'], true);

        return is_numeric($decoded) ? (int) $decoded : $default;
    }

    public function ingestRemote(int $domainId, int $accountId, ?int $statusId, string $url, string $mimeType, ?string $description): int
    {
        $this->db->execute(
            "INSERT INTO media (domain_id, account_id, status_id, file_name, mime_type, byte_size, description, data, remote_url)
             VALUES (:d, :a, :s, :f, :m, 0, :c, '', :u)",
            [
                'd' => $domainId,
                'a' => $accountId,
                's' => $statusId,
                'f' => basename(parse_url($url, PHP_URL_PATH) ?: 'remote') ?: 'remote',
                'm' => $mimeType !== '' ? $mimeType : 'application/octet-stream',
                'c' => $description,
                'u' => $url,
            ]
        );

        return (int) $this->db->queryOne('SELECT max(id) FROM media WHERE remote_url = :u', ['u' => $url])['max'];
    }

    public function upload(int $domainId, int $accountId, string $tmpPath, string $fileName, string $mimeType, ?string $description): int
    {
        $size = (int) filesize($tmpPath);
        if ($size < 1 || $size > self::MAX_BYTES) {
            throw new \InvalidArgumentException('File must be between 1 byte and 16 MiB.');
        }
        $allowed = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'video/mp4', 'audio/mpeg', 'audio/ogg'];
        if (!in_array(strtolower($mimeType), $allowed, true)) {
            throw new \InvalidArgumentException('Unsupported media type.');
        }
        $data = file_get_contents($tmpPath);
        if ($data === false) {
            throw new \RuntimeException('Cannot read uploaded file.');
        }
        $meta = new \stdClass();
        if (str_starts_with($mimeType, 'image/')) {
            $dims = @getimagesize($tmpPath);
            if (is_array($dims) && ($dims[0] ?? 0) > 0 && ($dims[1] ?? 0) > 0) {
                $meta = (object) ['original' => (object) [
                    'width' => (int) $dims[0],
                    'height' => (int) $dims[1],
                    'size' => $dims[0] . 'x' . $dims[1],
                    'aspect' => (int) $dims[1] === 0 ? 1 : round($dims[0] / $dims[1], 6),
                ]];
            }
        }
        $this->db->execute(
            "INSERT INTO media (domain_id, account_id, file_name, mime_type, byte_size, description, data, meta)
             VALUES (:d, :a, :f, :m, :s, :c, decode(:data, 'hex'), :meta)",
            ['d' => $domainId, 'a' => $accountId, 'f' => mb_substr($fileName, 0, 255), 'm' => $mimeType, 's' => $size, 'c' => $description, 'data' => bin2hex($data), 'meta' => json_encode($meta, JSON_UNESCAPED_SLASHES)]
        );

        return $this->db->lastInsertId('media_id_seq');
    }

    public function attach(int $mediaId, int $accountId, ?int $statusId): void
    {
        $this->db->execute(
            'UPDATE media SET status_id = :s WHERE id = :m AND account_id = :a',
            ['s' => $statusId, 'm' => $mediaId, 'a' => $accountId]
        );
    }

    public function setDescription(int $mediaId, int $accountId, string $description): void
    {
        $this->db->execute(
            'UPDATE media SET description = :c WHERE id = :m AND account_id = :a',
            ['c' => mb_substr($description, 0, 1000), 'm' => $mediaId, 'a' => $accountId]
        );
    }

    /** @return array<int, array<string, mixed>> */
    public function forStatus(int $statusId): array
    {
        return $this->db->query(
            'SELECT id, domain_id, account_id, status_id, file_name, mime_type, byte_size, description, created_at, remote_url, meta
             FROM media WHERE status_id = :s ORDER BY id',
            ['s' => $statusId]
        );
    }
}
