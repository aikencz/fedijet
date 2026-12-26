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

    /** Issues a one-time authorization code (browser flow). Raw code returned once. */
    public function issueCode(int $appId, int $userId, string $redirectUri, string $scopes): string
    {
        $raw = bin2hex(random_bytes(32));
        $this->db->execute(
            "INSERT INTO oauth_codes (code_hash, app_id, user_id, redirect_uri, scopes, expires_at)
             VALUES (:h, :a, :u, :r, :s, now() + interval '10 minutes')",
            ['h' => $this->hash($raw), 'a' => $appId, 'u' => $userId, 'r' => $redirectUri, 's' => $scopes]
        );

        return $raw;
    }

    /**
     * Consumes a one-time authorization code.
     * @return array{user_id: int, app_id: int, scopes: string}|null
     */
    public function consumeCode(string $rawCode, int $appId, string $redirectUri): ?array
    {
        return $this->db->transaction(function () use ($rawCode, $appId, $redirectUri): ?array {
            $row = $this->db->queryOne(
                'SELECT id, user_id, app_id, scopes, expires_at, used
                 FROM oauth_codes
                 WHERE code_hash = :h AND app_id = :a AND redirect_uri = :r',
                ['h' => $this->hash($rawCode), 'a' => $appId, 'r' => $redirectUri]
            );
            if ($row === null || $row['used'] || strtotime((string) $row['expires_at']) < time()) {
                return null;
            }
            $this->db->execute('UPDATE oauth_codes SET used = true WHERE id = :i', ['i' => (int) $row['id']]);

            return [
                'user_id' => (int) $row['user_id'],
                'app_id' => (int) $row['app_id'],
                'scopes' => (string) $row['scopes'],
            ];
        });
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
