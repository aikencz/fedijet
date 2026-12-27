<?php

declare(strict_types=1);

namespace Fedijet\Api;

use Fedijet\Ctx;
use Fedijet\Log\Log;

/**
 * Shared status publishing core: used by the API postStatus handler and by
 * the schedule:publish console command.
 */
final class Publisher
{
    /**
     * Publishes a status and federates it. Returns the stored row (with uri).
     * @param array<int, int|string> $mediaIds
     * @param array<int, int> $mentionedIds
     * @return array<string, mixed>
     */
    public static function publish(
        Ctx $x,
        string $content,
        string $visibility,
        ?int $inReplyTo,
        ?string $language,
        string $spoilerText,
        bool $sensitive,
        array $mediaIds,
        array $mentionedIds,
    ): array {
        $c = $x->c;
        $accountId = (int) $x->account['id'];
        $user = $x->user ?? throw new \LogicException('Publisher requires an authenticated user context.');
        $statusId = $c->statuses()->create(
            (int) $x->account['domain_id'],
            $accountId,
            $content,
            $visibility,
            $inReplyTo,
            $language,
            $spoilerText,
            $sensitive,
            mentionedAccountIds: $mentionedIds,
        );
        foreach ($mediaIds as $mid) {
            $c->media()->attach((int) $mid, $accountId, $statusId);
        }
        foreach ($mentionedIds as $mentionedId) {
            if ((int) $mentionedId !== $accountId) {
                $c->notifications()->create(
                    (int) $mentionedId,
                    'mention',
                    $accountId,
                    $statusId,
                    'mention:' . $statusId . ':' . $accountId
                );
            }
        }
        $row = $c->statuses()->find($statusId) ?? throw new \RuntimeException('Could not create status.');
        Log::debug('status: created', [
            'id' => $statusId,
            'author' => $x->account['username'],
            'visibility' => $visibility,
            'scheduled' => true,
            'has_remote_followers' => $c->db()->queryOne(
                'SELECT 1 FROM follows f JOIN accounts a ON a.id = f.account_id
                 WHERE f.target_account_id = :t AND a.is_remote = true LIMIT 1',
                ['t' => $accountId]
            ) !== null,
        ]);
        $c->statuses()->setTags($statusId, \Fedijet\Repo\StatusRepo::extractTags($content));
        // Canonical AP URI for local statuses so remote interactions can map back.
        $cUri = \Fedijet\Fed\Actor::baseUrl($c, (int) $x->account['domain_id'])
            . '/users/' . $x->account['username'] . '/statuses/' . $statusId;
        $c->db()->execute('UPDATE statuses SET uri = :u WHERE id = :i AND uri IS NULL', ['u' => $cUri, 'i' => $statusId]);
        $row['uri'] = $cUri;
        $activity = \Fedijet\Fed\Activity::createActivity($c, $row);
        if (in_array($visibility, ['public', 'unlisted'], true)) {
            \Fedijet\Fed\Deliver::toFollowers($c, $activity, $user, $accountId);
        } else {
            // Direct/private messages reach the mentioned remote accounts' inboxes.
            foreach ($mentionedIds as $mentionedId) {
                \Fedijet\Fed\Deliver::toActorInbox($c, $activity, $user, (int) $mentionedId);
            }
        }

        return $row;
    }

    /**
     * Mastodon ScheduledStatus shape for a scheduled_statuses row.
     * @param array<string, mixed> $row
     * @param array<int, array<string, mixed>> $mediaRows
     * @return array<string, mixed>
     */
    public static function scheduledJson(array $row, array $mediaRows, Serializers $serializers): array
    {
        $mediaIds = is_array($row['media_ids']) ? $row['media_ids'] : json_decode((string) $row['media_ids'], true) ?? [];
        $mentionedIds = is_array($row['mentioned_ids']) ? $row['mentioned_ids'] : json_decode((string) $row['mentioned_ids'], true) ?? [];
        $iso = (new \DateTimeImmutable((string) $row['scheduled_at']))->format('Y-m-d\TH:i:s.000P');

        return [
            'id' => (string) (int) $row['id'],
            'scheduled_at' => $iso,
            'media_attachments' => array_map(static fn (array $m): array => $serializers->mediaAttachment($m), $mediaRows),
            'params' => [
                'text' => (string) $row['text'],
                'media_ids' => array_map(static fn ($id): string => (string) $id, is_array($mediaIds) ? $mediaIds : []),
                'sensitive' => (bool) $row['sensitive'],
                'spoiler_text' => (string) $row['spoiler_text'],
                'visibility' => (string) $row['visibility'],
                'language' => $row['language'],
                'in_reply_to_id' => $row['in_reply_to_id'] === null ? null : (string) (int) $row['in_reply_to_id'],
                'application_id' => null,
                'scheduled_at' => $iso,
                'id' => (string) (int) $row['id'],
                'with_rate_limit' => false,
            ],
            'mentioned_ids' => $mentionedIds,
        ];
    }
}
