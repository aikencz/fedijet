<?php

declare(strict_types=1);

namespace Fedijet\Repo;

use Fedijet\Db\Connection;

/**
 * Cookie sessions for the built-in web client. The cookie carries a raw
 * random token; only its SHA-256 hash is stored.
 */
final class WebSessionRepo
{
    private const LIFETIME_DAYS = 30;

    public function __construct(private readonly Connection $db)
    {
    }

    /** @return array{raw: string, row: array<string, mixed>} */
    public function create(int $userId, int $domainId): array
    {
        $raw = bin2hex(random_bytes(32));
        $this->db->execute(
            'INSERT INTO web_sessions (token_hash, user_id, domain_id, expires_at)
             VALUES (:h, :u, :d, now() + interval \'30 days\')',
            ['h' => hash('sha256', $raw), 'u' => $userId, 'd' => $domainId]
        );
        $row = $this->db->queryOne(
            'SELECT * FROM web_sessions WHERE token_hash = :h',
            ['h' => hash('sha256', $raw)]
        );

        return ['raw' => $raw, 'row' => $row];
    }

    /** @return array<string, mixed>|null */
    public function findValid(string $rawToken): ?array
    {
        $row = $this->db->queryOne(
            'SELECT * FROM web_sessions WHERE token_hash = :h AND expires_at > now()',
            ['h' => hash('sha256', $rawToken)]
        );
        if ($row === null) {
            return null;
        }
        $this->db->execute(
            'UPDATE web_sessions SET last_used_at = now() WHERE id = :i',
            ['i' => (int) $row['id']]
        );

        return $row;
    }

    public function delete(string $rawToken): void
    {
        $this->db->execute(
            'DELETE FROM web_sessions WHERE token_hash = :h',
            ['h' => hash('sha256', $rawToken)]
        );
    }

    /** Invalidates every session of the user except the given one. */
    public function deleteOthers(int $userId, string $rawToken): void
    {
        $this->db->execute(
            'DELETE FROM web_sessions WHERE user_id = :u AND token_hash <> :h',
            ['u' => $userId, 'h' => hash('sha256', $rawToken)]
        );
    }

    public function purgeExpired(): void
    {
        $this->db->execute('DELETE FROM web_sessions WHERE expires_at <= now()');
    }
}
