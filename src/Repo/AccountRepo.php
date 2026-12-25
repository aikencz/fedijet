<?php

declare(strict_types=1);

namespace Fedijet\Repo;

use Fedijet\Db\Connection;

final class AccountRepo
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->queryOne(
            'SELECT a.*, u.username, u.disabled, d.host AS domain_host
             FROM accounts a
             JOIN users u ON u.id = a.user_id
             JOIN domains d ON d.id = a.domain_id
             WHERE a.id = :i',
            ['i' => $id]
        );
    }

    /** @return array<string, mixed>|null */
    public function findByUserId(int $userId): ?array
    {
        return $this->db->queryOne(
            'SELECT a.*, u.username, u.disabled, d.host AS domain_host
             FROM accounts a
             JOIN users u ON u.id = a.user_id
             JOIN domains d ON d.id = a.domain_id
             WHERE a.user_id = :i',
            ['i' => $userId]
        );
    }

    public function update(int $accountId, string $displayName, string $note, bool $locked, bool $bot): void
    {
        $this->db->execute(
            'UPDATE accounts SET display_name = :n, note = :b, locked = :l, bot = :t WHERE id = :i',
            ['n' => mb_substr($displayName, 0, 100), 'b' => mb_substr($note, 0, 1000), 'l' => $locked, 't' => $bot, 'i' => $accountId]
        );
    }

    public function follow(int $accountId, int $targetAccountId): void
    {
        $this->db->execute(
            'INSERT INTO follows (account_id, target_account_id) VALUES (:a, :t)
             ON CONFLICT DO NOTHING',
            ['a' => $accountId, 't' => $targetAccountId]
        );
    }

    public function unfollow(int $accountId, int $targetAccountId): void
    {
        $this->db->execute(
            'DELETE FROM follows WHERE account_id = :a AND target_account_id = :t',
            ['a' => $accountId, 't' => $targetAccountId]
        );
    }

    public function follows(int $accountId, int $targetAccountId): bool
    {
        return $this->db->queryOne(
            'SELECT 1 FROM follows WHERE account_id = :a AND target_account_id = :t',
            ['a' => $accountId, 't' => $targetAccountId]
        ) !== null;
    }

    /** @return array<int, int> */
    public function followingIds(int $accountId): array
    {
        return array_map(
            static fn (array $r): int => (int) $r['target_account_id'],
            $this->db->query('SELECT target_account_id FROM follows WHERE account_id = :a', ['a' => $accountId])
        );
    }

    /** @return array<int, array<string, mixed>> */
    public function followersOf(int $accountId): array
    {
        return $this->accountsWhere('a.id IN (SELECT account_id FROM follows WHERE target_account_id = :i)', ['i' => $accountId]);
    }

    /** @return array<int, array<string, mixed>> */
    public function followingOf(int $accountId): array
    {
        return $this->accountsWhere('a.id IN (SELECT target_account_id FROM follows WHERE account_id = :i)', ['i' => $accountId]);
    }

    /** @param array<string, mixed> $params @return array<int, array<string, mixed>> */
    private function accountsWhere(string $where, array $params): array
    {
        return $this->db->query(
            "SELECT a.*, u.username, u.disabled, d.host AS domain_host
             FROM accounts a
             JOIN users u ON u.id = a.user_id
             JOIN domains d ON d.id = a.domain_id
             WHERE {$where} AND u.disabled = false",
            $params
        );
    }
}
