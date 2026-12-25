<?php

declare(strict_types=1);

namespace Fedijet\Repo;

use Fedijet\Db\Connection;

final class DomainRepo
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return array{id: int, host: string, disabled: bool}|null */
    public function findByHost(string $host): ?array
    {
        $row = $this->db->queryOne('SELECT id, host, disabled FROM domains WHERE host = :h', ['h' => $host]);
        if ($row === null) {
            return null;
        }

        return ['id' => (int) $row['id'], 'host' => (string) $row['host'], 'disabled' => (bool) $row['disabled']];
    }

    public function find(int $id): ?array
    {
        $row = $this->db->queryOne('SELECT id, host, disabled FROM domains WHERE id = :i', ['i' => $id]);
        if ($row === null) {
            return null;
        }

        return ['id' => (int) $row['id'], 'host' => (string) $row['host'], 'disabled' => (bool) $row['disabled']];
    }

    public function add(string $host): int
    {
        $host = strtolower(trim($host));
        if ($host === '' || !preg_match('/^[a-z0-9.-]+$/D', $host)) {
            throw new \InvalidArgumentException('Invalid domain host.');
        }
        if ($this->findByHost($host) !== null) {
            throw new \InvalidArgumentException("Domain {$host} already exists.");
        }
        $this->db->execute('INSERT INTO domains (host) VALUES (:h)', ['h' => $host]);

        return $this->db->lastInsertId('domains_id_seq');
    }

    /** @return array<int, array{id: int, host: string, disabled: bool}> */
    public function all(): array
    {
        $rows = $this->db->query('SELECT id, host, disabled FROM domains ORDER BY host');

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'host' => (string) $r['host'],
            'disabled' => (bool) $r['disabled'],
        ], $rows);
    }

    public function getSetting(?int $domainId, string $key, mixed $default = null): mixed
    {
        $row = $domainId === null
            ? $this->db->queryOne('SELECT value FROM config WHERE domain_id IS NULL AND key = :k', ['k' => $key])
            : $this->db->queryOne('SELECT value FROM config WHERE domain_id = :d AND key = :k', ['d' => $domainId, 'k' => $key]);
        if ($row !== null) {
            return json_decode((string) $row['value'], true);
        }
        if ($domainId !== null) {
            return $this->getSetting(null, $key, $default);
        }

        return $default;
    }

    public function setSetting(?int $domainId, string $key, mixed $value): void
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->db->execute(
            'INSERT INTO config (domain_id, key, value) VALUES (:d, :k, :v::jsonb)
             ON CONFLICT (domain_id, key) DO UPDATE SET value = excluded.value',
            ['d' => $domainId, 'k' => $key, 'v' => $json]
        );
    }

    public function settingOrDefault(int $domainId, string $key, mixed $default): mixed
    {
        return $this->getSetting($domainId, $key) ?? $default;
    }
}
