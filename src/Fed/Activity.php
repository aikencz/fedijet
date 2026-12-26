<?php

declare(strict_types=1);

namespace Fedijet\Fed;

use Fedijet\Container;

/**
 * ActivityPub activity builders (outgoing shapes).
 */
final class Activity
{
    /**
     * @param array<string, mixed> $statusRow
     * @return array<string, mixed>
     */
    public static function createActivity(Container $c, array $statusRow): array
    {
        $account = $c->accounts()->find((int) $statusRow['account_id']);
        $actorUri = self::actorUri($c, $account);
        $base = ($account['is_remote'] ?? false) ? '' : Actor::baseUrl($c, (int) ($account['domain_id'] ?? 0));
        $statusUri = $statusRow['uri'] !== null && $statusRow['uri'] !== ''
            ? (string) $statusRow['uri']
            : $base . '/users/' . $account['username'] . '/statuses/' . $statusRow['id'];

        return [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $statusUri . '/activity',
            'type' => 'Create',
            'actor' => $actorUri,
            'published' => (new \DateTimeImmutable((string) $statusRow['created_at']))->format('Y-m-d\TH:i:s\Z'),
            'to' => ['https://www.w3.org/ns/activitystreams#Public'],
            'cc' => [$actorUri . '/followers'],
            'object' => self::noteObject($c, $statusRow, $statusUri),
        ];
    }

    /**
     * @param array<string, mixed> $statusRow
     * @return array<string, mixed>
     */
    public static function noteObject(Container $c, array $statusRow, string $statusUri): array
    {
        $account = $c->accounts()->find((int) $statusRow['account_id']);
        $inReplyTo = null;
        if ($statusRow['in_reply_to_id'] !== null) {
            $parent = $c->statuses()->find((int) $statusRow['in_reply_to_id']);
            if ($parent !== null) {
                $pAccount = $c->accounts()->find((int) $parent['account_id']);
                $inReplyTo = $parent['uri'] ?: Actor::baseUrl($c, (int) ($pAccount['domain_id'] ?? 0))
                    . '/users/' . $pAccount['username'] . '/statuses/' . $parent['id'];
            }
        }
        $tags = [];
        foreach ($c->statuses()->mentionsFor((int) $statusRow['id']) as $mention) {
            $mAccount = $c->accounts()->find($mention['account_id']);
            $tags[] = [
                'type' => 'Mention',
                'href' => self::actorUri($c, $mAccount),
                'name' => '@' . $mention['username'] . ($mention['domain_host'] ? '@' . $mention['domain_host'] : ''),
            ];
        }

        return [
            'id' => $statusUri,
            'type' => 'Note',
            'summary' => $statusRow['spoiler_text'] !== '' ? (string) $statusRow['spoiler_text'] : null,
            'content' => (string) $statusRow['content'],
            'inReplyTo' => $inReplyTo,
            'published' => (new \DateTimeImmutable((string) $statusRow['created_at']))->format('Y-m-d\TH:i:s\Z'),
            'url' => $statusUri,
            'attributedTo' => self::actorUri($c, $account),
            'to' => ['https://www.w3.org/ns/activitystreams#Public'],
            'cc' => [self::actorUri($c, $account) . '/followers'],
            'sensitive' => (bool) $statusRow['sensitive'],
            'tag' => $tags,
        ];
    }

    /** @param array<string, mixed>|null $accountRow */
    public static function actorUri(Container $c, ?array $accountRow): string
    {
        if ($accountRow === null) {
            return '';
        }
        if ((bool) $accountRow['is_remote']) {
            return (string) ($accountRow['uri'] ?? '');
        }

        return Actor::baseUrl($c, (int) $accountRow['domain_id']) . '/users/' . $accountRow['username'];
    }

    /** @return array<string, mixed> */
    public static function followActivity(string $actorUri, string $objectUri, string $apId): array
    {
        return [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $apId,
            'type' => 'Follow',
            'actor' => $actorUri,
            'object' => $objectUri,
        ];
    }

    /** @return array<string, mixed> */
    public static function acceptActivity(string $actorUri, array $object): array
    {
        return [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $actorUri . '#accepts/follows/' . bin2hex(random_bytes(8)),
            'type' => 'Accept',
            'actor' => $actorUri,
            'object' => $object,
        ];
    }

    /** @return array<string, mixed> */
    public static function likeActivity(string $actorUri, string $objectUri, string $apId): array
    {
        return [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $apId,
            'type' => 'Like',
            'actor' => $actorUri,
            'object' => $objectUri,
        ];
    }

    /** @return array<string, mixed> */
    public static function announceActivity(string $actorUri, string $objectUri, string $apId): array
    {
        return [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $apId,
            'type' => 'Announce',
            'actor' => $actorUri,
            'object' => $objectUri,
            'to' => ['https://www.w3.org/ns/activitystreams#Public'],
        ];
    }

    /** @return array<string, mixed> */
    public static function undoActivity(string $actorUri, array $object): array
    {
        return [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => ($object['id'] ?? $actorUri) . '/undo',
            'type' => 'Undo',
            'actor' => $actorUri,
            'object' => $object,
        ];
    }

    /** @return array<string, mixed> */
    public static function deleteActivity(string $actorUri, string $objectUri): array
    {
        return [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $objectUri . '#delete',
            'type' => 'Delete',
            'actor' => $actorUri,
            'object' => ['id' => $objectUri, 'type' => 'Tombstone'],
        ];
    }
}
