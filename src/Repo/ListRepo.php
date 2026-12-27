<?php

declare(strict_types=1);

namespace Fedijet\Repo;

use Fedijet\Db\Connection;

final class ListRepo
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return array<int, array<string, mixed>> */
    public function forAccount(int $accountId, ?int $containsAccountId = null): array
    {
        $contains = '';
        $params = ['a' => $accountId];
        if ($containsAccountId !== null) {
            $params['m'] = $containsAccountId;
            $contains = 'AND EXISTS (SELECT 1 FROM list_accounts la WHERE la.list_id = l.id AND la.account_id = :m)';
        }

        return $this->db->query(
            "SELECT l.* FROM lists l WHERE l.account_id = :a {$contains} ORDER BY l.id",
            $params
        );
    }

    /** @return array<string, mixed>|null */
    public function find(int $listId, int $accountId): ?array
    {
        return $this->db->queryOne(
            'SELECT * FROM lists WHERE id = :i AND account_id = :a',
            ['i' => $listId, 'a' => $accountId]
        );
    }

    public function create(int $accountId, string $title, string $repliesPolicy = 'list'): int
    {
        $this->db->execute(
            'INSERT INTO lists (account_id, title, replies_policy) VALUES (:a, :t, :p)',
            ['a' => $accountId, 't' => $title, 'p' => $repliesPolicy]
        );

        return (int) $this->db->queryOne('SELECT max(id) FROM lists WHERE account_id = :a', ['a' => $accountId])['max'];
    }

    public function rename(int $listId, int $accountId, string $title): void
    {
        $this->db->execute(
            'UPDATE lists SET title = :t WHERE id = :i AND account_id = :a',
            ['t' => $title, 'i' => $listId, 'a' => $accountId]
        );
    }

    public function delete(int $listId, int $accountId): void
    {
        $this->db->execute(
            'DELETE FROM lists WHERE id = :i AND account_id = :a',
            ['i' => $listId, 'a' => $accountId]
        );
    }

    public function addAccount(int $listId, int $accountId): void
    {
        $this->db->execute(
            'INSERT INTO list_accounts (list_id, account_id) VALUES (:l, :a) ON CONFLICT DO NOTHING',
            ['l' => $listId, 'a' => $accountId]
        );
    }

    public function removeAccount(int $listId, int $accountId): void
    {
        $this->db->execute(
            'DELETE FROM list_accounts WHERE list_id = :l AND account_id = :a',
            ['l' => $listId, 'a' => $accountId]
        );
    }

    /** @return array<int, array<string, mixed>> account rows in the list */
    public function accounts(int $listId, ?string $maxId = null, int $limit = 40): array
    {
        $params = ['l' => $listId, 'limit' => min(max($limit, 1), 80)];
        $max = '';
        if ($maxId !== null) {
            $params['max'] = (int) $maxId;
            $max = ' AND la.account_id < :max';
        }

        return $this->db->query(
            "SELECT a.*, a.username, a.host AS domain_host
             FROM list_accounts la
             JOIN accounts a ON a.id = la.account_id
             WHERE la.list_id = :l AND a.disabled = false
               {$max}
             ORDER BY la.account_id DESC
             LIMIT :limit",
            $params
        );
    }

    /**
     * Timeline of statuses by list members the viewer can see
     * (members' own posts, excluding blocked/muted authors).
     * @return array<int, array<string, mixed>>
     */
    public function timeline(int $listId, int $viewerAccountId, ?string $maxId = null, int $limit = 20): array
    {
        $params = ['l' => $listId, 'me' => $viewerAccountId, 'limit' => min(max($limit, 1), 40)];
        $max = '';
        if ($maxId !== null) {
            $params['max'] = (int) $maxId;
            $max = ' AND s.id < :max';
        }

        return $this->db->query(
            "SELECT s.*, a.username, a.host AS domain_host
             FROM list_accounts la
             JOIN accounts a ON a.id = la.account_id
             JOIN statuses s ON s.account_id = a.id AND s.deleted_at IS NULL
             WHERE la.list_id = :l AND a.disabled = false
               AND (s.visibility IN ('public', 'unlisted')
                    OR (s.visibility = 'private'
                        AND s.account_id IN (SELECT target_account_id FROM follows WHERE account_id = :me AND pending = false))
                    OR (s.visibility = 'direct'
                        AND EXISTS (SELECT 1 FROM mentions m WHERE m.status_id = s.id AND m.account_id = :me)))
               AND (s.reblog_of_id IS NULL OR EXISTS (SELECT 1 FROM statuses o WHERE o.id = s.reblog_of_id AND o.deleted_at IS NULL))
               AND s.account_id NOT IN (
                    SELECT target_account_id FROM account_blocks WHERE account_id = :me
                    UNION SELECT account_id FROM account_blocks WHERE target_account_id = :me
                    UNION SELECT target_account_id FROM account_mutes WHERE account_id = :me
                    UNION SELECT id FROM accounts WHERE host IN (SELECT domain FROM domain_blocks WHERE account_id = :me)
               )
               {$max}
             ORDER BY s.id DESC
             LIMIT :limit",
            $params
        );
    }
}
