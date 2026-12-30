<?php

declare(strict_types=1);

namespace Fedijet\Repo;

use Fedijet\Auth\TokenService;
use Fedijet\Db\Connection;

final class UserRepo
{
    public function __construct(
        private readonly Connection $db,
        private readonly TokenService $tokens,
    ) {
    }

    /** @return array{id: int, domain_id: int, username: string, email: ?string, role: string, disabled: bool}|null */
    public function findById(int $id): ?array
    {
        $row = $this->db->queryOne(
            'SELECT id, domain_id, username, email, role, disabled, public_key, private_key, created_at FROM users WHERE id = :i',
            ['i' => $id]
        );

        return $row === null ? null : $this->map($row);
    }

    /** @return array{id: int, domain_id: int, username: string, email: ?string, role: string, disabled: bool}|null */
    public function findByUsername(int $domainId, string $username): ?array
    {
        $row = $this->db->queryOne(
            'SELECT id, domain_id, username, email, role, disabled, public_key, private_key, created_at FROM users
             WHERE domain_id = :d AND lower(username) = lower(:u)',
            ['d' => $domainId, 'u' => $username]
        );

        return $row === null ? null : $this->map($row);
    }

    public function add(int $domainId, string $username, string $password, string $role = 'user', ?string $email = null): int
    {
        $username = trim($username);
        if (!preg_match('/^[a-zA-Z0-9_]{1,30}$/D', $username)) {
            throw new \InvalidArgumentException('Username must be 1-30 characters: letters, digits, underscore.');
        }
        if (strlen($password) < 8) {
            throw new \InvalidArgumentException('Password must be at least 8 characters.');
        }
        if (!in_array($role, ['user', 'domain_admin', 'superadmin'], true)) {
            throw new \InvalidArgumentException("Invalid role '{$role}'.");
        }
        if ($this->findByUsername($domainId, $username) !== null) {
            throw new \InvalidArgumentException("User '{$username}' already exists in this domain.");
        }

        return $this->db->transaction(function () use ($domainId, $username, $password, $role, $email): int {
            $this->db->execute(
                'INSERT INTO users (domain_id, username, email, password_hash, role)
                 VALUES (:d, :u, :e, :p, :r)',
                ['d' => $domainId, 'u' => $username, 'e' => $email, 'p' => $this->tokens->hashPassword($password), 'r' => $role]
            );
            $userId = $this->db->lastInsertId('users_id_seq');
            $this->db->execute(
                'INSERT INTO accounts (user_id, domain_id, display_name, username, host)
                 VALUES (:u, :d, :n, :un, :ho)',
                ['u' => $userId, 'd' => $domainId, 'n' => $username, 'un' => $username, 'ho' => $this->domainHost($domainId)]
            );
            [$publicKey, $privateKey] = \Fedijet\Fed\Keys::generate();
            $this->db->execute(
                'UPDATE users SET public_key = :pk, private_key = :pr WHERE id = :i',
                ['pk' => $publicKey, 'pr' => $privateKey, 'i' => $userId]
            );

            return $userId;
        });
    }

    public function setRole(int $userId, string $role): void
    {
        if (!in_array($role, ['user', 'domain_admin', 'superadmin'], true)) {
            throw new \InvalidArgumentException("Invalid role '{$role}'.");
        }
        $this->db->execute('UPDATE users SET role = :r WHERE id = :i', ['r' => $role, 'i' => $userId]);
    }

    public function setEmail(int $userId, ?string $email): void
    {
        $this->db->execute(
            'UPDATE users SET email = :e WHERE id = :i',
            ['e' => $email, 'i' => $userId]
        );
    }

    public function setPassword(int $userId, string $password): void
    {
        if (strlen($password) < 8) {
            throw new \InvalidArgumentException('Password must be at least 8 characters.');
        }
        $this->db->execute(
            'UPDATE users SET password_hash = :p WHERE id = :i',
            ['p' => $this->tokens->hashPassword($password), 'i' => $userId]
        );
    }

    public function setDisabled(int $userId, bool $disabled): void
    {
        $this->db->execute('UPDATE users SET disabled = :d WHERE id = :i', ['d' => $disabled, 'i' => $userId]);
        $this->db->execute('UPDATE accounts SET disabled = :d WHERE user_id = :i', ['d' => $disabled, 'i' => $userId]);
    }

    private function domainHost(int $domainId): string
    {
        $row = $this->db->queryOne('SELECT host FROM domains WHERE id = :i', ['i' => $domainId]);

        return $row === null ? '' : (string) $row['host'];
    }

    /**
     * Verifies credentials for a domain and returns the user row.
     * @return array{id: int, domain_id: int, username: string, email: ?string, role: string, disabled: bool}|null
     */
    public function authenticate(int $domainId, string $username, string $password): ?array
    {
        $user = $this->findByUsername($domainId, $username);
        if ($user === null || $user['disabled']) {
            // Burn time to avoid user-enumeration timing leaks.
            $this->tokens->checkPassword($password, password_hash('x', PASSWORD_ARGON2ID));

            return null;
        }
        $row = $this->db->queryOne('SELECT password_hash FROM users WHERE id = :i', ['i' => $user['id']]);
        if (!$this->tokens->checkPassword($password, $row['password_hash'] ?? null)) {
            return null;
        }

        return $user;
    }

    /** @return array<int, array{id: int, domain_id: int, username: string, email: ?string, role: string, disabled: bool}> */
    public function all(?int $domainId = null): array
    {
        $sql = 'SELECT id, domain_id, username, email, role, disabled FROM users';
        $params = [];
        if ($domainId !== null) {
            $sql .= ' WHERE domain_id = :d';
            $params['d'] = $domainId;
        }
        $sql .= ' ORDER BY domain_id, username';

        return array_map([$this, 'map'], $this->db->query($sql, $params));
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, domain_id: int, username: string, email: ?string, role: string, disabled: bool}
     */
    private function map(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'domain_id' => (int) $row['domain_id'],
            'username' => (string) $row['username'],
            'email' => $row['email'] === null ? null : (string) $row['email'],
            'role' => (string) $row['role'],
            'disabled' => (bool) $row['disabled'],
            'public_key' => $row['public_key'] ?? null,
            'private_key' => $row['private_key'] ?? null,
            'created_at' => $row['created_at'] ?? null,
        ];
    }
}
