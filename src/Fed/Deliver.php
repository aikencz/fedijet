<?php

declare(strict_types=1);

namespace Fedijet\Fed;

use Fedijet\Container;

/**
 * Signed delivery of activities to remote inboxes.
 */
final class Deliver
{
    /**
     * Sends a signed activity. Failures are swallowed (logged to stderr in dev)
     * so a slow/unreachable peer never breaks the local request.
     *
     * @param array<string, mixed> $activity
     */
    public static function toInbox(Container $c, array $activity, array $senderUser, string $inboxUrl, bool $requeue = true): bool
    {
        $privateKey = (string) ($senderUser['private_key'] ?? '');
        if ($privateKey === '') {
            \Fedijet\Log\Log::error('delivery: sender has no private key', ['sender' => $senderUser['username'] ?? null]);

            return false;
        }
        $base = Actor::baseUrl($c, (int) $senderUser['domain_id']);
        $keyId = $base . '/users/' . $senderUser['username'] . '#main-key';
        $actorUri = $base . '/users/' . $senderUser['username'];

        $body = (string) json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $digest = Sign::digest($body);
        $date = Sign::date();
        $urlParts = parse_url($inboxUrl);
        $host = (string) ($urlParts['host'] ?? '');
        $path = ($urlParts['path'] ?? '/') . (isset($urlParts['query']) ? '?' . $urlParts['query'] : '');

        $headers = [
            'Host' => $host,
            'Date' => $date,
            'Digest' => $digest,
            'Content-Type' => 'application/activity+json',
            'Accept' => 'application/activity+json',
            'User-Agent' => 'Fedijet/0.1 (+https://github.com/aikencz/fedijet)',
            'Signature' => Sign::signatureHeader($privateKey, $keyId, 'POST', $path, $host, $digest, $date),
        ];
        \Fedijet\Log\Log::debug('delivery: POST activity', [
            'inbox' => $inboxUrl,
            'type' => (string) ($activity['type'] ?? ''),
            'id' => (string) ($activity['id'] ?? ''),
            'sender' => $senderUser['username'] ?? null,
        ]);
        $res = Http::send('POST', $inboxUrl, $headers, $body);
        if ($res['status'] === 0 || $res['status'] >= 300) {
            \Fedijet\Log\Log::warning('delivery: remote inbox rejected activity', [
                'inbox' => $inboxUrl,
                'http' => $res['status'],
                'type' => (string) ($activity['type'] ?? ''),
                'id' => (string) ($activity['id'] ?? ''),
                'response' => mb_substr($res['body'], 0, 300),
            ]);
            if ($requeue) {
                self::enqueue($c, $inboxUrl, $activity, (int) $senderUser['id'],
                    $res['status'] === 0 ? 'network failure' : 'http ' . $res['status']);
            }

            return false;
        }
        \Fedijet\Log\Log::info('delivery: activity accepted', [
            'inbox' => $inboxUrl,
            'type' => (string) ($activity['type'] ?? ''),
            'http' => $res['status'],
        ]);

        return true;
    }

    /** @param array<string, mixed> $activity */
    private static function enqueue(Container $c, string $inboxUrl, array $activity, int $senderUserId, string $error): void
    {
        $c->db()->execute(
            'INSERT INTO delivery_queue (inbox, activity, sender_user_id, last_error)
             VALUES (:i, :a, :u, :e)',
            [
                'i' => $inboxUrl,
                'a' => json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'u' => $senderUserId,
                'e' => $error,
            ]
        );
        \Fedijet\Log\Log::info('delivery: queued for retry', ['inbox' => $inboxUrl, 'error' => $error]);
    }

    /**
     * Delivers an activity to every remote follower of a local account
     * (shared inbox when available).
     *
     * @param array<string, mixed> $activity
     */
    public static function toFollowers(Container $c, array $activity, array $senderUser, int $senderAccountId): void
    {
        $followers = $c->db()->query(
            'SELECT DISTINCT a.id, a.shared_inbox_url, a.inbox_url
             FROM follows f
             JOIN accounts a ON a.id = f.account_id
             WHERE f.target_account_id = :t AND a.is_remote = true AND a.disabled = false
               AND COALESCE(a.shared_inbox_url, a.inbox_url) <> \'\'',
            ['t' => $senderAccountId]
        );
        foreach ($followers as $follower) {
            $inbox = (string) ($follower['shared_inbox_url'] !== null && $follower['shared_inbox_url'] !== ''
                ? $follower['shared_inbox_url']
                : $follower['inbox_url']);
            if ($inbox !== '') {
                self::toInbox($c, $activity, $senderUser, $inbox);
            }
        }
    }

    /**
     * Delivers to the shared inboxes of local followers (used for remote-owned
     * objects we interact with, so our users see consistent state).
     *
     * @param array<string, mixed> $activity
     */
    public static function toActorInbox(Container $c, array $activity, array $senderUser, int $targetAccountId): bool
    {
        $target = $c->accounts()->find($targetAccountId);
        if ($target === null || !(bool) $target['is_remote']) {
            return true;
        }
        $inbox = (string) ($target['shared_inbox_url'] ?: $target['inbox_url']);

        return $inbox === '' ? false : self::toInbox($c, $activity, $senderUser, $inbox);
    }
}
