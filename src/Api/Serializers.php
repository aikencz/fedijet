<?php

declare(strict_types=1);

namespace Fedijet\Api;

use Fedijet\Repo\AccountRepo;
use Fedijet\Repo\DomainRepo;
use Fedijet\Repo\MediaRepo;
use Fedijet\Repo\StatusRepo;

/**
 * Serializes DB rows into Mastodon API v1 JSON shapes.
 */
final class Serializers
{
    public function __construct(
        private readonly \Fedijet\Db\Connection $db,
        private readonly AccountRepo $accounts,
        private readonly MediaRepo $media,
        private readonly StatusRepo $statuses,
        private readonly DomainRepo $domains,
        private readonly \Fedijet\Repo\EmojiRepo $emojis,
    ) {
    }

    /** Replaces :shortcode: with an <img> tag for local custom emoji. */
    private function renderEmojis(string $content): string
    {
        if (!str_contains($content, ':')) {
            return $content;
        }
        $base = \Fedijet\Fed\Actor::staticBaseUrl($this->domains, null, \Fedijet\App::currentHost());
        foreach ($this->emojis->map($base) as $shortcode => $url) {
            $content = str_replace(
                ':' . $shortcode . ':',
                '<img src="' . $url . '" alt=":' . $shortcode . ':" title=":' . $shortcode . ':" class="emoji" loading="lazy">',
                $content
            );
        }

        return $content;
    }

    /** @param array<string, mixed> $listRow */
    public function list(array $listRow): array
    {
        return [
            'id' => (string) (int) $listRow['id'],
            'title' => (string) $listRow['title'],
            'replies_policy' => (string) ($listRow['replies_policy'] ?? 'list'),
            'exclusive' => false,
        ];
    }

    /** @param array<string, mixed> $accountRow */
    public function account(array $accountRow, int $viewerAccountId, ?string $viewerDomainHost = null): array
    {
        $host = (string) ($accountRow['domain_host'] ?? $accountRow['host'] ?? '');
        $username = (string) ($accountRow['username'] ?? '');
        $id = (int) $accountRow['id'];
        $isRemote = (bool) ($accountRow['is_remote'] ?? false);
        $sameDomain = $viewerDomainHost === null || $viewerDomainHost === $host;
        $acct = ($isRemote || !$sameDomain) ? $username . '@' . $host : $username;
        /** @var array<int, array<string, mixed>> $followers */
        $followers = $this->accounts->followersOf($id);
        $following = $this->accounts->followingOf($id);
        $fields = $this->fields($accountRow);
        $baseUrl = $isRemote ? '' : $this->baseUrl((int) ($accountRow['domain_id'] ?? 0), $host);
        $url = $isRemote
            ? (string) ($accountRow['url'] ?? $accountRow['uri'] ?? "https://{$host}/@{$username}")
            : "{$baseUrl}/@{$username}";
        $defaultHost = $isRemote ? ($viewerDomainHost ?: $host) : null;
        $defaultBase = \Fedijet\Fed\Actor::staticBaseUrl($this->domains, $isRemote ? null : (int) ($accountRow['domain_id'] ?? 0), $defaultHost);
        $defaultAvatar = $defaultBase . '/media/default_avatar.png';
        $defaultHeader = $defaultBase . '/media/default_header.png';
        $avatar = (string) ($accountRow['avatar_url'] ?? '');
        if ($avatar === '') {
            $avatar = $defaultAvatar;
        }
        $header = (string) ($accountRow['header_url'] ?? '');
        if ($header === '') {
            $header = $defaultHeader;
        }

        return [
            'id' => (string) $id,
            'username' => $username,
            'acct' => $acct,
            'is_remote' => $isRemote,
            'display_name' => (string) $accountRow['display_name'],
            'locked' => (bool) $accountRow['locked'],
            'bot' => (bool) $accountRow['bot'],
            'discoverable' => (bool) $accountRow['discoverable'],
            'group' => false,
            'created_at' => $this->date((string) $accountRow['created_at']),
            'note' => (string) $accountRow['note'],
            'url' => $url,
            'uri' => $isRemote ? (string) ($accountRow['uri'] ?? $url) : "{$baseUrl}/users/{$username}",
            'avatar' => $avatar,
            'avatar_static' => $avatar,
            'header' => $header,
            'header_static' => $header,
            'followers_count' => count($followers),
            'following_count' => count($following),
            'statuses_count' => count($this->statuses->byAccount($id, $viewerAccountId, null, 200)),
            'last_status_at' => null,
            'fields' => $fields,
            'emojis' => [],
            'following' => $this->accounts->follows($viewerAccountId, $id),
        ];
    }

    /** @param array<string, mixed> $notificationRow @param array<string, mixed>|null $statusRow */
    public function notification(array $notificationRow, int $viewerAccountId, ?array $statusRow = null): array
    {
        $origin = $this->accounts->find((int) $notificationRow['origin_account_id']);
        $out = [
            'id' => (string) (int) $notificationRow['id'],
            'type' => (string) $notificationRow['type'],
            'created_at' => $this->date((string) $notificationRow['created_at']),
            'account' => $origin === null ? null : $this->account($origin, $viewerAccountId),
            'status' => null,
        ];
        if ($statusRow !== null) {
            $out['status'] = $this->status($statusRow, $viewerAccountId);
        }

        return $out;
    }

    private function baseUrl(int $domainId, string $host): string
    {
        $base = $this->domains->getSetting($domainId, 'http.base_url');
        if (is_string($base) && $base !== '') {
            return rtrim($base, '/');
        }

        return 'https://' . $host;
    }

    /** @param array<string, mixed> $userRow @param array<string, mixed> $accountRow */
    public function credentialAccount(array $userRow, array $accountRow, int $viewerAccountId): array
    {
        $fields = $this->fields($accountRow);

        return $this->account($accountRow, $viewerAccountId, (string) ($accountRow['domain_host'] ?? $accountRow['host'] ?? '')) + [
            'source' => [
                'privacy' => 'public',
                'sensitive' => false,
                'language' => (string) ($accountRow['default_language'] ?? ''),
                'default_language' => (string) ($accountRow['default_language'] ?? ''),
                'note' => (string) $accountRow['note'],
                'fields' => $fields,
                'follow_requests_count' => 0,
            ],
            'role' => $this->role((string) $userRow['role'], (int) $userRow['id']),
        ];
    }

    /** @param array<string, mixed> $statusRow */
    public function status(array $statusRow, int $viewerAccountId): array
    {
        $id = (int) $statusRow['id'];
        $account = $this->accounts->find((int) $statusRow['account_id']);
        $mediaRows = $this->media->forStatus($id);
        $favourited = $this->statuses->favourited($viewerAccountId, $id);
        $favCount = $this->statuses->favouriteCounts([$id])[$id] ?? 0;
        $replies = $this->statuses->context($id)[1];
        $reblogs = $this->statuses->reblogsOf($id);

        $isRemote = $account !== null && (bool) ($account['is_remote'] ?? false);
        $statusUri = (string) ($statusRow['uri'] ?? '')
            ?: sprintf('https://%s/users/%s/statuses/%d', (string) ($statusRow['domain_host'] ?? $statusRow['host'] ?? ''), (string) $statusRow['username'], $id);
        $content = (bool) ($statusRow['content_is_html'] ?? false)
            ? (string) $statusRow['content']
            : $this->htmlContent((string) $statusRow['content']);
        $content = $this->renderEmojis($content);
        $status = [
            'id' => (string) $id,
            'created_at' => $this->date((string) $statusRow['created_at']),
            'in_reply_to_id' => $statusRow['in_reply_to_id'] === null ? null : (string) (int) $statusRow['in_reply_to_id'],
            'in_reply_to_account_id' => null,
            'sensitive' => (bool) $statusRow['sensitive'],
            'spoiler_text' => (string) $statusRow['spoiler_text'],
            'visibility' => (string) $statusRow['visibility'],
            'language' => $statusRow['language'],
            'uri' => $statusUri,
            'url' => $this->webUrl($statusRow, $id),
            'replies_count' => count($replies),
            'reblogs_count' => count($reblogs),
            'favourites_count' => $favCount,
            'favourited' => $favourited,
            'reblogged' => $this->statuses->rebloggedBy($viewerAccountId, $id),
            'muted' => false,
            'bookmarked' => $this->statuses->bookmarked($viewerAccountId, $id),
            'pinned' => $this->statuses->pinned($viewerAccountId, $id),
            'edited_at' => $statusRow['edited_at'] === null ? null : $this->date((string) $statusRow['edited_at']),
            'quote_id' => ($quoted = $this->quotedStatus($statusRow)) === null ? null : (string) (int) $quoted['id'],
            'quote' => $quoted === null ? null : $this->status($quoted, $viewerAccountId),
            'content' => $content,
            'filtered' => [],
            'reblog' => null,
            'account' => $account === null ? null : $this->account($account, $viewerAccountId, (string) ($statusRow['domain_host'] ?? $account['domain_host'] ?? $account['host'] ?? '')),
            'media_attachments' => array_map(fn (array $m): array => $this->mediaAttachment($m), $mediaRows),
            'mentions' => array_map(function (array $m) use ($statusRow): array {
                $sameDomain = ($statusRow['domain_host'] ?? '') === $m['domain_host'];

                return [
                    'id' => (string) $m['account_id'],
                    'username' => $m['username'],
                    'acct' => $sameDomain ? $m['username'] : $m['username'] . '@' . $m['domain_host'],
                    'url' => 'https://' . $m['domain_host'] . '/@' . $m['username'],
                ];
            }, $this->statuses->mentionsFor($id)),
            'tags' => [],
            'emojis' => [],
            'card' => null,
            'poll' => null,
            'application' => null,
        ];

        if ($statusRow['in_reply_to_id'] !== null) {
            $parent = $this->statuses->find((int) $statusRow['in_reply_to_id']);
            $status['in_reply_to_account_id'] = $parent === null ? null : (string) (int) $parent['account_id'];
        }
        if ($statusRow['reblog_of_id'] !== null) {
            $orig = $this->statuses->find((int) $statusRow['reblog_of_id']);
            if ($orig !== null) {
                $status['reblog'] = $this->status($orig, $viewerAccountId);
            }
            // Mirror the favourited state of the boosted original onto the
            // wrapper's top level: some clients (Fedilab) apply the top-level
            // flags to the displayed card, which would otherwise lose the
            // viewer's favourite state on the original.
            if ($status['reblog'] !== null) {
                $status['favourited'] = $status['reblog']['favourited'];
                $status['favourites_count'] = $status['reblog']['favourites_count'];
                $status['reblogged'] = $status['reblog']['reblogged'];
                $status['reblogs_count'] = $status['reblog']['reblogs_count'];
            }
        }

        return $status;
    }

    /** @param array<string, mixed> $mediaRow */
    public function mediaAttachment(array $mediaRow): array
    {
        $host = $this->domains->find((int) $mediaRow['domain_id'])['host'] ?? '';
        $mime = (string) $mediaRow['mime_type'];
        $type = match (true) {
            str_starts_with($mime, 'video/') => 'video',
            str_starts_with($mime, 'audio/') => 'audio',
            default => 'image',
        };

        return [
            'id' => (string) (int) $mediaRow['id'],
            'type' => $type,
            'url' => "https://{$host}/media/" . (int) $mediaRow['id'],
            'preview_url' => "https://{$host}/media/" . (int) $mediaRow['id'],
            'remote_url' => $mediaRow['remote_url'] ?? null,
            'text_url' => null,
            'meta' => (object) (json_decode((string) ($mediaRow['meta'] ?? '{}'), true) ?? []),
            'description' => $mediaRow['description'],
            'blurhash' => null,
        ];
    }

    /** @param array<string, mixed> $targetAccountRow */
    public function relationship(int $viewerAccountId, array $targetAccountRow): array
    {
        $targetId = (int) $targetAccountRow['id'];

        return [
            'id' => (string) $targetId,
            'following' => $this->accounts->follows($viewerAccountId, $targetId),
            'showing_reblogs' => true,
            'notifying' => false,
            'followed_by' => $this->accounts->follows($targetId, $viewerAccountId),
            'blocking' => $this->accounts->blocks($viewerAccountId, $targetId),
            'blocked_by' => $this->accounts->blockedBy($viewerAccountId, $targetId),
            'muting' => $this->accounts->mutes($viewerAccountId, $targetId),
            'muting_notifications' => false,
            'requested' => false,
            'domain_blocking' => false,
            'endorsed' => false,
            'note' => '',
        ];
    }

    /**
     * PostgreSQL jsonb arrives as a JSON string; clients expect an array of
     * {name, value, verified_at} objects. jsonb string "[]" would otherwise be
     * emitted as "\"[]\"" and break strict client parsers (Fedilab/GSON).
     * @param array<string, mixed> $accountRow
     * @return array<int, array<string, mixed>>
     */
    private function fields(array $accountRow): array
    {
        $raw = $accountRow['fields'] ?? '[]';
        $decoded = is_string($raw) ? json_decode($raw, true) : $decoded = $raw;
        if (!is_array($decoded)) {
            return [];
        }

        return array_map(static function (array $f): array {
            return [
                'name' => (string) ($f['name'] ?? ''),
                'value' => (string) ($f['value'] ?? ''),
                'verified_at' => $f['verified_at'] ?? null,
            ];
        }, $decoded);
    }

    /** @return array<string, mixed> */
    private function role(string $role, int $userId): array
    {
        return [
            'id' => $userId,
            'name' => $role,
            'color' => '',
            'permissions' => $role === 'user' ? '0' : '1048575',
            'highlighted' => $role !== 'user',
        ];
    }

    /** Mastodon web-URL shape (https://host/@user/id) used for quoting. */
    private function webUrl(array $statusRow, int $id): string
    {
        $host = (string) ($statusRow['domain_host'] ?? $statusRow['host'] ?? '');

        return 'https://' . $host . '/@' . (string) $statusRow['username'] . '/' . $id;
    }

    /**
     * Finds the quoted status when the content links to one: the local
     * web shape (https://host/@user/id) or an AP status URI we know.
     * @return array<string, mixed>|null
     */
    private function quotedStatus(array $statusRow): ?array
    {
        $content = (string) $statusRow['content'];
        if (!str_contains($content, 'http')) {
            return null;
        }
        $host = preg_quote((string) ($statusRow['domain_host'] ?? ''), '#');
        // Local web shape: https://host/@user/id
        if (preg_match('#https?://' . $host . '/@([a-zA-Z0-9_]+)/([0-9]+)#', $content, $m) === 1) {
            $quoted = $this->statuses->find((int) $m[2]);

            return $quoted !== null && $quoted['username'] === $m[1] ? $quoted : null;
        }
        // AP shape: resolve any known status URI linked in the content.
        if (preg_match_all('#https?://[^\s<>"\']+#', $content, $urls)) {
            foreach ($urls[0] as $url) {
                $row = $this->db->queryOne('SELECT s.*, a.username, a.host AS domain_host FROM statuses s JOIN accounts a ON a.id = s.account_id WHERE s.uri = :u AND s.deleted_at IS NULL', ['u' => $url]);

                return $row;
            }
        }

        return null;
    }

    private function htmlContent(string $content): string
    {
        return \Fedijet\Html\Content::render($content);
    }

    private function date(string $iso): string
    {
        return (new \DateTimeImmutable($iso))->format('Y-m-d\TH:i:s.uP');
    }
}
