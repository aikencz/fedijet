<?php

declare(strict_types=1);

namespace Fedijet\Fed;

use Fedijet\Container;

/**
 * Local ActivityPub actor documents, webfinger JRD and collections.
 */
final class Actor
{
    /**
     * Base URL resolved from a DomainRepo (for code paths that only hold the
     * repo, not the full container). Prefers a domain id when given.
     */
    public static function staticBaseUrl(\Fedijet\Repo\DomainRepo $domains, ?int $domainId, ?string $host = null): string
    {
        $domain = $domainId !== null ? $domains->find($domainId) : null;
        if ($domain === null && $host !== null) {
            $domain = $domains->findByHost($host);
        }
        if ($domain !== null) {
            $base = $domains->getSetting($domain['id'], 'http.base_url');
            if (is_string($base) && $base !== '') {
                return rtrim($base, '/');
            }
            $host = (string) $domain['host'];
        }

        return 'https://' . (string) ($host ?? '');
    }

    /** Base URL for a local domain: per-domain "http.base_url" setting or https://host. */
    public static function baseUrl(Container $c, int $domainId): string
    {
        $base = $c->domains()->getSetting($domainId, 'http.base_url');
        if (is_string($base) && $base !== '') {
            return rtrim($base, '/');
        }
        $domain = $c->domains()->find($domainId);

        return 'https://' . ($domain['host'] ?? '');
    }

    /** @return array<string, mixed> the Person actor document */
    public static function document(Container $c, array $user, array $account): array
    {
        $base = self::baseUrl($c, (int) $user['domain_id']);
        $uri = $base . '/users/' . $user['username'];

        return [
            '@context' => ['https://www.w3.org/ns/activitystreams', 'https://w3id.org/security/v1'],
            'id' => $uri,
            'type' => 'Person',
            'preferredUsername' => $user['username'],
            'name' => (string) $account['display_name'],
            'summary' => (string) $account['note'],
            'url' => $base . '/@' . $user['username'],
            'inbox' => $uri . '/inbox',
            'outbox' => $uri . '/outbox',
            'followers' => $uri . '/followers',
            'following' => $uri . '/following',
            'published' => (new \DateTimeImmutable((string) $user['created_at']))->format('Y-m-d\TH:i:s\Z'),
            'manuallyApprovesFollowers' => (bool) $account['locked'],
            'publicKey' => [
                'id' => $uri . '#main-key',
                'owner' => $uri,
                'publicKeyPem' => (string) $user['public_key'],
            ],
            'endpoints' => ['sharedInbox' => $base . '/inbox'],
        ] + (
            ($account['avatar_url'] ?? '') !== '' ? ['icon' => [
                'type' => 'Image', 'mediaType' => 'image/png', 'url' => (string) $account['avatar_url'],
            ]] : []
        ) + (
            ($account['header_url'] ?? '') !== '' ? ['image' => [
                'type' => 'Image', 'mediaType' => 'image/png', 'url' => (string) $account['header_url'],
            ]] : []
        );
    }

    /** @return array<string, mixed> */
    public static function webfinger(Container $c, array $user): array
    {
        $base = self::baseUrl($c, (int) $user['domain_id']);
        $uri = $base . '/users/' . $user['username'];
        $domain = $c->domains()->find((int) $user['domain_id']);

        return [
            'subject' => 'acct:' . $user['username'] . '@' . ($domain['host'] ?? ''),
            'aliases' => [$uri],
            'links' => [
                ['rel' => 'http://webfinger.net/rel/profile-page', 'type' => 'text/html', 'href' => $base . '/@' . $user['username']],
                ['rel' => 'self', 'type' => 'application/activity+json', 'href' => $uri],
            ],
        ];
    }

    /** @return array<int, array<string, mixed>> Create activities for the user's public statuses */
    public static function outboxItems(Container $c, array $account, int $limit = 20): array
    {
        $rows = $c->statuses()->byAccount((int) $account['id'], null, null, $limit);
        $items = [];
        foreach ($rows as $row) {
            if (!in_array($row['visibility'], ['public', 'unlisted'], true) || $row['reblog_of_id'] !== null) {
                continue;
            }
            $items[] = Activity::createActivity($c, $row);
        }

        return $items;
    }
}
