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
            'SELECT a.*, a.username, a.disabled, a.host AS domain_host
             FROM accounts a
                                       WHERE a.id = :i',
            ['i' => $id]
        );
    }

    /** @return array<string, mixed>|null */
    public function findByUserId(int $userId): ?array
    {
        return $this->db->queryOne(
            'SELECT a.*, a.username, a.disabled, a.host AS domain_host
             FROM accounts a
                                       WHERE a.user_id = :i',
            ['i' => $userId]
        );
    }

    public function block(int $accountId, int $targetAccountId): void
    {
        if ($accountId === $targetAccountId) {
            return;
        }
        $this->db->execute(
            'INSERT INTO account_blocks (account_id, target_account_id) VALUES (:a, :t) ON CONFLICT DO NOTHING',
            ['a' => $accountId, 't' => $targetAccountId]
        );
        // Blocking severs the follow in both directions.
        $this->unfollow($accountId, $targetAccountId);
        $this->unfollow($targetAccountId, $accountId);
    }

    public function unblock(int $accountId, int $targetAccountId): void
    {
        $this->db->execute(
            'DELETE FROM account_blocks WHERE account_id = :a AND target_account_id = :t',
            ['a' => $accountId, 't' => $targetAccountId]
        );
    }

    public function blocks(int $accountId, int $targetAccountId): bool
    {
        return $this->db->queryOne(
            'SELECT 1 FROM account_blocks WHERE account_id = :a AND target_account_id = :t',
            ['a' => $accountId, 't' => $targetAccountId]
        ) !== null;
    }

    public function blockedBy(int $accountId, int $targetAccountId): bool
    {
        return $this->blocks($targetAccountId, $accountId);
    }

    public function mute(int $accountId, int $targetAccountId): void
    {
        if ($accountId === $targetAccountId) {
            return;
        }
        $this->db->execute(
            'INSERT INTO account_mutes (account_id, target_account_id) VALUES (:a, :t) ON CONFLICT DO NOTHING',
            ['a' => $accountId, 't' => $targetAccountId]
        );
    }

    public function unmute(int $accountId, int $targetAccountId): void
    {
        $this->db->execute(
            'DELETE FROM account_mutes WHERE account_id = :a AND target_account_id = :t',
            ['a' => $accountId, 't' => $targetAccountId]
        );
    }

    public function mutes(int $accountId, int $targetAccountId): bool
    {
        return $this->db->queryOne(
            'SELECT 1 FROM account_mutes WHERE account_id = :a AND target_account_id = :t',
            ['a' => $accountId, 't' => $targetAccountId]
        ) !== null;
    }

    /** @return array<int, array<string, mixed>> accounts blocked or muted by the viewer */
    public function accountList(string $table, int $accountId, ?string $maxId = null, int $limit = 40): array
    {
        $params = ['a' => $accountId, 'limit' => min(max($limit, 1), 80)];
        $max = '';
        if ($maxId !== null) {
            $params['max'] = (int) $maxId;
            $max = ' AND b.row_num < :max';
        }

        return $this->db->query(
            "SELECT a.*, a.username, a.host AS domain_host, b.row_num
             FROM (
                 SELECT target_account_id, row_number() OVER (ORDER BY created_at DESC, target_account_id DESC) AS row_num
                 FROM {$table} WHERE account_id = :a
             ) b
             JOIN accounts a ON a.id = b.target_account_id
             WHERE a.disabled = false {$max}
             ORDER BY b.row_num
             LIMIT :limit",
            $params
        );
    }

    public function domainBlock(int $accountId, string $domain): void
    {
        $domain = strtolower(trim($domain));
        if ($domain === '') {
            throw new \InvalidArgumentException('Domain is required.');
        }
        $this->db->execute(
            'INSERT INTO domain_blocks (account_id, domain) VALUES (:a, :d) ON CONFLICT DO NOTHING',
            ['a' => $accountId, 'd' => $domain]
        );
    }

    public function domainUnblock(int $accountId, string $domain): void
    {
        $this->db->execute(
            'DELETE FROM domain_blocks WHERE account_id = :a AND domain = :d',
            ['a' => $accountId, 'd' => strtolower(trim($domain))]
        );
    }

    /** @return array<int, string> */
    public function domainBlocks(int $accountId): array
    {
        return array_map(
            static fn (array $r): string => (string) $r['domain'],
            $this->db->query('SELECT domain FROM domain_blocks WHERE account_id = :a ORDER BY created_at DESC', ['a' => $accountId])
        );
    }

    public function setProfileMedia(int $accountId, string $column, ?string $url): void
    {
        if (!in_array($column, ['avatar_url', 'header_url'], true)) {
            throw new \InvalidArgumentException('Bad media column.');
        }
        $this->db->execute(
            "UPDATE accounts SET {$column} = :u WHERE id = :i",
            ['u' => $url, 'i' => $accountId]
        );
    }

    public function setDefaultLanguage(int $accountId, string $language): void
    {
        // Canonical BCP 47 shape: "cs", "en-US".
        if (preg_match('/^([a-z]{2,3})(?:-([A-Za-z0-9]{2,8}))?$/', trim($language), $m) === 1) {
            $language = strtolower($m[1]) . (isset($m[2]) ? '-' . strtoupper($m[2]) : '');
        } elseif (trim($language) !== '') {
            throw new \InvalidArgumentException('language must be an ISO code such as "cs" or "en-US".');
        } else {
            $language = '';
        }
        $this->db->execute(
            'UPDATE accounts SET default_language = :l WHERE id = :i',
            ['l' => $language, 'i' => $accountId]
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
        return $this->accountsWhere('a.id IN (SELECT target_account_id FROM follows WHERE account_id = :i AND pending = false)', ['i' => $accountId]);
    }

    /** @param array<string, mixed> $params @return array<int, array<string, mixed>> */
    private function accountsWhere(string $where, array $params): array
    {
        return $this->db->query(
            "SELECT a.*, a.username, a.disabled, a.host AS domain_host
             FROM accounts a
                                       WHERE {$where} AND a.disabled = false",
            $params
        );
    }
}
