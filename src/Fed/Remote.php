<?php

declare(strict_types=1);

namespace Fedijet\Fed;

use Fedijet\Container;

/**
 * Remote actor resolution: webfinger + actor fetch + upsert into accounts.
 */
final class Remote
{
    /**
     * Resolves "user@host" (or an actor URI) to a remote account row.
     * @return array<string, mixed>|null
     */
    public static function resolveAccount(Container $c, string $handle, ?array $asUser = null): ?array
    {
        $handle = ltrim(trim($handle), '@');
        $uri = null;
        if (str_starts_with($handle, 'http://') || str_starts_with($handle, 'https://')) {
            $uri = $handle;
        } else {
            $parts = explode('@', $handle);
            if (count($parts) !== 2) {
                return null;
            }
            [$username, $host] = $parts;
            $existing = $c->db()->queryOne(
                'SELECT a.*, a.host AS domain_host FROM accounts a WHERE a.is_remote = true AND lower(a.username) = lower(:n) AND a.host = :h',
                ['n' => $username, 'h' => strtolower($host)]
            );
            if ($existing !== null && $existing['actor_fetched_at'] !== null) {
                return $existing;
            }
            $uri = self::webfinger($c, $username, strtolower($host));
            if ($uri === null) {
                return $existing;
            }
        }

        return self::fetchActor($c, $uri, $host, $asUser) ?? $c->db()->queryOne('SELECT a.*, a.host AS domain_host FROM accounts a WHERE a.uri = :u', ['u' => $uri]);
    }

    /** Resolves a handle to the actor URI via /.well-known/webfinger. */
    public static function webfinger(Container $c, string $username, string $host): ?string
    {
        $base = Http::baseUrlForHost($c, $host);
        $url = $base . '/.well-known/webfinger?resource=' . rawurlencode('acct:' . $username . '@' . $host);
        \Fedijet\Log\Log::debug('webfinger: fetching', ['url' => $url]);
        $res = self::getWithSignedRetry($c, $url, [
            'Accept' => 'application/jrd+json, application/json',
        ], null);
        if ($res['status'] !== 200) {
            \Fedijet\Log\Log::warning('webfinger: failed', ['url' => $url, 'status' => $res['status']]);

            return null;
        }
        $jrd = json_decode($res['body'], true);
        if (!is_array($jrd)) {
            return null;
        }
        foreach ($jrd['links'] ?? [] as $link) {
            if (is_array($link)
                && ($link['rel'] ?? '') === 'self'
                && str_contains((string) ($link['type'] ?? ''), 'activity+json')
                && isset($link['href'])) {
                return (string) $link['href'];
            }
        }

        return null;
    }

    /**
     * A local user identity used to sign fetches (the acting user when known,
     * otherwise the first local user with a keypair - the instance actor).
     * @return array<string, mixed>|null
     */
    public static function fetchIdentity(Container $c, ?array $asUser = null): ?array
    {
        if ($asUser !== null && ($asUser['private_key'] ?? null) !== null) {
            return $asUser;
        }

        return $c->db()->queryOne(
            "SELECT u.*, d.host AS domain_host FROM users u
             JOIN domains d ON d.id = u.domain_id
             WHERE u.disabled = false AND u.private_key IS NOT NULL
             ORDER BY u.id LIMIT 1"
        );
    }

    /**
     * GET with an HTTP-signed retry for authorized-fetch instances.
     * @param array<string, string> $headers
     * @return array{status: int, body: string, contentType: string}
     */
    private static function getWithSignedRetry(Container $c, string $url, array $headers, ?array $asUser): array
    {
        $res = Http::send('GET', $url, $headers);
        if (in_array($res['status'], [401, 403], true)) {
            $identity = self::fetchIdentity($c, $asUser);
            if ($identity !== null) {
                \Fedijet\Log\Log::debug('http: plain fetch refused, retrying signed', [
                    'url' => $url,
                    'status' => $res['status'],
                    'as' => $identity['username'],
                ]);
                $keyId = Actor::baseUrl($c, (int) $identity['domain_id']) . '/users/' . $identity['username'] . '#main-key';
                $res = Http::send('GET', $url, $headers + Sign::signedGetHeaders((string) $identity['private_key'], $keyId, $url));
            }
        }

        return $res;
    }

    /**
     * Fetches an actor document and upserts the remote account row.
     * @return array<string, mixed>|null the account row
     */
    public static function fetchActor(Container $c, string $uri, ?string $host = null, ?array $asUser = null, ?int &$status = null): ?array
    {
        \Fedijet\Log\Log::debug('actor: fetching', ['uri' => $uri]);
        $res = self::getWithSignedRetry($c, $uri, ['Accept' => 'application/activity+json, application/ld+json'], $asUser);
        $status = (int) $res['status'];
        if ($res['status'] !== 200) {
            \Fedijet\Log\Log::warning('actor: fetch failed', ['uri' => $uri, 'status' => $res['status']]);

            return null;
        }
        $actor = json_decode($res['body'], true);
        if (!is_array($actor) || ($actor['type'] ?? '') === '') {
            return null;
        }

        $username = (string) ($actor['preferredUsername'] ?? '');
        $host = $host ?? (string) (parse_url($uri, PHP_URL_HOST) ?? '');
        if ($username === '' || $host === '') {
            \Fedijet\Log\Log::warning('actor: missing username/host in actor document', ['uri' => $uri]);

            return null;
        }
        $host = strtolower($host);

        $icon = $actor['icon'] ?? null;
        $iconUrl = is_array($icon) ? (string) ($icon['url'] ?? '') : '';
        $image = $actor['image'] ?? null;
        $imageUrl = is_array($image) ? (string) ($image['url'] ?? '') : '';
        $values = [
            'username' => $username,
            'host' => $host,
            'display_name' => (string) ($actor['name'] ?? $username),
            'note' => (string) ($actor['summary'] ?? ''),
            'uri' => (string) ($actor['id'] ?? $uri),
            'url' => (string) ($actor['url'] ?? $uri),
            'inbox_url' => (string) ($actor['inbox'] ?? ''),
            'shared_inbox_url' => (string) ($actor['endpoints']['sharedInbox'] ?? ''),
            'public_key' => (string) ($actor['publicKey']['publicKeyPem'] ?? ''),
            'avatar_url' => $iconUrl,
            'header_url' => $imageUrl,
        ];

        $c->db()->execute(
            'INSERT INTO accounts (username, host, display_name, note, is_remote, uri, url,
                                   inbox_url, shared_inbox_url, public_key, avatar_url, header_url, actor_fetched_at)
             VALUES (:username, :host, :display_name, :note, true, :uri, :url, :inbox, :shared, :pk, :avatar, :header, now())
             ON CONFLICT (uri) DO UPDATE SET
                display_name = excluded.display_name, note = excluded.note,
                url = excluded.url, inbox_url = excluded.inbox_url,
                shared_inbox_url = excluded.shared_inbox_url, public_key = excluded.public_key,
                avatar_url = COALESCE(NULLIF(excluded.avatar_url, \'\'), accounts.avatar_url),
                header_url = COALESCE(NULLIF(excluded.header_url, \'\'), accounts.header_url),
                actor_fetched_at = now()',
            [
                'username' => $values['username'],
                'host' => $values['host'],
                'display_name' => mb_substr($values['display_name'], 0, 200),
                'note' => mb_substr($values['note'], 0, 2000),
                'uri' => $values['uri'],
                'url' => $values['url'],
                'inbox' => $values['inbox_url'],
                'shared' => $values['shared_inbox_url'],
                'pk' => $values['public_key'],
                'avatar' => $values['avatar_url'],
                'header' => $values['header_url'],
            ]
        );

        $row = $c->db()->queryOne('SELECT a.*, a.host AS domain_host FROM accounts a WHERE a.uri = :u', ['u' => $values['uri']]);
        \Fedijet\Log\Log::info('actor: upserted remote account', [
            'uri' => $values['uri'],
            'username' => $values['username'],
            'host' => $values['host'],
            'account_id' => $row === null ? null : (int) $row['id'],
        ]);

        return $row;
    }
}
