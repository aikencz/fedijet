<?php

declare(strict_types=1);

namespace Fedijet\Repo;

use Fedijet\Db\Connection;

final class StatusRepo
{
    public function __construct(private readonly Connection $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->queryOne(
            'SELECT s.*, u.username, d.host AS domain_host
             FROM statuses s
             JOIN accounts a ON a.id = s.account_id
             JOIN users u ON u.id = a.user_id
             JOIN domains d ON d.id = s.domain_id
             WHERE s.id = :i AND s.deleted_at IS NULL AND u.disabled = false',
            ['i' => $id]
        );
    }


    /** @param array<int, int> $mentionedAccountIds */
    public function create(int $domainId, int $accountId, string $content, string $visibility, ?int $inReplyTo, ?string $language, string $spoilerText = '', bool $sensitive = false, ?int $reblogOf = null, array $mentionedAccountIds = []): int
    {
        $this->db->execute(
            'INSERT INTO statuses (domain_id, account_id, in_reply_to_id, reblog_of_id, content, spoiler_text, visibility, sensitive, language)
             VALUES (:d, :a, :r, :rb, :c, :sp, :v, :se, :l)',
            [
                'd' => $domainId,
                'a' => $accountId,
                'r' => $inReplyTo,
                'rb' => $reblogOf,
                'c' => mb_substr($content, 0, 5000),
                'sp' => mb_substr($spoilerText, 0, 500),
                'v' => $visibility,
                'se' => $sensitive,
                'l' => $language,
            ]
        );

        $statusId = $this->db->lastInsertId('statuses_id_seq');
        foreach ($mentionedAccountIds as $mentionedId) {
            $this->db->execute(
                'INSERT INTO mentions (status_id, account_id) VALUES (:s, :a) ON CONFLICT DO NOTHING',
                ['s' => $statusId, 'a' => $mentionedId]
            );
        }

        return $statusId;
    }

    public function softDelete(int $id): void
    {
        $this->db->execute('UPDATE statuses SET deleted_at = now() WHERE id = :i AND deleted_at IS NULL', ['i' => $id]);
    }

    /** @param array<string, mixed> $params */
    public function softDeleteWhere(string $where, array $params): void
    {
        $this->db->execute("UPDATE statuses SET deleted_at = now() WHERE {$where} AND deleted_at IS NULL", $params);
    }

    public function favourite(int $accountId, int $statusId): void
    {
        $this->db->execute(
            'INSERT INTO favourites (account_id, status_id) VALUES (:a, :s) ON CONFLICT DO NOTHING',
            ['a' => $accountId, 's' => $statusId]
        );
    }

    public function unfavourite(int $accountId, int $statusId): void
    {
        $this->db->execute(
            'DELETE FROM favourites WHERE account_id = :a AND status_id = :s',
            ['a' => $accountId, 's' => $statusId]
        );
    }

    public function favourited(int $accountId, int $statusId): bool
    {
        return $this->db->queryOne(
            'SELECT 1 FROM favourites WHERE account_id = :a AND status_id = :s',
            ['a' => $accountId, 's' => $statusId]
        ) !== null;
    }

    /** @return array<int, int> */
    public function favouriteCounts(array $statusIds): array
    {
        if ($statusIds === []) {
            return [];
        }
        $in = implode(',', array_map('intval', $statusIds));
        $counts = [];
        foreach ($this->db->query("SELECT status_id, count(*) AS c FROM favourites WHERE status_id IN ({$in}) GROUP BY status_id") as $row) {
            $counts[(int) $row['status_id']] = (int) $row['c'];
        }

        return $counts;
    }

    /** @return array<int, array<string, mixed>> */
    public function homeTimeline(int $accountId, ?string $maxId = null, ?string $sinceId = null, int $limit = 20): array
    {
        $where = ['s.deleted_at IS NULL', 'u.disabled = false',
            '(s.reblog_of_id IS NULL OR EXISTS (SELECT 1 FROM statuses o WHERE o.id = s.reblog_of_id AND o.deleted_at IS NULL))'];
        $params = ['limit' => min(max($limit, 1), 40)];
        if ($maxId !== null) {
            $where[] = 's.id < :max';
            $params['max'] = (int) $maxId;
        }
        if ($sinceId !== null) {
            $where[] = 's.id > :since';
            $params['since'] = (int) $sinceId;
        }
        $w = implode(' AND ', $where);

        return $this->db->query(
            "SELECT s.*, u.username, d.host AS domain_host
             FROM statuses s
             JOIN accounts a ON a.id = s.account_id
             JOIN users u ON u.id = a.user_id
             JOIN domains d ON d.id = s.domain_id
             WHERE {$w}
               AND (s.account_id = :me
                    OR s.account_id IN (SELECT target_account_id FROM follows WHERE account_id = :me))
               AND (
                    s.account_id = :me2
                    OR s.visibility IN ('public', 'unlisted')
                    OR (s.visibility = 'private'
                        AND s.account_id IN (SELECT target_account_id FROM follows WHERE account_id = :me2))
                    OR (s.visibility = 'direct'
                        AND EXISTS (SELECT 1 FROM mentions m WHERE m.status_id = s.id AND m.account_id = :me2))
               )
             ORDER BY s.id DESC
             LIMIT :limit",
            $params + ['me' => $accountId, 'me2' => $accountId]
        );
    }

    /** @return array<int, array<string, mixed>> */
    public function publicTimeline(int $domainId, bool $localOnly = true, ?string $maxId = null, int $limit = 20): array
    {
        $params = ['d' => $domainId, 'limit' => min(max($limit, 1), 40)];
        $domainCond = $localOnly ? 's.domain_id = :d' : 'true';
        if ($maxId !== null) {
            $params['max'] = (int) $maxId;
            $domainCond .= ' AND s.id < :max';
        }

        return $this->db->query(
            "SELECT s.*, u.username, d.host AS domain_host
             FROM statuses s
             JOIN accounts a ON a.id = s.account_id
             JOIN users u ON u.id = a.user_id
             JOIN domains d ON d.id = s.domain_id
             WHERE s.deleted_at IS NULL AND u.disabled = false
               AND s.visibility IN ('public', 'unlisted')
               AND (s.reblog_of_id IS NULL OR EXISTS (SELECT 1 FROM statuses o WHERE o.id = s.reblog_of_id AND o.deleted_at IS NULL))
               AND {$domainCond}
             ORDER BY s.id DESC
             LIMIT :limit",
            $params
        );
    }

    /** @return array<int, array<string, mixed>> */
    public function byAccount(int $accountId, ?int $viewerAccountId = null, ?string $maxId = null, int $limit = 20, string $visibilityFilter = ''): array
    {
        $params = ['a' => $accountId, 'limit' => min(max($limit, 1), 40)];
        if ($viewerAccountId === $accountId) {
            $vis = $visibilityFilter === '' ? 'true' : 's.visibility = :v';
        } elseif ($visibilityFilter === '') {
            $vis = "(s.visibility IN ('public', 'unlisted')
                    OR (s.visibility = 'private' AND EXISTS (SELECT 1 FROM follows f WHERE f.account_id = :viewer AND f.target_account_id = s.account_id))
                    OR (s.visibility = 'direct' AND EXISTS (SELECT 1 FROM mentions m WHERE m.status_id = s.id AND m.account_id = :viewer)))";
        } elseif (in_array($visibilityFilter, ['public', 'unlisted'], true)) {
            $vis = "s.visibility IN ('public', 'unlisted')";
        } elseif ($visibilityFilter === 'private') {
            $vis = "s.visibility = 'private' AND EXISTS (SELECT 1 FROM follows f WHERE f.account_id = :viewer AND f.target_account_id = s.account_id)";
        } elseif ($visibilityFilter === 'direct') {
            $vis = "s.visibility = 'direct' AND EXISTS (SELECT 1 FROM mentions m WHERE m.status_id = s.id AND m.account_id = :viewer)";
        } else {
            $vis = 'false';
        }
        if (str_contains($vis, ':v') && $visibilityFilter !== '') {
            $params['v'] = $visibilityFilter;
        }
        if ($viewerAccountId !== $accountId) {
            $params['viewer'] = $viewerAccountId;
        }
        if ($maxId !== null) {
            $params['max'] = (int) $maxId;
            $vis .= ' AND s.id < :max';
        }

        return $this->db->query(
            "SELECT s.*, u.username, d.host AS domain_host
             FROM statuses s
             JOIN accounts a ON a.id = s.account_id
             JOIN users u ON u.id = a.user_id
             JOIN domains d ON d.id = s.domain_id
             WHERE s.deleted_at IS NULL AND u.disabled = false AND s.account_id = :a
               AND (s.reblog_of_id IS NULL OR EXISTS (SELECT 1 FROM statuses o WHERE o.id = s.reblog_of_id AND o.deleted_at IS NULL)) AND {$vis}
             ORDER BY s.id DESC
             LIMIT :limit",
            $params
        );
    }

    /** @return array<int, array<string, mixed>> */
    public function favouritesOf(int $accountId, int $limit = 20): array
    {
        return $this->db->query(
            'SELECT s.*, u.username, d.host AS domain_host, f.created_at AS fav_at
             FROM favourites f
             JOIN statuses s ON s.id = f.status_id AND s.deleted_at IS NULL
             JOIN accounts a ON a.id = s.account_id
             JOIN users u ON u.id = a.user_id
             JOIN domains d ON d.id = s.domain_id
             WHERE f.account_id = :a AND u.disabled = false
             ORDER BY f.created_at DESC
             LIMIT :limit',
            ['a' => $accountId, 'limit' => min(max($limit, 1), 40)]
        );
    }

    /** @return array<int, array<string, mixed>> */
    public function reblogsOf(int $statusId): array
    {
        return $this->db->query(
            'SELECT s.id FROM statuses s WHERE s.reblog_of_id = :i AND s.deleted_at IS NULL',
            ['i' => $statusId]
        );
    }

    /** @return array<int, array{account_id: int, username: string, domain_host: string}> */
    public function mentionsFor(int $statusId): array
    {
        return array_map(static function (array $r): array {
            return ['account_id' => (int) $r['account_id'], 'username' => (string) $r['username'], 'domain_host' => (string) $r['domain_host']];
        }, $this->db->query(
            'SELECT m.account_id, u.username, d.host AS domain_host
             FROM mentions m
             JOIN accounts a ON a.id = m.account_id
             JOIN users u ON u.id = a.user_id
             JOIN domains d ON d.id = a.domain_id
             WHERE m.status_id = :s ORDER BY m.created_at',
            ['s' => $statusId]
        ));
    }

    /** @return array<int, string> hidden conversation keys for the viewer */
    public function hiddenConversationKeys(int $accountId): array
    {
        return array_map(
            static fn (array $r): string => (string) $r['conv_key'],
            $this->db->query('SELECT conv_key FROM conversation_hides WHERE account_id = :a', ['a' => $accountId])
        );
    }

    public function hideConversation(int $accountId, string $convKey): void
    {
        $this->db->execute(
            'INSERT INTO conversation_hides (account_id, conv_key) VALUES (:a, :k) ON CONFLICT DO NOTHING',
            ['a' => $accountId, 'k' => $convKey]
        );
    }

    public function mentionsAccount(int $statusId, int $accountId): bool
    {
        return $this->db->queryOne(
            'SELECT 1 FROM mentions WHERE status_id = :s AND account_id = :a',
            ['s' => $statusId, 'a' => $accountId]
        ) !== null;
    }

    /** @return array<int, array<string, mixed>> */
    public function directTimeline(int $accountId, ?string $maxId = null, int $limit = 20): array
    {
        $params = ['me' => $accountId, 'limit' => min(max($limit, 1), 40)];
        $max = '';
        if ($maxId !== null) {
            $params['max'] = (int) $maxId;
            $max = ' AND s.id < :max';
        }

        return $this->db->query(
            "SELECT s.*, u.username, d.host AS domain_host
             FROM statuses s
             JOIN accounts a ON a.id = s.account_id
             JOIN users u ON u.id = a.user_id
             JOIN domains d ON d.id = s.domain_id
             WHERE s.deleted_at IS NULL AND u.disabled = false
               AND s.visibility = 'direct'
               AND (s.account_id = :me
                    OR EXISTS (SELECT 1 FROM mentions m WHERE m.status_id = s.id AND m.account_id = :me))
               {$max}
             ORDER BY s.id DESC
             LIMIT :limit",
            $params
        );
    }

    /** @return array<int, array<string, mixed>> */
    public function context(int $statusId): array
    {
        $ancestors = [];
        $row = $this->find($statusId);
        while ($row !== null && $row['in_reply_to_id'] !== null) {
            $row = $this->find((int) $row['in_reply_to_id']);
            if ($row !== null) {
                $ancestors[] = $row;
            }
        }
        $ancestors = array_reverse($ancestors);

        $descendants = [];
        $frontier = [$statusId];
        while ($frontier !== [] && count($descendants) < 100) {
            $in = implode(',', $frontier);
            $children = $this->db->query(
                "SELECT s.*, u.username, d.host AS domain_host
                 FROM statuses s
                 JOIN accounts a ON a.id = s.account_id
                 JOIN users u ON u.id = a.user_id
                 JOIN domains d ON d.id = s.domain_id
                 WHERE s.in_reply_to_id IN ({$in}) AND s.deleted_at IS NULL AND u.disabled = false
                 ORDER BY s.id"
            );
            $frontier = [];
            foreach ($children as $child) {
                $descendants[] = $child;
                $frontier[] = (int) $child['id'];
            }
        }

        return [$ancestors, $descendants];
    }
}
