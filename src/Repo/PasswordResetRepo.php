<?php

declare(strict_types=1);

namespace Fedijet\Repo;

use Fedijet\Db\Connection;

/**
 * Single-use password reset tokens. The e-mailed link carries a raw random
 * token; only its SHA-256 hash is stored, and a token is deleted on use.
 */
final class PasswordResetRepo
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return array{raw: string, expires_at: string} */
    public function create(int $userId, int $hours): array
    {
        $this->purgeExpired();
        $raw = bin2hex(random_bytes(32));
        $this->db->execute(
            'INSERT INTO password_resets (token_hash, user_id, expires_at)
             VALUES (:h, :u, now() + (:h2 || \' hours\')::interval)',
            ['h' => hash('sha256', $raw), 'u' => $userId, 'h2' => (string) max(1, $hours)]
        );

        return ['raw' => $raw, 'expires_at' => (string) $this->db->queryOne(
            'SELECT expires_at::text FROM password_resets WHERE token_hash = :h',
            ['h' => hash('sha256', $raw)]
        )['expires_at']];
    }

    /** Consume a token: returns the user id once, then the token is gone. */
    public function consume(string $rawToken): ?int
    {
        $hash = hash('sha256', $rawToken);
        $row = $this->db->queryOne(
            'SELECT user_id FROM password_resets WHERE token_hash = :h AND expires_at > now()',
            ['h' => $hash]
        );
        if ($row === null) {
            return null;
        }
        $this->db->execute('DELETE FROM password_resets WHERE token_hash = :h', ['h' => $hash]);

        return (int) $row['user_id'];
    }

    public function purgeExpired(): void
    {
        $this->db->execute('DELETE FROM password_resets WHERE expires_at <= now()');
    }
}
