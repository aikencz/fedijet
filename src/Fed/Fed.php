<?php

declare(strict_types=1);

namespace Fedijet\Fed;

use Fedijet\Ctx;
use Fedijet\Http\Request;
use Fedijet\Http\Response;
use Fedijet\Http\Router;

/**
 * Federation routes: webfinger, actors, inboxes, nodeinfo.
 */
final class Fed
{
    public static function routes(Router $r): void
    {
        $r->get('/.well-known/webfinger', fn (Ctx $x, Request $q): Response => self::webfinger($x, $q), auth: false);
        $r->get('/.well-known/nodeinfo', fn (Ctx $x): Response => Response::json([
            'links' => [[
                'rel' => 'http://nodeinfo.diaspora.software/ns/schema/2.0',
                'href' => Actor::baseUrl($x->c, $x->domain['id']) . '/nodeinfo/2.0',
            ]],
        ]), auth: false);
        $r->get('/nodeinfo/2.0', fn (Ctx $x): Response => self::nodeinfo($x), auth: false);
        $r->get('/users/{username}', fn (Ctx $x, Request $q, array $p): Response => self::actor($x, $p), auth: false);
        $r->get('/users/{username}/outbox', fn (Ctx $x, Request $q, array $p): Response => self::outbox($x, $p), auth: false);
        $r->get('/users/{username}/followers', fn (Ctx $x, Request $q, array $p): Response => self::collection($x, $p, 'followers'), auth: false);
        $r->get('/users/{username}/following', fn (Ctx $x, Request $q, array $p): Response => self::collection($x, $p, 'following'), auth: false);
        $r->get('/users/{username}/inbox', fn (Ctx $x): Response => self::emptyCollection(), auth: false);
        $r->post('/users/{username}/inbox', fn (Ctx $x, Request $q, array $p): Response => self::inbox($x, $q, (string) $p['username']), auth: false);
        $r->post('/inbox', fn (Ctx $x, Request $q): Response => self::inbox($x, $q, null), auth: false);
    }

    private static function webfinger(Ctx $x, Request $q): Response
    {
        $resource = $q->str('resource');
        if (!preg_match('/^acct:([A-Za-z0-9_]+)@(.+)$/D', $resource, $m)) {
            return Response::json(['error' => 'Invalid resource.'], 400);
        }
        [, $username, $host] = $m;
        $user = $x->c->users()->findByUsername($x->domain['id'], $username);
        if ($user === null || strtolower($host) !== strtolower($x->domain['host'])) {
            return Response::json(['error' => 'Record not found.'], 404);
        }

        return new Response(200, (string) json_encode(Actor::webfinger($x->c, $user), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), [
            'Content-Type' => 'application/jrd+json; charset=utf-8',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }

    /** @param array<string, string> $p */
    private static function actor(Ctx $x, array $p): Response
    {
        $user = $x->c->users()->findByUsername($x->domain['id'], $p['username']);
        if ($user === null) {
            return Response::json(['error' => 'Record not found.'], 404);
        }
        $account = $x->c->accounts()->findByUserId($user['id']);

        return new Response(200, (string) json_encode(Actor::document($x->c, $user, $account), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), [
            'Content-Type' => 'application/activity+json; charset=utf-8',
        ]);
    }

    /** @param array<string, string> $p */
    private static function outbox(Ctx $x, array $p): Response
    {
        $user = $x->c->users()->findByUsername($x->domain['id'], $p['username']);
        if ($user === null) {
            return Response::json(['error' => 'Record not found.'], 404);
        }
        $account = $x->c->accounts()->findByUserId($user['id']);
        $items = Actor::outboxItems($x->c, $account);
        $base = Actor::baseUrl($x->c, $x->domain['id']);

        return new Response(200, (string) json_encode([
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $base . '/users/' . $user['username'] . '/outbox',
            'type' => 'OrderedCollection',
            'totalItems' => count($items),
            'orderedItems' => $items,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), [
            'Content-Type' => 'application/activity+json; charset=utf-8',
        ]);
    }

    /** @param array<string, string> $p */
    private static function collection(Ctx $x, array $p, string $kind): Response
    {
        $user = $x->c->users()->findByUsername($x->domain['id'], $p['username']);
        if ($user === null) {
            return Response::json(['error' => 'Record not found.'], 404);
        }
        $account = $x->c->accounts()->findByUserId($user['id']);
        $rows = $kind === 'followers' ? $x->c->accounts()->followersOf((int) $account['id']) : $x->c->accounts()->followingOf((int) $account['id']);
        $base = Actor::baseUrl($x->c, $x->domain['id']);

        return new Response(200, (string) json_encode([
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $base . '/users/' . $user['username'] . '/' . $kind,
            'type' => 'OrderedCollection',
            'totalItems' => count($rows),
            'orderedItems' => array_map(fn (array $r): string => Activity::actorUri($x->c, $r), $rows),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), [
            'Content-Type' => 'application/activity+json; charset=utf-8',
        ]);
    }

    private static function inbox(Ctx $x, Request $q, ?string $username): Response
    {
        $targetUser = null;
        if ($username !== null) {
            $targetUser = $x->c->users()->findByUsername($x->domain['id'], $username);
            if ($targetUser === null) {
                return Response::json(['error' => 'Record not found.'], 404);
            }
        }
        $raw = file_get_contents('php://input') ?: '';
        $target = $q->path . ($q->query !== [] ? '?' . http_build_query($q->query) : '');
        $hostHeader = (string) ($q->headers['host'] ?? $q->host());
        $status = Inbox::receive($x->c, $q->headers, $q->method, $target, $hostHeader, $raw, $targetUser);

        return Response::json([], $status);
    }

    private static function emptyCollection(): Response
    {
        return new Response(200, (string) json_encode([
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'type' => 'OrderedCollection',
            'totalItems' => 0,
            'orderedItems' => [],
        ]), ['Content-Type' => 'application/activity+json; charset=utf-8']);
    }

    private static function nodeinfo(Ctx $x): Response
    {
        return new Response(200, (string) json_encode([
            'version' => '2.0',
            'software' => ['name' => 'fedijet', 'version' => '0.1'],
            'protocols' => ['activitypub'],
            'services' => ['inbound' => [], 'outbound' => []],
            'openRegistrations' => false,
            'usage' => ['users' => ['total' => count($x->c->users()->all($x->domain['id']))]],
            'metadata' => ['nodeName' => $x->domain['host']],
        ]), ['Content-Type' => 'application/json; profile="http://nodeinfo.diaspora.software/ns/schema/2.0#"']);
    }
}
