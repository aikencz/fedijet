<?php

declare(strict_types=1);

namespace Fedijet\Auth;

use Fedijet\Db\Connection;

final class TokenService
{
    private const string SCOPES = 'read write follow';

    public function __construct(private readonly Connection $db)
    {
    }

    public function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Issues a bearer token for a user. The raw token is returned once;
     * only its SHA-256 hash is stored.
     */
    public function issue(int $userId, ?int $appId, string $scopes = self::SCOPES): string
    {
        $raw = bin2hex(random_bytes(32));
        $this->db->execute(
            'INSERT INTO oauth_tokens (token_hash, user_id, app_id, scopes)
             VALUES (:h, :u, :a, :s)',
            ['h' => $this->hash($raw), 'u' => $userId, 'a' => $appId, 's' => $scopes]
        );

        return $raw;
    }

    /** @return array{id: int, user_id: int, scopes: string}|null */
    public function verify(string $rawToken): ?array
    {
        $row = $this->db->queryOne(
            'SELECT t.id, t.user_id, t.scopes
             FROM oauth_tokens t
             JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = :h AND t.revoked = false AND u.disabled = false',
            ['h' => $this->hash($rawToken)]
        );
        if ($row === null) {
            return null;
        }

        return ['id' => (int) $row['id'], 'user_id' => (int) $row['user_id'], 'scopes' => (string) $row['scopes']];
    }

    public function revokeByHash(string $rawToken): bool
    {
        return $this->db->execute(
            'UPDATE oauth_tokens SET revoked = true WHERE token_hash = :h AND revoked = false',
            ['h' => $this->hash($rawToken)]
        ) > 0;
    }

    /** Verifies a user's password; uses constant-time comparison. */
    public function checkPassword(string $password, ?string $hash): bool
    {
        if ($hash === null || $hash === '') {
            return false;
        }

        return password_verify($password, $hash);
    }

    public function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID);
    }
}
