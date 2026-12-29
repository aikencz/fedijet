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
            'SELECT id, domain_id, account_id, status_id, file_name, mime_type, byte_size, description, created_at
             FROM media WHERE id = :i',
            ['i' => $id]
        );
    }

    public function data(int $id): ?string
    {
        $row = $this->db->queryOne('SELECT data, remote_url FROM media WHERE id = :i', ['i' => $id]);
        if ($row === null) {
            return null;
        }
        /** @var string $data */
        $data = is_resource($row['data']) ? stream_get_contents($row['data']) : $row['data'];
        if ($data === '' && $row['remote_url'] !== null) {
            // Remote attachment: fetch once through this server (proxying
            // also helps with hotlink protection) and cache for next time.
            $res = \Fedijet\Fed\Http::send('GET', (string) $row['remote_url'], ['Accept' => '*/*']);
            if ($res['status'] === 200 && $res['body'] !== '') {
                $this->db->execute(
                    "UPDATE media SET data = decode(:d, 'hex'), byte_size = :b WHERE id = :i",
                    ['d' => bin2hex($res['body']), 'b' => strlen($res['body']), 'i' => $id]
                );

                return $res['body'];
            }

            return null;
        }

        return $data;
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
        $this->db->execute(
            'INSERT INTO media (domain_id, account_id, file_name, mime_type, byte_size, description, data)
             VALUES (:d, :a, :f, :m, :s, :c, decode(:data, \'hex\'))',
            ['d' => $domainId, 'a' => $accountId, 'f' => mb_substr($fileName, 0, 255), 'm' => $mimeType, 's' => $size, 'c' => $description, 'data' => bin2hex($data)]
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
            'SELECT id, domain_id, account_id, status_id, file_name, mime_type, byte_size, description, created_at, remote_url
             FROM media WHERE status_id = :s ORDER BY id',
            ['s' => $statusId]
        );
    }
}
