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
        private readonly AccountRepo $accounts,
        private readonly MediaRepo $media,
        private readonly StatusRepo $statuses,
        private readonly DomainRepo $domains,
    ) {
    }

    /** @param array<string, mixed> $accountRow */
    public function account(array $accountRow, int $viewerAccountId, ?string $viewerDomainHost = null): array
    {
        $host = (string) $accountRow['domain_host'];
        $username = (string) $accountRow['username'];
        $id = (int) $accountRow['id'];
        $sameDomain = $viewerDomainHost === null || $viewerDomainHost === $host;
        $acct = $sameDomain ? $username : $username . '@' . $host;
        /** @var array<int, array<string, mixed>> $followers */
        $followers = $this->accounts->followersOf($id);
        $following = $this->accounts->followingOf($id);

        return [
            'id' => (string) $id,
            'username' => $username,
            'acct' => $acct,
            'display_name' => (string) $accountRow['display_name'],
            'locked' => (bool) $accountRow['locked'],
            'bot' => (bool) $accountRow['bot'],
            'discoverable' => (bool) $accountRow['discoverable'],
            'group' => false,
            'created_at' => $this->date((string) $accountRow['created_at']),
            'note' => (string) $accountRow['note'],
            'url' => "https://{$host}/@{$username}",
            'uri' => "https://{$host}/users/{$username}",
            'avatar' => "https://{$host}/media/default_avatar",
            'avatar_static' => "https://{$host}/media/default_avatar",
            'header' => "https://{$host}/media/default_header",
            'header_static' => "https://{$host}/media/default_header",
            'followers_count' => count($followers),
            'following_count' => count($following),
            'statuses_count' => count($this->statuses->byAccount($id, null, 200)),
            'last_status_at' => null,
            'fields' => $accountRow['fields'] ?? [],
            'emojis' => [],
            'following' => $this->accounts->follows($viewerAccountId, $id),
        ];
    }

    /** @param array<string, mixed> $userRow @param array<string, mixed> $accountRow */
    public function credentialAccount(array $userRow, array $accountRow, int $viewerAccountId): array
    {
        return $this->account($accountRow, $viewerAccountId, (string) $accountRow['domain_host']) + [
            'source' => [
                'privacy' => 'public',
                'sensitive' => false,
                'language' => '',
                'note' => (string) $accountRow['note'],
                'fields' => $accountRow['fields'] ?? [],
                'follow_requests_count' => 0,
            ],
            'role' => ['id' => (string) $userRow['id'], 'name' => (string) $userRow['role'], 'color' => ''],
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

        $status = [
            'id' => (string) $id,
            'created_at' => $this->date((string) $statusRow['created_at']),
            'in_reply_to_id' => $statusRow['in_reply_to_id'] === null ? null : (string) (int) $statusRow['in_reply_to_id'],
            'in_reply_to_account_id' => null,
            'sensitive' => (bool) $statusRow['sensitive'],
            'spoiler_text' => (string) $statusRow['spoiler_text'],
            'visibility' => (string) $statusRow['visibility'],
            'language' => $statusRow['language'],
            'uri' => sprintf('https://%s/users/%s/statuses/%d', $statusRow['domain_host'], $statusRow['username'], $id),
            'url' => sprintf('https://%s/@%s/%d', $statusRow['domain_host'], $statusRow['username'], $id),
            'replies_count' => count($replies),
            'reblogs_count' => count($reblogs),
            'favourites_count' => $favCount,
            'favourited' => $favourited,
            'reblogged' => false,
            'muted' => false,
            'bookmarked' => false,
            'pinned' => false,
            'content' => $this->htmlContent((string) $statusRow['content']),
            'filtered' => [],
            'reblog' => null,
            'account' => $account === null ? null : $this->account($account, $viewerAccountId, (string) $statusRow['domain_host']),
            'media_attachments' => array_map(fn (array $m): array => $this->mediaAttachment($m), $mediaRows),
            'mentions' => [],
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
            'remote_url' => null,
            'text_url' => null,
            'meta' => [],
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
            'blocking' => false,
            'blocked_by' => false,
            'muting' => false,
            'muting_notifications' => false,
            'requested' => false,
            'domain_blocking' => false,
            'endorsed' => false,
            'note' => '',
        ];
    }

    private function htmlContent(string $content): string
    {
        return '<p>' . htmlspecialchars($content, ENT_QUOTES, 'UTF-8') . '</p>';
    }

    private function date(string $iso): string
    {
        return (new \DateTimeImmutable($iso))->format('Y-m-d\TH:i:s.uP');
    }
}
