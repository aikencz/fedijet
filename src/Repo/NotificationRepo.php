<?php

declare(strict_types=1);

namespace Fedijet\Repo;

use Fedijet\Db\Connection;

final class NotificationRepo
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function create(int $accountId, string $type, int $originAccountId, ?int $statusId, string $dedupeKey): void
    {
        $this->db->execute(
            'INSERT INTO notifications (account_id, origin_account_id, type, status_id, dedupe_key)
             VALUES (:a, :o, :t, :s, :k) ON CONFLICT (account_id, dedupe_key) DO NOTHING',
            ['a' => $accountId, 'o' => $originAccountId, 't' => $type, 's' => $statusId, 'k' => $dedupeKey]
        );
    }

    /** @return array<int, array<string, mixed>> */
    public function forAccount(int $accountId, ?string $maxId = null, int $limit = 30): array
    {
        $params = ['a' => $accountId, 'limit' => min(max($limit, 1), 80)];
        $max = '';
        if ($maxId !== null) {
            $params['max'] = (int) $maxId;
            $max = ' AND n.id < :max';
        }

        return $this->db->query(
            "SELECT n.*, oa.username, oa.host AS domain_host
             FROM notifications n
             JOIN accounts oa ON oa.id = n.origin_account_id
             WHERE n.account_id = :a AND oa.disabled = false
               AND n.origin_account_id NOT IN (
                    SELECT target_account_id FROM account_blocks WHERE account_id = :a
                    UNION SELECT account_id FROM account_blocks WHERE target_account_id = :a
                    UNION SELECT target_account_id FROM account_mutes WHERE account_id = :a
               )
               {$max}
             ORDER BY n.id DESC
             LIMIT :limit",
            $params
        );
    }

    /** Marks every notification of the account as seen (used by the unread count). */
    public function markAllSeen(int $accountId): void
    {
        $this->db->execute(
            'UPDATE notifications SET seen = true WHERE account_id = :a AND seen = false',
            ['a' => $accountId]
        );
    }

    public function unreadCount(int $accountId): int
    {
        $row = $this->db->queryOne(
            'SELECT count(*) AS c FROM notifications WHERE account_id = :a AND seen = false',
            ['a' => $accountId]
        );

        return (int) ($row['c'] ?? 0);
    }

    public function dismiss(int $accountId, int $notificationId): void
    {
        $this->db->execute(
            'DELETE FROM notifications WHERE id = :i AND account_id = :a',
            ['i' => $notificationId, 'a' => $accountId]
        );
    }

    public function clear(int $accountId): void
    {
        $this->db->execute('DELETE FROM notifications WHERE account_id = :a', ['a' => $accountId]);
    }
}
