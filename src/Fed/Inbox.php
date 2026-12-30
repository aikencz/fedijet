<?php

declare(strict_types=1);

namespace Fedijet\Fed;

use Fedijet\Container;
use Fedijet\Http\Request;

/**
 * ActivityPub inbox: verifies HTTP signatures and processes incoming activities.
 */
final class Inbox
{
    /**
     * Handles POST to /users/{username}/inbox or the shared /inbox.
     * @param array<string, mixed> $targetUser local user row or null (shared inbox)
     */
    public static function receive(Container $c, array $requestHeaders, string $method, string $pathAndQuery, string $host, string $body, ?array $targetUser): int
    {
        $activity = json_decode($body, true);
        if (!is_array($activity) || !isset($activity['type'])) {
            \Fedijet\Log\Log::warning('inbox: invalid JSON body', ['target' => $targetUser['username'] ?? null, 'body_len' => strlen($body)]);

            return 400;
        }
        \Fedijet\Log\Log::debug('inbox: received activity', [
            'type' => (string) $activity['type'],
            'id' => (string) ($activity['id'] ?? ''),
            'actor' => (string) ($activity['actor'] ?? ''),
            'target' => $targetUser['username'] ?? null,
        ]);

        $signatureHeader = (string) ($requestHeaders['signature'] ?? '');
        $digestHeader = (string) ($requestHeaders['digest'] ?? '');
        $dateHeader = (string) ($requestHeaders['date'] ?? '');
        if ($signatureHeader === '') {
            \Fedijet\Log\Log::warning('inbox: rejected - missing Signature header', ['activity' => (string) $activity['type']]);

            return 401;
        }
        if ($digestHeader !== Sign::digest($body)) {
            \Fedijet\Log\Log::warning('inbox: rejected - Digest mismatch', [
                'received' => $digestHeader,
                'computed' => Sign::digest($body),
            ]);

            return 400;
        }

        $keyId = '';
        if (preg_match('/keyId="([^"]*)"/', $signatureHeader, $m)) {
            $keyId = $m[1];
        }
        $keyId = preg_replace('/#.*$/', '', $keyId) ?? $keyId;
        $keyAccount = null;
        $keyFetchStatus = 0;
        $ok = Sign::verifyHeader(
            $signatureHeader,
            $method,
            $pathAndQuery,
            $requestHeaders + ['host' => $host],
            function (string $keyId) use ($c, $targetUser, &$keyAccount, &$keyFetchStatus): ?string {
                $status = 0;
                $actor = Remote::fetchActor($c, preg_replace('/#.*$/', '', $keyId) ?? $keyId, null, $targetUser, $status);
                $keyFetchStatus = $status;
                if ($actor === null) {
                    return null;
                }
                $keyAccount = $actor;

                return (string) $actor['public_key'];
            }
        );
        if (!$ok) {
            // A self-Delete for an account whose origin server answers 410
            // Gone cannot be signature-verified (the key no longer exists),
            // but the origin has confirmed the account is gone. Accept it.
            $objectUri = is_array($activity['object']) ? (string) ($activity['object']['id'] ?? '') : (string) $activity['object'];
            $objectUri = preg_replace('/#.*$/', '', $objectUri) ?? $objectUri;
            $actorUri = preg_replace('/#.*$/', '', (string) ($activity['actor'] ?? '')) ?? '';
            if ((string) $activity['type'] === 'Delete' && $objectUri === $actorUri && $keyFetchStatus === 410) {
                \Fedijet\Log\Log::info('inbox: accepting Delete for gone actor (origin 410)', ['actor' => $actorUri]);
                $local = $c->db()->queryOne(
                    'SELECT a.*, a.username, a.host AS domain_host FROM accounts a WHERE a.uri = :u',
                    ['u' => $actorUri]
                );
                if ($local !== null) {
                    self::handleDelete($c, $activity, $local);
                    \Fedijet\Log\Log::info('inbox: Delete processed', ['actor' => $actorUri, 'result' => 202]);
                }

                return 202;
            }
            \Fedijet\Log\Log::warning('inbox: rejected - HTTP signature verification failed', [
                'keyId' => $keyId,
                'activity' => (string) $activity['type'],
                'actor' => (string) ($activity['actor'] ?? ''),
            ]);

            return 401;
        }
        \Fedijet\Log\Log::debug('inbox: signature verified', ['keyId' => $keyId, 'actor' => (string) ($keyAccount['uri'] ?? '')]);

        // Deduplicate by activity id.
        $activityId = (string) ($activity['id'] ?? '');
        if ($activityId !== '') {
            $c->db()->execute(
                'INSERT INTO ap_activities (uri, type, actor_uri) VALUES (:u, :t, :a) ON CONFLICT (uri) DO NOTHING',
                ['u' => $activityId, 't' => (string) $activity['type'], 'a' => $keyAccount['uri'] ?? null]
            );
            $existing = $c->db()->queryOne('SELECT 1 FROM ap_activities WHERE uri = :u', ['u' => $activityId]);
            if ($existing === null) {
                \Fedijet\Log\Log::debug('inbox: duplicate activity skipped', ['id' => $activityId]);

                return 202; // race: another request processed it first
            }
        }

        $actorRow = $keyAccount ?? null;
        if ($actorRow === null) {
            return 401;
        }

        $type = (string) $activity['type'];
        $result = match ($type) {
            'Follow' => self::handleFollow($c, $activity, $actorRow, $targetUser),
            'Accept' => self::handleAccept($c, $activity),
            'Reject' => self::handleReject($c, $activity),
            'Create' => self::handleCreate($c, $activity, $actorRow),
            'Update' => self::handleUpdate($c, $activity, $actorRow),
            'Delete' => self::handleDelete($c, $activity, $actorRow),
            'Like' => self::handleLike($c, $activity, $actorRow, false),
            'Announce' => self::handleAnnounce($c, $activity, $actorRow, false),
            'Undo' => self::handleUndo($c, $activity, $actorRow),
            default => 202, // ignored but acknowledged
        };
        \Fedijet\Log\Log::info("inbox: {$type} processed", [
            'actor' => (string) ($actorRow['uri'] ?? ''),
            'result' => $result,
        ]);

        return $result;
    }

    /** @param array<string, mixed> $activity @param array<string, mixed> $actorRow @param array<string, mixed>|null $targetUser */
    private static function handleFollow(Container $c, array $activity, array $actorRow, ?array $targetUser): int
    {
        $objectUri = is_array($activity['object']) ? (string) ($activity['object']['id'] ?? '') : (string) $activity['object'];
        $local = self::localAccountByActorUri($c, $objectUri);
        if ($local === null || $targetUser !== null && (int) $local['user_id'] !== (int) $targetUser['id']) {
            \Fedijet\Log\Log::warning('inbox: Follow for unknown/mismatched target', ['object' => $objectUri, 'target' => $targetUser['username'] ?? null]);

            return 404;
        }

        // Auto-accept: remote follows local.
        $c->accounts()->follow((int) $actorRow['id'], (int) $local['id']);
        $c->notifications()->create(
            (int) $local['id'],
            'follow',
            (int) $actorRow['id'],
            null,
            'follow:' . (int) $actorRow['id']
        );
        $c->db()->execute(
            'UPDATE follows SET ap_id = :a WHERE account_id = :f AND target_account_id = :t',
            ['a' => (string) ($activity['id'] ?? ''), 'f' => (int) $actorRow['id'], 't' => (int) $local['id']]
        );

        // Send Accept back to the follower's inbox.
        $localUser = $c->users()->findById((int) $local['user_id']);
        if ($localUser !== null) {
            Deliver::toActorInbox($c, Activity::acceptActivity(self::actorUriFor($c, $local), $activity), $localUser, (int) $actorRow['id']);
        }

        return 202;
    }

    /** @param array<string, mixed> $activity */
    private static function handleAccept(Container $c, array $activity): int
    {
        $object = $activity['object'];
        $followId = is_array($object) ? (string) ($object['id'] ?? '') : (string) $object;
        if ($followId === '') {
            return 400;
        }
        $c->db()->execute(
            'UPDATE follows SET pending = false WHERE ap_id = :a',
            ['a' => $followId]
        );

        return 202;
    }

    /** @param array<string, mixed> $activity */
    private static function handleReject(Container $c, array $activity): int
    {
        $object = $activity['object'];
        $followId = is_array($object) ? (string) ($object['id'] ?? '') : (string) $object;
        if ($followId !== '') {
            $c->db()->execute('DELETE FROM follows WHERE ap_id = :a', ['a' => $followId]);
        }

        return 202;
    }

    /**
     * @param array<string, mixed> $activity @param array<string, mixed> $actorRow
     */
    /** Actor comparison tolerant to keyId fragments and trailing slashes. */
    private static function actorMatches(array $activity, array $actorRow): bool
    {
        $a = (string) ($activity['actor'] ?? '');
        $b = (string) ($actorRow['uri'] ?? '');
        $norm = static function (string $uri): string {
            $uri = preg_replace('/#.*$/', '', $uri) ?? $uri;

            return rtrim(trim($uri), '/');
        };

        return $norm($a) === $norm($b) && $a !== '' && $b !== '';
    }

    private static function actorMismatchWarning(string $type, array $activity, array $actorRow): void
    {
        \Fedijet\Log\Log::warning('inbox: actor does not match the signing account', [
            'type' => $type,
            'activity_actor' => (string) ($activity['actor'] ?? ''),
            'signing_account_uri' => (string) ($actorRow['uri'] ?? ''),
            'actor_type' => gettype($activity['actor'] ?? null),
        ]);
    }

    private static function handleCreate(Container $c, array $activity, array $actorRow): int
    {
        $note = $activity['object'] ?? null;
        if (!is_array($note) || ($note['type'] ?? '') !== 'Note') {
            return 202;
        }
        if (!self::actorMatches($activity, $actorRow)) {
            self::actorMismatchWarning('Create', $activity, $actorRow);

            return 401;
        }
        $uri = (string) ($note['id'] ?? '');
        if ($uri === '') {
            \Fedijet\Log\Log::warning('inbox: Create without note id', ['actor' => (string) $actorRow['uri']]);

            return 400;
        }
        if ($c->db()->queryOne('SELECT 1 FROM statuses WHERE uri = :u', ['u' => $uri]) !== null) {
            \Fedijet\Log\Log::debug('inbox: Create already ingested', ['uri' => $uri]);

            return 202;
        }

        $content = (string) ($note['content'] ?? '');
        $inReplyTo = null;
        if (!empty($note['inReplyTo'])) {
            $parentUri = is_array($note['inReplyTo']) ? (string) ($note['inReplyTo']['id'] ?? '') : (string) $note['inReplyTo'];
            $parent = $c->db()->queryOne('SELECT id FROM statuses WHERE uri = :u', ['u' => $parentUri]);
            if ($parent !== null) {
                $inReplyTo = (int) $parent['id'];
            }
        }
        $to = $note['to'] ?? [];
        $cc = $note['cc'] ?? [];
        $toRecipients = is_array($to) ? $to : [$to];
        $ccRecipients = is_array($cc) ? $cc : [$cc];
        $public = 'https://www.w3.org/ns/activitystreams#Public';
        // Mastodon: to=Public is public, cc=Public is unlisted, neither is a DM.
        $visibility = in_array($public, $toRecipients, true)
            ? 'public'
            : (in_array($public, $ccRecipients, true) ? 'unlisted' : 'direct');

        \Fedijet\Log\Log::info('inbox: ingesting federated status', [
            'uri' => $uri,
            'actor' => (string) $actorRow['uri'],
            'visibility' => $visibility,
            'in_reply_to' => $inReplyTo,
        ]);
        $statusId = $c->statuses()->create(
            null,
            (int) $actorRow['id'],
            $content,
            $visibility,
            $inReplyTo,
            null,
            (string) ($note['summary'] ?? ''),
            (bool) ($note['sensitive'] ?? false),
            null,
            [],
        );
        $c->db()->execute(
            "UPDATE statuses SET uri = :u, content_is_html = true,
                created_at = COALESCE(:p::timestamptz, created_at)
             WHERE id = :i",
            ['u' => $uri, 'p' => isset($note['published']) ? (string) $note['published'] : null, 'i' => $statusId]
        );
        $c->statuses()->setTags($statusId, \Fedijet\Repo\StatusRepo::extractTags($content, true));

        // Attachments: proxy remote media through this instance.
        $attachments = is_array($note['attachment'] ?? null) ? $note['attachment'] : [];
        $ingested = 0;
        foreach ($attachments as $attachment) {
            if (!is_array($attachment) || $ingested >= 4) {
                continue;
            }
            $url = is_array($attachment['url'] ?? null) ? (string) ($attachment['url']['href'] ?? '') : (string) ($attachment['url'] ?? '');
            if (!preg_match('#^https?://#', $url)) {
                continue;
            }
            $localDomain = $c->domains()->findByHost(
                (string) ($c->domains()->getSetting(null, 'domain.default') ?? '')
            );
            $c->media()->ingestRemote(
                (int) ($localDomain['id'] ?? 0),
                (int) $actorRow['id'],
                $statusId,
                $url,
                (string) ($attachment['mediaType'] ?? ''),
                isset($attachment['name']) && is_string($attachment['name']) ? $attachment['name'] : null,
            );
            $ingested++;
        }
        if ($ingested > 0) {
            \Fedijet\Log\Log::info('inbox: ingested remote attachments', ['uri' => $uri, 'count' => $ingested]);
        }

        // Mentioned local accounts get the message in their DM timeline for direct notes.
        foreach ($note['tag'] ?? [] as $tag) {
            if (is_array($tag) && ($tag['type'] ?? '') === 'Mention' && isset($tag['href'])) {
                $mentioned = self::localAccountByActorUri($c, (string) $tag['href']);
                if ($mentioned !== null) {
                    $c->db()->execute(
                        'INSERT INTO mentions (status_id, account_id) VALUES (:s, :a) ON CONFLICT DO NOTHING',
                        ['s' => $statusId, 'a' => (int) $mentioned['id']]
                    );
                    $c->notifications()->create(
                        (int) $mentioned['id'],
                        'mention',
                        (int) $actorRow['id'],
                        $statusId,
                        'mention:' . $statusId . ':' . (int) $actorRow['id']
                    );
                }
            }
        }

        return 202;
    }

    /**
     * Update(Note): replace the content of an already ingested remote status.
     * @param array<string, mixed> $activity @param array<string, mixed> $actorRow
     */
    private static function handleUpdate(Container $c, array $activity, array $actorRow): int
    {
        $note = $activity['object'] ?? null;
        if (!is_array($note) || ($note['type'] ?? '') !== 'Note') {
            return 202;
        }
        if (!self::actorMatches($activity, $actorRow)) {
            self::actorMismatchWarning('Create', $activity, $actorRow);

            return 401;
        }
        $uri = (string) ($note['id'] ?? '');
        $status = $c->db()->queryOne('SELECT id, account_id FROM statuses WHERE uri = :u', ['u' => $uri]);
        if ($status === null || (int) $status['account_id'] !== (int) $actorRow['id']) {
            \Fedijet\Log\Log::debug('inbox: Update for unknown status', ['uri' => $uri]);

            return 202;
        }
        \Fedijet\Log\Log::info('inbox: updating federated status', ['uri' => $uri]);
        $c->statuses()->updateStatus(
            (int) $status['id'],
            (string) ($note['content'] ?? ''),
            (string) ($note['summary'] ?? ''),
            (bool) ($note['sensitive'] ?? false),
            \Fedijet\Repo\StatusRepo::extractTags((string) ($note['content'] ?? ''), true)
        );

        return 202;
    }

    /**
     * @param array<string, mixed> $activity @param array<string, mixed> $actorRow
     */
    private static function handleDelete(Container $c, array $activity, array $actorRow): int
    {
        $objectUri = is_array($activity['object']) ? (string) ($activity['object']['id'] ?? '') : (string) $activity['object'];
        $norm = static function (string $uri): string {
            $uri = preg_replace('/#.*$/', '', $uri) ?? $uri;

            return rtrim(trim($uri), '/');
        };
        if ($objectUri === '' || $norm($objectUri) !== $norm((string) $actorRow['uri'])) {
            $status = $c->db()->queryOne('SELECT id, account_id FROM statuses WHERE uri = :u', ['u' => $objectUri]);
            if ($status !== null && (int) $status['account_id'] === (int) $actorRow['id']) {
                $c->statuses()->softDelete((int) $status['id']);
                $c->statuses()->softDeleteWhere('reblog_of_id = :i', ['i' => (int) $status['id']]);
            }

            return 202;
        }

        // Actor deletion: remove their content and follows, hide the account.
        \Fedijet\Log\Log::info('inbox: account deleted remotely', ['actor' => (string) $actorRow['uri']]);
        $c->db()->execute(
            'UPDATE statuses SET deleted_at = now() WHERE account_id = :i AND deleted_at IS NULL',
            ['i' => (int) $actorRow['id']]
        );
        $c->db()->execute(
            'DELETE FROM follows WHERE account_id = :i OR target_account_id = :i',
            ['i' => (int) $actorRow['id']]
        );
        $c->db()->execute('UPDATE accounts SET disabled = true WHERE id = :i', ['i' => (int) $actorRow['id']]);

        return 202;
    }

    /**
     * @param array<string, mixed> $activity @param array<string, mixed> $actorRow
     */
    private static function handleLike(Container $c, array $activity, array $actorRow, bool $undo): int
    {
        $objectUri = is_array($activity['object']) ? (string) ($activity['object']['id'] ?? '') : (string) $activity['object'];
        $status = $c->db()->queryOne('SELECT id FROM statuses WHERE uri = :u', ['u' => $objectUri]);
        if ($status === null) {
            return 202;
        }
        $undo
            ? $c->statuses()->unfavourite((int) $actorRow['id'], (int) $status['id'])
            : $c->statuses()->favourite((int) $actorRow['id'], (int) $status['id']);
        if (!$undo) {
            $owner = $c->accounts()->find((int) $status['account_id']);
            if ($owner !== null && !(bool) $owner['is_remote'] && (int) $owner['id'] !== (int) $actorRow['id']) {
                $c->notifications()->create(
                    (int) $owner['id'],
                    'favourite',
                    (int) $actorRow['id'],
                    (int) $status['id'],
                    'favourite:' . (int) $status['id'] . ':' . (int) $actorRow['id']
                );
            }
        }

        return 202;
    }

    /**
     * @param array<string, mixed> $activity @param array<string, mixed> $actorRow
     */
    private static function handleAnnounce(Container $c, array $activity, array $actorRow, bool $undo): int
    {
        $objectUri = is_array($activity['object']) ? (string) ($activity['object']['id'] ?? '') : (string) $activity['object'];
        $status = $c->db()->queryOne('SELECT id FROM statuses WHERE uri = :u', ['u' => $objectUri]);
        if ($status === null) {
            return 202;
        }
        $apId = (string) ($activity['id'] ?? '');
        if ($undo) {
            $c->db()->execute('UPDATE statuses SET deleted_at = now() WHERE uri = :u AND deleted_at IS NULL', ['u' => $apId]);
        } else {
            if ($apId === '' || $c->db()->queryOne('SELECT 1 FROM statuses WHERE uri = :u', ['u' => $apId]) !== null) {
                return 202;
            }
            $wrapperId = $c->statuses()->create(
                null,
                (int) $actorRow['id'],
                '',
                'public',
                null,
                null,
                reblogOf: (int) $status['id'],
            );
            $c->db()->execute('UPDATE statuses SET uri = :u WHERE id = :i', ['u' => $apId, 'i' => $wrapperId]);
            $owner = $c->accounts()->find((int) $status['account_id']);
            if ($owner !== null && !(bool) $owner['is_remote'] && (int) $owner['id'] !== (int) $actorRow['id']) {
                $c->notifications()->create(
                    (int) $owner['id'],
                    'reblog',
                    (int) $actorRow['id'],
                    (int) $status['id'],
                    'reblog:' . (int) $status['id'] . ':' . (int) $actorRow['id']
                );
            }
        }

        return 202;
    }

    /**
     * @param array<string, mixed> $activity @param array<string, mixed> $actorRow
     */
    private static function handleUndo(Container $c, array $activity, array $actorRow): int
    {
        $object = $activity['object'] ?? null;
        if (!is_array($object)) {
            return 400;
        }
        $objectUri = is_array($object['object'] ?? null)
            ? (string) (($object['object']['id'] ?? '') ?: ($object['object'] ?? ''))
            : (string) ($object['object'] ?? '');
        switch ((string) ($object['type'] ?? '')) {
            case 'Follow':
                $target = self::localAccountByActorUri($c, $objectUri);
                if ($target !== null) {
                    $c->accounts()->unfollow((int) $actorRow['id'], (int) $target['id']);
                }

                return 202;
            case 'Like':
                return self::handleLike($c, ['object' => $objectUri], $actorRow, true);
            case 'Announce':
                return self::handleAnnounce($c, ['id' => (string) ($object['id'] ?? ''), 'object' => $objectUri], $actorRow, true);
            default:
                return 202;
        }
    }

    /** Local accounts do not store a URI; match by the username in the href. @return array<string, mixed>|null */
    private static function localAccountByActorUri(Container $c, string $actorUri): ?array
    {
        if (preg_match('#/users/([A-Za-z0-9_]+)$#D', rtrim($actorUri, '/'), $m)) {
            $row = $c->db()->queryOne(
                'SELECT a.*, a.host AS domain_host FROM accounts a
                 JOIN users u ON u.id = a.user_id
                 WHERE a.is_remote = false AND lower(u.username) = lower(:n) LIMIT 1',
                ['n' => $m[1]]
            );
            if ($row !== null) {
                $uri = Actor::baseUrl($c, (int) $row['domain_id']) . '/users/' . $row['username'];
                $c->db()->execute('UPDATE accounts SET uri = :u WHERE id = :i', ['u' => $uri, 'i' => (int) $row['id']]);
                $row['uri'] = $uri;
            }

            return $row;
        }

        return null;
    }

    /** @param array<string, mixed> $localAccountRow */
    private static function actorUriFor(Container $c, array $localAccountRow): string
    {
        return Actor::baseUrl($c, (int) $localAccountRow['domain_id']) . '/users/' . $localAccountRow['username'];
    }
}
