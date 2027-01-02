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
            'SELECT s.*, a.username, a.host AS domain_host
             FROM statuses s
             JOIN accounts a ON a.id = s.account_id
                                       WHERE s.id = :i AND s.deleted_at IS NULL AND a.disabled = false',
            ['i' => $id]
        );
    }


    /** @param array<int, int> $mentionedAccountIds */
    public function create(?int $domainId, int $accountId, string $content, string $visibility, ?int $inReplyTo, ?string $language, string $spoilerText = '', bool $sensitive = false, ?int $reblogOf = null, array $mentionedAccountIds = []): int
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

    /** Has the viewer boosted (still-live wrapper of) this status? */
    public function rebloggedBy(int $accountId, int $statusId): bool
    {
        return $this->db->queryOne(
            'SELECT id FROM statuses WHERE account_id = :a AND reblog_of_id = :s AND deleted_at IS NULL',
            ['a' => $accountId, 's' => $statusId]
        ) !== null;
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
        $where = ['s.deleted_at IS NULL', 'a.disabled = false',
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
            "SELECT s.*, a.username, a.host AS domain_host
             FROM statuses s
             JOIN accounts a ON a.id = s.account_id
                                       WHERE {$w}
               AND (s.account_id = :me
                    OR s.account_id IN (SELECT target_account_id FROM follows WHERE account_id = :me AND pending = false))
               AND (
                    s.account_id = :me2
                    OR s.visibility IN ('public', 'unlisted')
                    OR (s.visibility = 'private'
                        AND s.account_id IN (SELECT target_account_id FROM follows WHERE account_id = :me2 AND pending = false))
                    OR (s.visibility = 'direct'
                        AND EXISTS (SELECT 1 FROM mentions m WHERE m.status_id = s.id AND m.account_id = :me2))
               )
               AND s.account_id NOT IN (
                    SELECT target_account_id FROM account_blocks WHERE account_id = :me2
                    UNION SELECT account_id FROM account_blocks WHERE target_account_id = :me2
                    UNION SELECT target_account_id FROM account_mutes WHERE account_id = :me2
                    UNION SELECT id FROM accounts WHERE host IN (SELECT domain FROM domain_blocks WHERE account_id = :me2)
               )
             ORDER BY s.id DESC
             LIMIT :limit",
            $params + ['me' => $accountId, 'me2' => $accountId]
        );
    }

    /** @return array<int, array<string, mixed>> */
    /**
     * @param 'local'|'remote'|'mixed' $scope local: this domain's posts only,
     *      remote: posts authored by remote actors, mixed: both
     */
    public function publicTimeline(int $domainId, string $scope = 'local', ?string $maxId = null, int $limit = 20, ?int $viewerAccountId = null): array
    {
        $params = ['limit' => min(max($limit, 1), 40)];
        if ($viewerAccountId !== null) {
            $params['viewer'] = $viewerAccountId;
        }
        $domainCond = match ($scope) {
            'local' => 's.domain_id = :d',
            'remote' => 'a.is_remote = true',
            default => '(s.domain_id = :d OR a.is_remote = true)',
        };
        if (str_contains($domainCond, ':d')) {
            $params['d'] = $domainId;
        }
        if ($maxId !== null) {
            $params['max'] = (int) $maxId;
            $domainCond .= ' AND s.id < :max';
        }

        return $this->db->query(
            "SELECT s.*, a.username, a.host AS domain_host
             FROM statuses s
             JOIN accounts a ON a.id = s.account_id
                                       WHERE s.deleted_at IS NULL AND a.disabled = false
               AND s.visibility IN ('public', 'unlisted')
               AND (s.reblog_of_id IS NULL OR EXISTS (SELECT 1 FROM statuses o WHERE o.id = s.reblog_of_id AND o.deleted_at IS NULL))
               AND {$domainCond}
               {$this->excludeHidden($viewerAccountId)}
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
                    OR (s.visibility = 'private' AND EXISTS (SELECT 1 FROM follows f WHERE f.account_id = :viewer AND f.target_account_id = s.account_id AND f.pending = false))
                    OR (s.visibility = 'direct' AND EXISTS (SELECT 1 FROM mentions m WHERE m.status_id = s.id AND m.account_id = :viewer)))";
        } elseif (in_array($visibilityFilter, ['public', 'unlisted'], true)) {
            $vis = "s.visibility IN ('public', 'unlisted')";
        } elseif ($visibilityFilter === 'private') {
            $vis = "s.visibility = 'private' AND EXISTS (SELECT 1 FROM follows f WHERE f.account_id = :viewer AND f.target_account_id = s.account_id AND f.pending = false)";
        } elseif ($visibilityFilter === 'direct') {
            $vis = "s.visibility = 'direct' AND EXISTS (SELECT 1 FROM mentions m WHERE m.status_id = s.id AND m.account_id = :viewer)";
        } else {
            $vis = 'false';
        }
        if (str_contains($vis, ':v') && $visibilityFilter !== '') {
            $params['v'] = $visibilityFilter;
        }
        if ($viewerAccountId !== $accountId
            && !in_array($visibilityFilter, ['public', 'unlisted'], true)) {
            // The public/unlisted filter does not reference :viewer in SQL.
            $params['viewer'] = $viewerAccountId;
        }
        if ($maxId !== null) {
            $params['max'] = (int) $maxId;
            $vis .= ' AND s.id < :max';
        }

        return $this->db->query(
            "SELECT s.*, a.username, a.host AS domain_host
             FROM statuses s
             JOIN accounts a ON a.id = s.account_id
                                       WHERE s.deleted_at IS NULL AND a.disabled = false AND s.account_id = :a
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
            'SELECT s.*, a.username, a.host AS domain_host, f.created_at AS fav_at
             FROM favourites f
             JOIN statuses s ON s.id = f.status_id AND s.deleted_at IS NULL
             JOIN accounts a ON a.id = s.account_id
                                       WHERE f.account_id = :a AND a.disabled = false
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
            'SELECT m.account_id, a.username, a.host AS domain_host
             FROM mentions m
             JOIN accounts a ON a.id = m.account_id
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

    /**
     * SQL fragment excluding authors the viewer blocks (either direction)
     * or mutes. Params :viewer (required when the fragment is used).
     */
    private function excludeHidden(?int $viewerAccountId): string
    {
        if ($viewerAccountId === null) {
            return '';
        }

        return " AND s.account_id NOT IN (
                    SELECT target_account_id FROM account_blocks WHERE account_id = :viewer
                    UNION SELECT account_id FROM account_blocks WHERE target_account_id = :viewer
                    UNION SELECT target_account_id FROM account_mutes WHERE account_id = :viewer
                    UNION SELECT id FROM accounts WHERE host IN (SELECT domain FROM domain_blocks WHERE account_id = :viewer)
                )";
    }

    public function bookmark(int $accountId, int $statusId): void
    {
        $this->db->execute(
            'INSERT INTO bookmarks (account_id, status_id) VALUES (:a, :s) ON CONFLICT DO NOTHING',
            ['a' => $accountId, 's' => $statusId]
        );
    }

    public function unbookmark(int $accountId, int $statusId): void
    {
        $this->db->execute(
            'DELETE FROM bookmarks WHERE account_id = :a AND status_id = :s',
            ['a' => $accountId, 's' => $statusId]
        );
    }

    public function bookmarked(int $accountId, int $statusId): bool
    {
        return $this->db->queryOne(
            'SELECT 1 FROM bookmarks WHERE account_id = :a AND status_id = :s',
            ['a' => $accountId, 's' => $statusId]
        ) !== null;
    }

    /** @return array<int, array<string, mixed>> */
    public function bookmarksOf(int $accountId, ?string $maxId = null, int $limit = 20): array
    {
        $params = ['a' => $accountId, 'limit' => min(max($limit, 1), 40)];
        $max = '';
        if ($maxId !== null) {
            $params['max'] = (int) $maxId;
            $max = ' AND s.id < (SELECT status_id FROM bookmarks WHERE account_id = :a AND status_id = :max)';
        }

        return $this->db->query(
            "SELECT s.*, a.username, a.host AS domain_host
             FROM bookmarks b
             JOIN statuses s ON s.id = b.status_id AND s.deleted_at IS NULL
             JOIN accounts a ON a.id = s.account_id
             WHERE b.account_id = :a AND a.disabled = false
               AND (s.reblog_of_id IS NULL OR EXISTS (SELECT 1 FROM statuses o WHERE o.id = s.reblog_of_id AND o.deleted_at IS NULL))
               {$max}
             ORDER BY b.created_at DESC
             LIMIT :limit",
            $params
        );
    }

    public function pin(int $accountId, int $statusId): void
    {
        $this->db->execute(
            'INSERT INTO account_pins (account_id, status_id) VALUES (:a, :s) ON CONFLICT DO NOTHING',
            ['a' => $accountId, 's' => $statusId]
        );
    }

    public function unpin(int $accountId, int $statusId): void
    {
        $this->db->execute(
            'DELETE FROM account_pins WHERE account_id = :a AND status_id = :s',
            ['a' => $accountId, 's' => $statusId]
        );
    }

    public function pinned(int $accountId, int $statusId): bool
    {
        return $this->db->queryOne(
            'SELECT 1 FROM account_pins WHERE account_id = :a AND status_id = :s',
            ['a' => $accountId, 's' => $statusId]
        ) !== null;
    }

    /** @return array<int, array<string, mixed>> */
    public function pinsOf(int $accountId): array
    {
        return $this->db->query(
            'SELECT s.*, a.username, a.host AS domain_host
             FROM account_pins p
             JOIN statuses s ON s.id = p.status_id AND s.deleted_at IS NULL
             JOIN accounts a ON a.id = s.account_id
             WHERE p.account_id = :a
             ORDER BY p.created_at DESC',
            ['a' => $accountId]
        );
    }

    /** @param array<int, string> $tags */
    public function setTags(int $statusId, array $tags): void
    {
        foreach (array_unique(array_map('strtolower', $tags)) as $tag) {
            if ($tag !== '') {
                $this->db->execute(
                    'INSERT INTO status_tags (status_id, tag) VALUES (:s, :t) ON CONFLICT DO NOTHING',
                    ['s' => $statusId, 't' => mb_substr($tag, 0, 64)]
                );
            }
        }
    }

    /** Extracts #hashtags from plain text or HTML content. @return array<int, string> */
    public static function extractTags(string $content, bool $isHtml = false): array
    {
        $text = $isHtml ? html_entity_decode(strip_tags($content)) : html_entity_decode($content);
        preg_match_all('/#([\p{L}\p{N}_]{1,64})/u', $text, $m);

        return $m[1] ?? [];
    }

    /** @return array<int, array<string, mixed>> */
    public function byTag(string $tag, ?int $viewerAccountId = null, ?string $maxId = null, int $limit = 20): array
    {
        $params = ['t' => mb_strtolower(trim($tag, '#')), 'limit' => min(max($limit, 1), 40)];
        if ($viewerAccountId !== null) {
            $params['viewer'] = $viewerAccountId;
        }
        $max = '';
        if ($maxId !== null) {
            $params['max'] = (int) $maxId;
            $max = ' AND s.id < :max';
        }

        return $this->db->query(
            "SELECT DISTINCT s.*, a.username, a.host AS domain_host
             FROM status_tags st
             JOIN statuses s ON s.id = st.status_id AND s.deleted_at IS NULL
             JOIN accounts a ON a.id = s.account_id
             WHERE lower(st.tag) = :t AND a.disabled = false
               AND s.visibility = 'public'
               {$this->excludeHidden($viewerAccountId)}
               {$max}
             ORDER BY s.id DESC
             LIMIT :limit",
            $params
        );
    }

    /** Popular hashtags matching a search term. @return array<int, array{name: string, count: int}> */
    public function searchTags(string $term, int $limit = 20): array
    {
        $rows = $this->db->query(
            "SELECT st.tag, count(*) AS uses
             FROM status_tags st
             JOIN statuses s ON s.id = st.status_id AND s.deleted_at IS NULL
             WHERE lower(st.tag) LIKE :p
             GROUP BY st.tag
             ORDER BY uses DESC, st.tag
             LIMIT :limit",
            ['p' => '%' . mb_strtolower(ltrim($term, '#')) . '%', 'limit' => min(max($limit, 1), 40)]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['name' => (string) $row['tag'], 'count' => (int) $row['uses']];
        }

        return $out;
    }

    /** @param array<int, int|string> $mediaIds @param array<int, int> $mentionedIds */
    public function schedule(int $accountId, string $text, string $visibility, ?int $inReplyTo, ?string $language, string $spoilerText, bool $sensitive, array $mediaIds, array $mentionedIds, string $scheduledAtIso): int
    {
        $this->db->execute(
            'INSERT INTO scheduled_statuses
                 (account_id, text, visibility, in_reply_to_id, language, spoiler_text, sensitive, media_ids, mentioned_ids, scheduled_at)
             VALUES (:a, :t, :v, :r, :l, :s, :n, :m, :x, :at)',
            [
                'a' => $accountId,
                't' => $text,
                'v' => $visibility,
                'r' => $inReplyTo,
                'l' => $language,
                's' => $spoilerText,
                'n' => $sensitive,
                'm' => json_encode(array_values($mediaIds)),
                'x' => json_encode(array_values($mentionedIds)),
                'at' => $scheduledAtIso,
            ]
        );

        return (int) $this->db->queryOne('SELECT max(id) FROM scheduled_statuses WHERE account_id = :a', ['a' => $accountId])['max'];
    }

    /** @return array<int, array<string, mixed>> */
    public function scheduledFor(int $accountId, ?string $maxId = null, int $limit = 20): array
    {
        $params = ['a' => $accountId, 'limit' => min(max($limit, 1), 40)];
        $max = '';
        if ($maxId !== null) {
            $params['max'] = (int) $maxId;
            $max = ' AND id < :max';
        }

        return $this->db->query(
            "SELECT * FROM scheduled_statuses WHERE account_id = :a {$max} ORDER BY id DESC LIMIT :limit",
            $params
        );
    }

    /** @return array<string, mixed>|null */
    public function findScheduled(int $id, int $accountId): ?array
    {
        return $this->db->queryOne(
            'SELECT * FROM scheduled_statuses WHERE id = :i AND account_id = :a',
            ['i' => $id, 'a' => $accountId]
        );
    }

    public function reschedule(int $id, int $accountId, string $scheduledAtIso): void
    {
        $this->db->execute(
            'UPDATE scheduled_statuses SET scheduled_at = :at WHERE id = :i AND account_id = :a',
            ['at' => $scheduledAtIso, 'i' => $id, 'a' => $accountId]
        );
    }

    public function cancelScheduled(int $id, int $accountId): void
    {
        $this->db->execute(
            'DELETE FROM scheduled_statuses WHERE id = :i AND account_id = :a',
            ['i' => $id, 'a' => $accountId]
        );
    }

    /** @return array<int, array<string, mixed>> due rows with author context */
    public function dueScheduled(): array
    {
        return $this->db->query(
            'SELECT ss.*, a.domain_id AS account_domain_id, a.username AS account_username,
                    u.id AS user_id, d.host AS domain_host, d.id AS domain_id, d.disabled AS domain_disabled
             FROM scheduled_statuses ss
             JOIN accounts a ON a.id = ss.account_id
             JOIN users u ON u.id = a.user_id
             JOIN domains d ON d.id = a.domain_id
             WHERE ss.scheduled_at <= now()
             ORDER BY ss.scheduled_at
             LIMIT 50'
        );
    }

    public function deleteScheduledRow(int $id): void
    {
        $this->db->execute('DELETE FROM scheduled_statuses WHERE id = :i', ['i' => $id]);
    }

    /** @param array<int, string> $tags */
    public function updateStatus(int $statusId, string $content, string $spoilerText, bool $sensitive, array $tags): void
    {
        $this->db->execute(
            'UPDATE statuses SET content = :c, spoiler_text = :s, sensitive = :n, edited_at = now()
             WHERE id = :i',
            ['c' => $content, 's' => $spoilerText, 'n' => $sensitive, 'i' => $statusId]
        );
        $this->db->execute('DELETE FROM status_tags WHERE status_id = :i', ['i' => $statusId]);
        $this->setTags($statusId, $tags);
    }

    public function followTag(int $accountId, string $tag): void
    {
        $this->db->execute(
            'INSERT INTO tag_follows (account_id, tag) VALUES (:a, :t) ON CONFLICT DO NOTHING',
            ['a' => $accountId, 't' => mb_strtolower(mb_substr(trim($tag, '#'), 0, 64))]
        );
    }

    public function unfollowTag(int $accountId, string $tag): void
    {
        $this->db->execute(
            'DELETE FROM tag_follows WHERE account_id = :a AND tag = :t',
            ['a' => $accountId, 't' => mb_strtolower(trim($tag, '#'))]
        );
    }

    public function followsTag(int $accountId, string $tag): bool
    {
        return $this->db->queryOne(
            'SELECT 1 FROM tag_follows WHERE account_id = :a AND tag = :t',
            ['a' => $accountId, 't' => mb_strtolower(trim($tag, '#'))]
        ) !== null;
    }

    /** @return array<int, string> */
    public function followedTags(int $accountId): array
    {
        return array_map(
            static fn (array $r): string => (string) $r['tag'],
            $this->db->query('SELECT tag FROM tag_follows WHERE account_id = :a ORDER BY created_at DESC', ['a' => $accountId])
        );
    }

    public function addFeaturedTag(int $accountId, string $tag): int
    {
        $tag = mb_strtolower(mb_substr(trim($tag, '#'), 0, 64));
        if ($tag === '') {
            throw new \InvalidArgumentException('Tag name is required.');
        }
        $this->db->execute(
            'INSERT INTO featured_tags (account_id, tag) VALUES (:a, :t) ON CONFLICT (account_id, tag) DO NOTHING',
            ['a' => $accountId, 't' => $tag]
        );

        return (int) $this->db->queryOne('SELECT id FROM featured_tags WHERE account_id = :a AND tag = :t', ['a' => $accountId, 't' => $tag])['id'];
    }

    public function removeFeaturedTag(int $accountId, int $featuredTagId): void
    {
        $this->db->execute(
            'DELETE FROM featured_tags WHERE id = :i AND account_id = :a',
            ['i' => $featuredTagId, 'a' => $accountId]
        );
    }

    /** @return array<int, array{id: int, tag: string, statuses_count: int}> */
    public function featuredTagsOf(int $accountId): array
    {
        $rows = $this->db->query(
            'SELECT f.id, f.tag,
                    (SELECT count(*) FROM status_tags st JOIN statuses s ON s.id = st.status_id
                     WHERE lower(st.tag) = f.tag AND s.account_id = :a AND s.deleted_at IS NULL) AS uses
             FROM featured_tags f WHERE f.account_id = :a ORDER BY f.created_at DESC',
            ['a' => $accountId]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['id' => (int) $row['id'], 'tag' => (string) $row['tag'], 'statuses_count' => (int) $row['uses']];
        }

        return $out;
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
        $params = ['me' => $accountId, 'limit' => min(max($limit, 1), 40), 'viewer' => $accountId];
        $max = '';
        if ($maxId !== null) {
            $params['max'] = (int) $maxId;
            $max = ' AND s.id < :max';
        }

        return $this->db->query(
            "SELECT s.*, a.username, a.host AS domain_host
             FROM statuses s
             JOIN accounts a ON a.id = s.account_id
                                       WHERE s.deleted_at IS NULL AND a.disabled = false
               AND s.visibility = 'direct'
               AND (s.account_id = :me
                    OR EXISTS (SELECT 1 FROM mentions m WHERE m.status_id = s.id AND m.account_id = :me))
               {$this->excludeHidden($accountId)}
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
                "SELECT s.*, a.username, a.host AS domain_host
                 FROM statuses s
                 JOIN accounts a ON a.id = s.account_id
                                                   WHERE s.in_reply_to_id IN ({$in}) AND s.deleted_at IS NULL AND a.disabled = false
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
