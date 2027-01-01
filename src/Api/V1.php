<?php

declare(strict_types=1);

namespace Fedijet\Api;

use Fedijet\Container;
use Fedijet\Ctx;
use Fedijet\Http\Request;
use Fedijet\Http\Response;
use Fedijet\Http\Router;

/**
 * Mastodon-compatible REST API (v1) – phase 1, local only.
 */
final class V1
{
    public static function routes(Router $r, Container $c): void
    {
        // Unauthenticated
        $r->get('/api/v1/instance', fn (Ctx $x, Request $q): Response => self::instance($x), auth: false);
        $r->get('/api/v1/instance/extended_description', fn (Ctx $x): Response => self::extendedDescription($x), auth: false);
        $r->get('/api/v1/instance/domain_blocks', fn (): Response => Response::json([]), auth: false);
        $r->get('/api/v1/instance/privacy_policy', fn (Ctx $x): Response => self::instancePolicyPage($x, 'instance.privacy_policy'), auth: false);
        $r->get('/api/v1/instance/terms_of_service', fn (Ctx $x): Response => self::instancePolicyPage($x, 'instance.terms'), auth: false);
        $r->get('/api/v2/instance', fn (Ctx $x, Request $q): Response => self::instanceV2($x), auth: false);
        $r->get('/api/v2/filters', fn (Ctx $x): Response => Response::json([]));
        $r->get('/api/v1/push/subscription', fn (Ctx $x): Response => self::pushSubscriptionStub());
        $r->post('/api/v1/push/subscription', fn (Ctx $x): Response => self::pushSubscriptionStub());
        $r->delete('/api/v1/push/subscription', fn (Ctx $x): Response => Response::json([]));
        $r->get('/api/v1/instance/peers', fn (): Response => Response::json([]), auth: false);
        $r->get('/api/v1/custom_emojis', fn (Ctx $x): Response => self::customEmojis($x), auth: false);
        $r->get('/api/v1/filters', fn (Ctx $x): Response => Response::json([]), auth: false);
        $r->post('/api/v1/apps', fn (Ctx $x, Request $q): Response => self::registerApp($c, $q), auth: false);
        $r->post('/oauth/token', fn (Ctx $x, Request $q): Response => self::oauthToken($x, $q), auth: false);
        $r->post('/oauth/revoke', fn (Ctx $x, Request $q): Response => self::oauthRevoke($x, $q), auth: false);
        OAuthorize::routes($r);
        $r->get('/media/{id}', fn (Ctx $x, Request $q, array $p): Response => self::mediaBinary($x, $p), auth: false);
        $r->get('/@{username}/{id}', fn (Ctx $x, Request $q, array $p): Response => self::webStatus($x, $p), auth: false);

        // Accounts
        $r->get('/api/v1/accounts/verify_credentials', fn (Ctx $x): Response => self::verifyCredentials($x));
        $r->patch('/api/v1/accounts/update_credentials', fn (Ctx $x, Request $q): Response => self::updateCredentials($x, $q));
        $r->get('/api/v1/accounts/relationships', fn (Ctx $x, Request $q): Response => self::relationships($x, $q));
        $r->get('/api/v1/accounts/search', fn (Ctx $x, Request $q): Response => self::accountsSearch($x, $q));
        $r->get('/api/v1/accounts/familiar_followers', fn (Ctx $x, Request $q): Response => self::familiarFollowers($x, $q));
        $r->get('/api/v1/accounts/{id}', fn (Ctx $x, Request $q, array $p): Response => self::getAccount($x, (int) $p['id']));
        $r->get('/api/v1/accounts/{id}/identity_proofs', fn (Ctx $x, Request $q, array $p): Response => Response::json([]));
        $r->get('/api/v1/accounts/{id}/collections', fn (Ctx $x, Request $q, array $p): Response => Response::json([]));
        $r->get('/api/v1/accounts/{id}/endorsements', fn (Ctx $x, Request $q, array $p): Response => Response::json([]));
        $r->get('/api/v1/accounts/{id}/statuses', fn (Ctx $x, Request $q, array $p): Response => self::accountStatuses($x, $q, (int) $p['id']));
        $r->get('/api/v1/accounts/{id}/followers', fn (Ctx $x, Request $q, array $p): Response => self::accountList($x, 'followers', (int) $p['id']));
        $r->get('/api/v1/accounts/{id}/following', fn (Ctx $x, Request $q, array $p): Response => self::accountList($x, 'following', (int) $p['id']));
        $r->post('/api/v1/accounts/{id}/follow', fn (Ctx $x, Request $q, array $p): Response => self::follow($x, (int) $p['id']));
        $r->post('/api/v1/accounts/{id}/unfollow', fn (Ctx $x, Request $q, array $p): Response => self::follow($x, (int) $p['id'], follow: false));
        $r->post('/api/v1/accounts/{id}/block', fn (Ctx $x, Request $q, array $p): Response => self::block($x, (int) $p['id'], true));
        $r->post('/api/v1/accounts/{id}/unblock', fn (Ctx $x, Request $q, array $p): Response => self::block($x, (int) $p['id'], false));
        $r->post('/api/v1/accounts/{id}/mute', fn (Ctx $x, Request $q, array $p): Response => self::mute($x, (int) $p['id'], true));
        $r->post('/api/v1/accounts/{id}/unmute', fn (Ctx $x, Request $q, array $p): Response => self::mute($x, (int) $p['id'], false));
        $r->post('/api/v1/statuses/{id}/bookmark', fn (Ctx $x, Request $q, array $p): Response => self::bookmark($x, (int) $p['id'], true));
        $r->post('/api/v1/statuses/{id}/unbookmark', fn (Ctx $x, Request $q, array $p): Response => self::bookmark($x, (int) $p['id'], false));
        $r->post('/api/v1/statuses/{id}/pin', fn (Ctx $x, Request $q, array $p): Response => self::pin($x, (int) $p['id'], true));
        $r->post('/api/v1/statuses/{id}/unpin', fn (Ctx $x, Request $q, array $p): Response => self::pin($x, (int) $p['id'], false));
        $r->post('/api/v1/reports', fn (Ctx $x, Request $q): Response => self::report($x, $q));
        $r->get('/api/v1/follow_requests', fn (Ctx $x): Response => Response::json([]));
        $r->post('/api/v1/follow_requests/{id}/authorize', fn (Ctx $x): Response => Response::json([]));
        $r->post('/api/v1/follow_requests/{id}/reject', fn (Ctx $x): Response => Response::json([]));
        $r->get('/api/v1/timelines/tag/{tag}', fn (Ctx $x, Request $q, array $p): Response => self::timelineTag($x, $q, (string) $p['tag']));
        $r->put('/api/v1/statuses/{id}', fn (Ctx $x, Request $q, array $p): Response => self::editStatus($x, $q, (int) $p['id']));
        $r->get('/api/v1/domain_blocks', fn (Ctx $x): Response => self::domainBlocks($x));
        $r->post('/api/v1/domain_blocks', fn (Ctx $x, Request $q): Response => self::domainBlock($x, $q, true));
        $r->delete('/api/v1/domain_blocks', fn (Ctx $x, Request $q): Response => self::domainBlock($x, $q, false));
        $r->get('/api/v1/followed_tags', fn (Ctx $x): Response => self::followedTags($x));
        $r->post('/api/v1/tags/{name}/follow', fn (Ctx $x, Request $q, array $p): Response => self::tagFollow($x, (string) $p['name'], true));
        $r->post('/api/v1/tags/{name}/unfollow', fn (Ctx $x, Request $q, array $p): Response => self::tagFollow($x, (string) $p['name'], false));
        $r->get('/api/v1/accounts/{id}/featured_tags', fn (Ctx $x, Request $q, array $p): Response => self::featuredTags($x, (int) $p['id']));
        $r->get('/api/v1/featured_tags', fn (Ctx $x): Response => self::featuredTags($x, null));
        $r->post('/api/v1/featured_tags', fn (Ctx $x, Request $q): Response => self::addFeaturedTag($x, $q));
        $r->delete('/api/v1/featured_tags/{id}', fn (Ctx $x, Request $q, array $p): Response => self::removeFeaturedTag($x, (int) $p['id']));
        $r->get('/api/v1/directory', fn (Ctx $x, Request $q): Response => self::directory($x, $q));

        // Statuses
        $r->post('/api/v1/statuses', fn (Ctx $x, Request $q): Response => self::postStatus($x, $q));
        $r->get('/api/v1/scheduled_statuses', fn (Ctx $x, Request $q): Response => self::scheduledList($x, $q));
        $r->get('/api/v1/scheduled_statuses/{id}', fn (Ctx $x, Request $q, array $p): Response => self::scheduledShow($x, (int) $p['id']));
        $r->put('/api/v1/scheduled_statuses/{id}', fn (Ctx $x, Request $q, array $p): Response => self::scheduledReschedule($x, $q, (int) $p['id']));
        $r->delete('/api/v1/scheduled_statuses/{id}', fn (Ctx $x, Request $q, array $p): Response => self::scheduledCancel($x, (int) $p['id']));
        $r->get('/api/v1/statuses/{id}', fn (Ctx $x, Request $q, array $p): Response => self::getStatus($x, (int) $p['id']));
        $r->delete('/api/v1/statuses/{id}', fn (Ctx $x, Request $q, array $p): Response => self::deleteStatus($x, (int) $p['id']));
        $r->get('/api/v1/statuses/{id}/context', fn (Ctx $x, Request $q, array $p): Response => self::statusContext($x, (int) $p['id']));
        $r->post('/api/v1/statuses/{id}/favourite', fn (Ctx $x, Request $q, array $p): Response => self::favourite($x, (int) $p['id']));
        $r->post('/api/v1/statuses/{id}/unfavourite', fn (Ctx $x, Request $q, array $p): Response => self::favourite($x, (int) $p['id'], favourite: false));
        $r->post('/api/v1/statuses/{id}/reblog', fn (Ctx $x, Request $q, array $p): Response => self::reblog($x, (int) $p['id']));
        $r->post('/api/v1/statuses/{id}/unreblog', fn (Ctx $x, Request $q, array $p): Response => self::reblog($x, (int) $p['id'], reblog: false));
        $r->get('/api/v1/favourites', fn (Ctx $x, Request $q): Response => self::favourites($x, $q));

        // Timelines
        $r->get('/api/v1/timelines/home', fn (Ctx $x, Request $q): Response => self::timelineHome($x, $q));
        $r->get('/api/v1/timelines/public', fn (Ctx $x, Request $q): Response => self::timelinePublic($x, $q));
        $r->get('/api/v1/timelines/direct', fn (Ctx $x, Request $q): Response => self::timelineDirect($x, $q));

        // Media
        $r->post('/api/v1/media', fn (Ctx $x, Request $q): Response => self::mediaUpload($x, $q));
        $r->post('/api/v2/media', fn (Ctx $x, Request $q): Response => self::mediaUpload($x, $q));
        $r->get('/api/v1/media/{id}', fn (Ctx $x, Request $q, array $p): Response => self::mediaGet($x, (int) $p['id']));
        $r->patch('/api/v1/media/{id}', fn (Ctx $x, Request $q, array $p): Response => self::mediaUpdate($x, $q, (int) $p['id']));
        $r->put('/api/v1/media/{id}', fn (Ctx $x, Request $q, array $p): Response => self::mediaUpdate($x, $q, (int) $p['id']));

        // Preferences (Fedilab reads these)
        $r->get('/api/v1/preferences', fn (Ctx $x): Response => self::preferences());

        // Search (Fedilab uses v2)
        $r->get('/api/v2/search', fn (Ctx $x, Request $q): Response => self::search($x, $q));

        // Endpoints clients poll but Fedijet does not fill yet (phase 1):
        // they return empty collections, like Mastodon does when there is no data.
        $empty = fn (): Response => Response::json([]);
        $r->get('/api/v1/notifications', fn (Ctx $x, Request $q): Response => self::notifications($x, $q));
        $r->get('/api/v1/notifications/{id}', fn (Ctx $x, Request $q, array $p): Response => self::notification($x, (int) $p['id']));
        $r->post('/api/v1/notifications/clear', fn (Ctx $x): Response => self::notificationsClear($x));
        $r->post('/api/v1/notifications/{id}/dismiss', fn (Ctx $x, Request $q, array $p): Response => self::notificationsDismiss($x, (int) $p['id']));
        // The v2 endpoints mirror v1 (same payload; they exist for push-aware
        // clients such as Fedilab, which call the v2 paths).
        $r->get('/api/v2/notifications', fn (Ctx $x, Request $q): Response => self::notifications($x, $q));
        $r->get('/api/v2/notifications/unread_count', fn (Ctx $x): Response => self::notificationsUnreadCount($x));
        $r->get('/api/v2/notifications/{id}', fn (Ctx $x, Request $q, array $p): Response => self::notification($x, (int) $p['id']));
        $r->post('/api/v2/notifications/clear', fn (Ctx $x): Response => self::notificationsClear($x));
        $r->post('/api/v2/notifications/{id}/dismiss', fn (Ctx $x, Request $q, array $p): Response => self::notificationsDismiss($x, (int) $p['id']));
        $r->get('/api/v1/conversations', fn (Ctx $x, Request $q): Response => self::conversations($x, $q));
        $r->post('/api/v1/conversations/{id}/read', fn (Ctx $x, Request $q, array $p): Response => self::conversationRead($x, (string) $p['id']));
        $r->delete('/api/v1/conversations/{id}', fn (Ctx $x, Request $q, array $p): Response => self::conversationDelete($x, (string) $p['id']));
        $r->get('/api/v1/lists', fn (Ctx $x, Request $q): Response => self::listsIndex($x, $q));
        $r->post('/api/v1/lists', fn (Ctx $x, Request $q): Response => self::listsCreate($x, $q));
        $r->get('/api/v1/lists/{id}', fn (Ctx $x, Request $q, array $p): Response => self::listsShow($x, (int) $p['id']));
        $r->put('/api/v1/lists/{id}', fn (Ctx $x, Request $q, array $p): Response => self::listsUpdate($x, $q, (int) $p['id']));
        $r->patch('/api/v1/lists/{id}', fn (Ctx $x, Request $q, array $p): Response => self::listsUpdate($x, $q, (int) $p['id']));
        $r->delete('/api/v1/lists/{id}', fn (Ctx $x, Request $q, array $p): Response => self::listsDelete($x, (int) $p['id']));
        $r->get('/api/v1/lists/{id}/accounts', fn (Ctx $x, Request $q, array $p): Response => self::listsAccounts($x, $q, (int) $p['id']));
        $r->post('/api/v1/lists/{id}/accounts', fn (Ctx $x, Request $q, array $p): Response => self::listsAccountsAdd($x, $q, (int) $p['id']));
        $r->delete('/api/v1/lists/{id}/accounts', fn (Ctx $x, Request $q, array $p): Response => self::listsAccountsRemove($x, $q, (int) $p['id']));
        $r->get('/api/v1/timelines/list/{id}', fn (Ctx $x, Request $q, array $p): Response => self::timelineList($x, $q, (int) $p['id']));
        $r->get('/api/v1/bookmarks', fn (Ctx $x, Request $q): Response => self::bookmarks($x, $q));
        $r->get('/api/v1/announcements', $empty);
        $r->get('/api/v1/endorsements', $empty);
        $r->get('/api/v1/blocks', fn (Ctx $x, Request $q): Response => self::hiddenAccountList($x, $q, 'account_blocks'));
        $r->get('/api/v1/mutes', fn (Ctx $x, Request $q): Response => self::hiddenAccountList($x, $q, 'account_mutes'));
        $r->get('/api/v1/suggestions', $empty);
        $r->get('/api/v1/trends/tags', $empty, auth: false);
        $r->get('/api/v1/trends/statuses', $empty, auth: false);
        $r->get('/api/v1/trends/links', $empty, auth: false);
        $r->get('/api/v1/instance/activity', fn (Ctx $x): Response => self::instanceActivity($x), auth: false);
        $r->get('/api/v1/instance/rules', fn (Ctx $x): Response => self::instanceRules($x), auth: false);
        $r->get('/api/v1/markers', fn (Ctx $x): Response => Response::json((object) []));
        $r->post('/api/v1/markers', fn (Ctx $x): Response => Response::json((object) []));
    }

    private static function instance(Ctx $x): Response
    {
        $d = $x->domain;
        $s = $x->c->domains();

        return Response::json([
            'uri' => $d['host'],
            'domain' => $d['host'],
            'title' => $s->settingOrDefault($d['id'], 'site.title', 'Fedijet'),
            'short_description' => $s->settingOrDefault($d['id'], 'site.short_description', 'A Fedijet server.'),
            'description' => $s->settingOrDefault($d['id'], 'site.description', 'A Fedijet server.'),
            'version' => '4.2.0 (compatible; Fedijet 0.1)',
            'source_url' => 'https://github.com/aikencz/fedijet',
            'email' => $s->settingOrDefault($d['id'], 'site.contact_email', ''),
            'urls' => [],
            'usage' => ['users' => ['active_month' => count($x->c->users()->all($d['id']))]],
            'stats' => [
                'user_count' => count($x->c->users()->all($d['id'])),
                'status_count' => count($x->c->statuses()->publicTimeline($d['id'], 'local', null, 200)),
                'domain_count' => count($s->all()),
            ],
            'languages' => ['en'],
            'registrations' => ['enabled' => false, 'approval_required' => false],
            'configuration' => [
                'statuses' => ['max_characters' => self::statusMaxChars($x), 'max_media_attachments' => 4],
                'media_attachments' => ['supported_mime_types' => ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'video/mp4', 'audio/mpeg'], 'image_size_limit' => 16777216],
            ],
            'contact' => ['email' => '', 'account' => null],
            'rules' => [],
        ]);
    }

    private static function registerApp(Container $c, Request $q): Response
    {
        $name = trim($q->str('client_name'));
        if ($name === '') {
            throw new ApiError(422, 'client_name is required.');
        }
        $c->db()->execute(
            'INSERT INTO oauth_apps (client_name, redirect_uri, website, scopes) VALUES (:n, :r, :w, :s)',
            [
                'n' => mb_substr($name, 0, 200),
                'r' => $q->str('redirect_uris'),
                'w' => $q->str('website') ?: null,
                's' => $q->str('scopes') ?: 'read write follow',
            ]
        );
        $id = $c->db()->lastInsertId('oauth_apps_id_seq');

        return Response::json([
            'id' => (string) $id,
            'name' => $name,
            'website' => $q->str('website') ?: null,
            'redirect_uri' => $q->str('redirect_uris'),
            'client_id' => (string) $id,
            'client_secret' => 'fedijet-no-client-secret',
            'vapid_key' => '',
        ]);
    }

    private static function oauthToken(Ctx $x, Request $q): Response
    {
        $grant = $q->str('grant_type');
        if ($grant !== 'password' && $grant !== 'client_credentials' && $grant !== 'authorization_code') {
            throw new ApiError(400, 'unsupported_grant_type');
        }
        if ($grant === 'client_credentials') {
            $token = $x->c->tokenService()->issue(0, null);

            return Response::json(['access_token' => $token, 'token_type' => 'Bearer', 'scope' => 'read', 'created_at' => time()]);
        }

        if ($grant === 'authorization_code') {
            $clientId = (int) $q->str('client_id');
            $code = $q->str('code');
            $redirectUri = $q->str('redirect_uri');
            if ($clientId < 1 || $code === '' || $redirectUri === '') {
                throw new ApiError(400, 'invalid_request: client_id, code and redirect_uri are required');
            }
            $data = $x->c->tokenService()->consumeCode($code, $clientId, $redirectUri);
            if ($data === null) {
                throw new ApiError(400, 'invalid_grant: authorization code is invalid, expired or already used');
            }
            $token = $x->c->tokenService()->issue($data['user_id'], $data['app_id'], $data['scopes']);

            return Response::json([
                'access_token' => $token,
                'token_type' => 'Bearer',
                'scope' => $data['scopes'],
                'created_at' => time(),
            ]);
        }

        $username = trim($q->str('username'));
        $password = $q->str('password');
        // Clients may pass "user@domain" to pick a domain explicitly.
        $host = $x->domain['host'];
        if (str_contains($username, '@')) {
            [$username, $host] = array_pad(explode('@', $username, 2), 2, '');
            $domain = $x->c->domains()->findByHost(strtolower($host));
            if ($domain === null) {
                throw new ApiError(400, 'invalid_grant: unknown domain');
            }
            $host = $domain['host'];
        }
        $domain = $x->c->domains()->findByHost($host) ?? throw new ApiError(400, 'invalid_grant');
        $user = $x->c->users()->authenticate($domain['id'], $username, $password);
        if ($user === null) {
            throw new ApiError(400, 'invalid_grant: wrong username or password');
        }

        $appId = null;
        $clientId = $q->str('client_id');
        if ($clientId !== '') {
            $row = $x->c->db()->queryOne('SELECT id FROM oauth_apps WHERE id = :i', ['i' => (int) $clientId]);
            $appId = $row === null ? null : (int) $row['id'];
        }
        $scopes = $q->str('scopes') ?: 'read write follow';
        $token = $x->c->tokenService()->issue($user['id'], $appId, $scopes);

        return Response::json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'scope' => $scopes,
            'created_at' => time(),
        ]);
    }

    private static function oauthRevoke(Ctx $x, Request $q): Response
    {
        $token = $q->str('token');
        if ($token !== '') {
            $x->c->tokenService()->revokeByHash($token);
        }

        // OAuth revocation always answers 200 per RFC 7009.
        return Response::json([], 200);
    }

    private static function verifyCredentials(Ctx $x): Response
    {
        $user = $x->requireUser();
        $account = $x->c->accounts()->findByUserId($user['id']) ?? throw new ApiError(404, 'Record not found.');

        return Response::json($x->c->serializers()->credentialAccount($user, $account, (int) $account['id']));
    }

    private static function updateCredentials(Ctx $x, Request $q): Response
    {
        $accountId = $x->requireAccountId();
        $x->c->accounts()->update(
            $accountId,
            $q->str('display_name') !== '' ? $q->str('display_name') : (string) ($x->account['display_name'] ?? ''),
            $q->str('note') !== '' ? $q->str('note') : (string) ($x->account['note'] ?? ''),
            filter_var($q->str('locked', ''), FILTER_VALIDATE_BOOL) ?: false,
            filter_var($q->str('bot', ''), FILTER_VALIDATE_BOOL) ?: false,
        );
        foreach (['avatar' => 'avatar_url', 'header' => 'header_url'] as $field => $column) {
            if ($q->files[$field] ?? '') {
                self::storeProfileImage($x, $accountId, $q->files[$field], $column);
            }
        }
        $language = $q->str('default_language');
        if ($language === '') {
            // Mastodon sends source[default_language]; accept both shapes.
            $source = $q->input('source');
            $language = is_array($source) ? (string) ($source['default_language'] ?? $source['language'] ?? '') : '';
        }
        if ($language !== '' || $q->input('source') !== null) {
            try {
                $x->c->accounts()->setDefaultLanguage($accountId, strtolower(trim($language)));
            } catch (\InvalidArgumentException $e) {
                throw new ApiError(422, 'Invalid default_language.');
            }
        }
        $user = $x->requireUser();
        $account = $x->c->accounts()->find($accountId);

        return Response::json($x->c->serializers()->credentialAccount($user, $account, $accountId));
    }

    private static function relationships(Ctx $x, Request $q): Response
    {
        $accountId = $x->requireAccountId();
        $ids = $q->query['id'] ?? [];
        if (!is_array($ids)) {
            $ids = [$ids];
        }
        $out = [];
        foreach ($ids as $id) {
            $target = $x->c->accounts()->find((int) $id);
            if ($target !== null) {
                $out[] = $x->c->serializers()->relationship($accountId, $target);
            }
        }

        return Response::json($out);
    }

    private static function getAccount(Ctx $x, int $id): Response
    {
        $accountId = $x->requireAccountId();
        $account = $x->c->accounts()->find($id) ?? throw new ApiError(404, 'Record not found.');

        return Response::json($x->c->serializers()->account($account, $accountId, $x->domain['host']));
    }

    private static function accountStatuses(Ctx $x, Request $q, int $id): Response
    {
        $accountId = $x->requireAccountId();
        $target = $x->c->accounts()->find($id) ?? throw new ApiError(404, 'Record not found.');
        $limit = (int) $q->str('limit', '20');
        $maxId = $q->str('max_id') ?: null;
        $excludeReplies = $q->str('exclude_replies') === 'true';
        if (filter_var($q->str('pinned', ''), FILTER_VALIDATE_BOOL)) {
            $rows = (int) $target['id'] === $accountId
                ? $x->c->statuses()->pinsOf($accountId)
                : array_values(array_filter(
                    $x->c->statuses()->pinsOf((int) $target['id']),
                    static fn (array $r): bool => in_array($r['visibility'], ['public', 'unlisted'], true)
                ));
        } else {
            $rows = $x->c->statuses()->byAccount($id, $accountId, $maxId, $limit);
        }
        if ($excludeReplies) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['in_reply_to_id'] === null));
        }
        $out = array_map(fn (array $r): array => $x->c->serializers()->status($r, $accountId), $rows);

        return Response::json($out);
    }

    private static function accountList(Ctx $x, string $kind, int $id): Response
    {
        $accountId = $x->requireAccountId();
        $rows = $kind === 'followers' ? $x->c->accounts()->followersOf($id) : $x->c->accounts()->followingOf($id);
        $out = array_map(fn (array $r): array => $x->c->serializers()->account($r, $accountId, $x->domain['host']), $rows);

        return Response::json($out);
    }

    /** GET /api/v1/directory — profile directory of accounts on this domain. */
    private static function directory(Ctx $x, Request $q): Response
    {
        $accountId = $x->requireAccountId();
        $limit = min(80, max(1, (int) $q->str('limit', '40')));
        $offset = max(0, (int) $q->str('offset', '0'));
        // "new" lists fresh accounts; "active" (default) puts recent posters first.
        $order = $q->str('order') === 'new'
            ? 'a.created_at DESC, a.id DESC'
            : 'COALESCE(s.last_status_at, a.created_at) DESC, a.id DESC';
        $rows = $x->c->db()->query(
            "SELECT a.*, s.last_status_at
             FROM accounts a
             LEFT JOIN (
                 SELECT account_id, MAX(created_at) AS last_status_at
                 FROM statuses GROUP BY account_id
             ) s ON s.account_id = a.id
             WHERE a.domain_id = :d AND a.is_remote = false
             ORDER BY {$order}
             LIMIT :l OFFSET :o",
            ['d' => (int) $x->domain['id'], 'l' => $limit, 'o' => $offset]
        );
        $out = array_map(fn (array $r): array => $x->c->serializers()->account($r, $accountId, $x->domain['host']), $rows);

        return Response::json($out);
    }

    private static function follow(Ctx $x, int $id, bool $follow = true): Response
    {
        $accountId = $x->requireAccountId();
        $target = $x->c->accounts()->find($id) ?? throw new ApiError(404, 'Record not found.');
        if ((int) $target['id'] === $accountId) {
            throw new ApiError(422, 'You cannot follow yourself.');
        }
        $user = $x->requireUser();
        $base = \Fedijet\Fed\Actor::baseUrl($x->c, (int) $x->account['domain_id']);
        $actorUri = $base . '/users/' . $x->account['username'];
        $targetUri = (bool) $target['is_remote']
            ? (string) $target['uri']
            : \Fedijet\Fed\Actor::baseUrl($x->c, (int) $target['domain_id']) . '/users/' . $target['username'];

        if ($follow && (bool) $target['is_remote']) {
            // Remote follow: pending until their Accept arrives.
            $apId = $actorUri . '/follows/' . bin2hex(random_bytes(8));
            \Fedijet\Log\Log::info('follow: sending remote Follow', [
                'actor' => $actorUri,
                'target' => $targetUri,
                'ap_id' => $apId,
            ]);
            $x->c->accounts()->follow($accountId, (int) $target['id']);
            $x->c->db()->execute(
                'UPDATE follows SET pending = true, ap_id = :a WHERE account_id = :f AND target_account_id = :t',
                ['a' => $apId, 'f' => $accountId, 't' => (int) $target['id']]
            );
            \Fedijet\Fed\Deliver::toActorInbox(
                $x->c,
                \Fedijet\Fed\Activity::followActivity($actorUri, $targetUri, $apId),
                $user,
                (int) $target['id']
            );
        } elseif (!$follow) {
            $x->c->accounts()->unfollow($accountId, (int) $target['id']);
            if ((bool) $target['is_remote']) {
                // Best effort: tell the remote server we no longer follow.
                $apId = $actorUri . '/follows/' . bin2hex(random_bytes(8));
                $f = \Fedijet\Fed\Activity::followActivity($actorUri, $targetUri, $apId);
                \Fedijet\Fed\Deliver::toActorInbox(
                    $x->c,
                    \Fedijet\Fed\Activity::undoActivity($actorUri, $f),
                    $user,
                    (int) $target['id']
                );
            }
        } else {
            $x->c->accounts()->follow($accountId, (int) $target['id']);
            if (!(bool) $target['is_remote']) {
                $x->c->notifications()->create(
                    (int) $target['id'],
                    'follow',
                    $accountId,
                    null,
                    'follow:' . $accountId
                );
            }
        }

        $relationship = $x->c->serializers()->relationship($accountId, $target);
        if ((bool) $target['is_remote']) {
            $relationship['requested'] = $follow && $x->c->db()->queryOne(
                'SELECT 1 FROM follows WHERE account_id = :a AND target_account_id = :t AND pending = true',
                ['a' => $accountId, 't' => (int) $target['id']]
            ) !== null;
        }

        return Response::json($relationship);
    }

    private static function postStatus(Ctx $x, Request $q): Response
    {
        $user = $x->requireUser();
        $accountId = $x->requireAccountId();
        $content = trim($q->str('status'));
        $mediaIds = $q->input('media_ids');
        $mediaIds = is_array($mediaIds) ? $mediaIds : ($mediaIds !== null ? [$mediaIds] : []);
        if ($content === '' && $mediaIds === []) {
            throw new ApiError(422, 'Cannot post an empty status.');
        }
        $maxChars = self::statusMaxChars($x);
        if (mb_strlen($content) > $maxChars) {
            throw new ApiError(422, "Status is too long: " . mb_strlen($content) . " characters (limit {$maxChars}).");
        }
        $visibility = $q->str('visibility', 'public');
        if (!in_array($visibility, ['public', 'unlisted', 'private', 'direct'], true)) {
            throw new ApiError(422, 'Invalid visibility.');
        }
        $inReplyTo = null;
        $parent = null;
        $replyToId = $q->str('in_reply_to_id');
        if ($replyToId !== '') {
            $parent = self::resolveOriginal($x, (int) $replyToId);
            $inReplyTo = (int) $parent['id'];
        }
        // Native quote (Mastodon 4.4+): quote_id links the quoted status.
        $quoteId = $q->str('quote_id');
        if ($quoteId !== '') {
            $quoted = $x->c->statuses()->find((int) $quoteId);
            if ($quoted === null) {
                throw new ApiError(404, 'Quoted status not found.');
            }
            $quoteUrl = 'https://' . (string) ($quoted['domain_host'] ?? '') . '/@' . $quoted['username'] . '/' . (int) $quoted['id'];
            if (!str_contains($content, $quoteUrl)) {
                $content = trim($content . ' ' . $quoteUrl);
            }
        }
        // Direct messages are routed by @mentions; store them so the
        // recipient sees the message in their DM timeline/conversations.
        $mentionedIds = self::extractMentions($x, $content);
        if ($parent !== null && !in_array((int) $parent['account_id'], $mentionedIds, true) && (int) $parent['account_id'] !== $accountId) {
            $mentionedIds[] = (int) $parent['account_id'];
        }
        // Scheduling: store the status and return a ScheduledStatus instead
        // of publishing; schedule:publish (systemd timer) picks it up.
        $scheduledAt = trim($q->str('scheduled_at'));
        if ($scheduledAt !== '') {
            try {
                $when = new \DateTimeImmutable($scheduledAt);
            } catch (\Exception) {
                throw new ApiError(422, 'Invalid scheduled_at.');
            }
            if ($when <= new \DateTimeImmutable('now')) {
                throw new ApiError(422, 'scheduled_at must be in the future.');
            }
            $id = $x->c->statuses()->schedule(
                $accountId,
                $content,
                $visibility,
                $inReplyTo,
                $q->str('language') ?: null,
                $q->str('spoiler_text'),
                filter_var($q->str('sensitive', ''), FILTER_VALIDATE_BOOL) ?: false,
                $mediaIds,
                $mentionedIds,
                $when->format('Y-m-d\TH:i:sP')
            );
            \Fedijet\Log\Log::info('schedule: created', [
                'id' => $id,
                'author' => $x->account['username'],
                'scheduled_at' => $when->format('c'),
            ]);

            return Response::json(Publisher::scheduledJson(
                $x->c->statuses()->findScheduled($id, $accountId) ?? throw new ApiError(500, 'Could not schedule status.'),
                array_map(
                    fn (int|string $mid): array => $x->c->media()->find((int) $mid) ?? [],
                    $mediaIds
                ),
                $x->c->serializers()
            ));
        }
        $row = Publisher::publish(
            $x,
            $content,
            $visibility,
            $inReplyTo,
            $q->str('language') ?: null,
            $q->str('spoiler_text'),
            filter_var($q->str('sensitive', ''), FILTER_VALIDATE_BOOL) ?: false,
            $mediaIds,
            $mentionedIds,
        );

        return Response::json($x->c->serializers()->status($row, $accountId));
    }


    private static function getStatus(Ctx $x, int $id): Response
    {
        $accountId = $x->requireAccountId();
        $row = $x->c->statuses()->find($id) ?? throw new ApiError(404, 'Record not found.');
        if (in_array($row['visibility'], ['private', 'direct'], true)
            && (int) $row['account_id'] !== $accountId
            && !$x->c->accounts()->follows($accountId, (int) $row['account_id'])
            && !$x->c->statuses()->mentionsAccount($id, $accountId)) {
            throw new ApiError(404, 'Record not found.');
        }

        return Response::json($x->c->serializers()->status($row, $accountId));
    }

    private static function deleteStatus(Ctx $x, int $id): Response
    {
        $accountId = $x->requireAccountId();
        $row = $x->c->statuses()->find($id) ?? throw new ApiError(404, 'Record not found.');
        if ((int) $row['account_id'] !== $accountId) {
            throw new ApiError(403, 'You can only delete your own statuses.');
        }

        return self::deleteStatusFor($x, $id, $x->requireUser());
    }

    /**
     * Soft-delete a status (and every boost of it) and federate the AP Delete
     * to the author's followers; shared by the token API and the web client.
     * @param array<string, mixed> $signingUser the author's user row (the
     *      server signs admin deletions with the local author's key)
     */
    public static function deleteStatusFor(Ctx $x, int $id, array $signingUser): Response
    {
        $row = $x->c->statuses()->find($id) ?? throw new ApiError(404, 'Record not found.');
        // Boost wrappers resolve to the boosted original.
        if ($row['reblog_of_id'] !== null) {
            $row = $x->c->statuses()->find((int) $row['reblog_of_id']) ?? throw new ApiError(404, 'Record not found.');
            $id = (int) $row['id'];
        }
        $author = $x->c->accounts()->find((int) $row['account_id']) ?? throw new ApiError(404, 'Record not found.');
        $base = \Fedijet\Fed\Actor::baseUrl($x->c, (int) $author['domain_id']);
        $statusUri = $row['uri'] !== null && $row['uri'] !== ''
            ? (string) $row['uri']
            : $base . '/users/' . $author['username'] . '/statuses/' . $id;
        $x->c->statuses()->softDelete($id);
        // Deleting a status also removes all boosts of it.
        $x->c->statuses()->softDeleteWhere('reblog_of_id = :i', ['i' => $id]);
        \Fedijet\Fed\Deliver::toFollowers(
            $x->c,
            \Fedijet\Fed\Activity::deleteActivity($base . '/users/' . $author['username'], $statusUri),
            $signingUser,
            (int) $author['id']
        );

        return Response::json(['text' => 'Status deleted.']);
    }

    private static function statusContext(Ctx $x, int $id): Response
    {
        return Response::json(self::contextFor($x, $id, $x->requireAccountId()));
    }

    /** @return array{ancestors: array<int, array<string, mixed>>, descendants: array<int, array<string, mixed>>} */
    public static function contextFor(Ctx $x, int $id, int $accountId): array
    {
        $x->c->statuses()->find($id) ?? throw new ApiError(404, 'Record not found.');
        [$ancestors, $descendants] = $x->c->statuses()->context($id);

        return [
            'ancestors' => array_map(fn (array $r): array => $x->c->serializers()->status($r, $accountId), $ancestors),
            'descendants' => array_map(fn (array $r): array => $x->c->serializers()->status($r, $accountId), $descendants),
        ];
    }

    /**
     * Clients sometimes address actions by the boost wrapper's id instead of
     * the boosted original's id. Resolve wrappers to their original so
     * favourite/reblog/reply act on the real status; returns the original row.
     * @return array<string, mixed>
     */
    private static function resolveOriginal(Ctx $x, int $id): array
    {
        $row = $x->c->statuses()->find($id) ?? throw new ApiError(404, 'Record not found.');
        if ($row['reblog_of_id'] !== null) {
            $row = $x->c->statuses()->find((int) $row['reblog_of_id']) ?? throw new ApiError(404, 'Record not found.');
        }

        return $row;
    }

    private static function favourite(Ctx $x, int $id, bool $favourite = true): Response
    {
        return Response::json(self::favouriteFor($x, $id, $favourite, $x->requireUser(), $x->account));
    }

    /**
     * Favourite/unfavourite resolved to the original status; shared by the
     * token API and the web client. @return array<string, mixed> status JSON
     * @param array<string, mixed>|null $user
     * @param array<string, mixed>|null $account
     */
    public static function favouriteFor(Ctx $x, int $id, bool $favourite, ?array $user, ?array $account): array
    {
        $accountId = (int) ($account['id'] ?? throw new ApiError(401, 'The access token is invalid.'));
        $row = self::resolveOriginal($x, $id);
        $originalId = (int) $row['id'];
        $favourite
            ? $x->c->statuses()->favourite($accountId, $originalId)
            : $x->c->statuses()->unfavourite($accountId, $originalId);

        // Federate the like when the status (or its author) is remote.
        $isRemote = $row['uri'] !== null && $row['uri'] !== '';
        $author = $x->c->accounts()->find((int) $row['account_id']);
        if ($favourite && $author !== null && !(bool) $author['is_remote'] && (int) $author['id'] !== $accountId) {
            $x->c->notifications()->create(
                (int) $author['id'],
                'favourite',
                $accountId,
                $originalId,
                'favourite:' . $originalId . ':' . $accountId
            );
        }
        if ($isRemote && $author !== null && (bool) $author['is_remote'] && $user !== null && $account !== null) {
            $base = \Fedijet\Fed\Actor::baseUrl($x->c, (int) $account['domain_id']);
            $actorUri = $base . '/users/' . $account['username'];
            $like = \Fedijet\Fed\Activity::likeActivity($actorUri, (string) $row['uri'], $actorUri . '#likes/' . $originalId);
            \Fedijet\Fed\Deliver::toActorInbox(
                $x->c,
                $favourite ? $like : \Fedijet\Fed\Activity::undoActivity($actorUri, $like),
                $user,
                (int) $author['id']
            );
        }

        return $x->c->serializers()->status($row, $accountId);
    }

    private static function reblog(Ctx $x, int $id, bool $reblog = true): Response
    {
        return Response::json(self::reblogFor($x, $id, $reblog, $x->requireUser(), $x->account));
    }

    /**
     * Boost/unboost resolved to the original status; shared by the token API
     * and the web client. @return array<string, mixed> status JSON
     * @param array<string, mixed>|null $user
     * @param array<string, mixed>|null $account
     */
    public static function reblogFor(Ctx $x, int $id, bool $reblog, ?array $user, ?array $account): array
    {
        $accountId = (int) ($account['id'] ?? throw new ApiError(401, 'The access token is invalid.'));
        $row = self::resolveOriginal($x, $id);
        $originalId = (int) $row['id'];
        $author = $x->c->accounts()->find((int) $row['account_id']);
        $isRemoteAuthor = $author !== null && (bool) $author['is_remote'];
        if ($reblog) {
            $existing = $x->c->db()->queryOne(
                'SELECT id FROM statuses WHERE account_id = :a AND reblog_of_id = :r AND deleted_at IS NULL',
                ['a' => $accountId, 'r' => $originalId]
            );
            if ($existing === null) {
                $x->c->statuses()->create(
                    (int) $account['domain_id'],
                    $accountId,
                    '',
                    $row['visibility'] === 'public' ? 'public' : 'unlisted',
                    null,
                    null,
                    reblogOf: $originalId,
                );
                $existing = $x->c->db()->queryOne(
                    'SELECT id FROM statuses WHERE account_id = :a AND reblog_of_id = :r AND deleted_at IS NULL',
                    ['a' => $accountId, 'r' => $originalId]
                );
            }
            // Mastodon returns the wrapper status with the original nested
            // inside; clients check the reblogged flag to confirm success.
            $wrapper = $x->c->statuses()->find((int) $existing['id']) ?? throw new ApiError(500, 'Could not reblog.');
            if (!$isRemoteAuthor && (int) $row['account_id'] !== $accountId) {
                $x->c->notifications()->create(
                    (int) $row['account_id'],
                    'reblog',
                    $accountId,
                    $originalId,
                    'reblog:' . $originalId . ':' . $accountId
                );
            }
            if ($isRemoteAuthor && $row['uri'] !== null && $user !== null) {
                $base = \Fedijet\Fed\Actor::baseUrl($x->c, (int) $account['domain_id']);
                $actorUri = $base . '/users/' . $account['username'];
                $announce = \Fedijet\Fed\Activity::announceActivity(
                    $actorUri,
                    (string) $row['uri'],
                    $actorUri . '/announces/' . $existing['id']
                );
                \Fedijet\Fed\Deliver::toActorInbox($x->c, $announce, $user, (int) $author['id']);
            }
            $json = $x->c->serializers()->status($wrapper, $accountId);
            $json['reblogged'] = true;
            if (isset($json['reblog'])) {
                $json['reblog']['reblogged'] = true;
                $json['reblog']['reblogs_count'] = max(1, (int) $json['reblog']['reblogs_count']);
            }

            return $json;
        }

        $x->c->db()->execute(
            'UPDATE statuses SET deleted_at = now() WHERE account_id = :a AND reblog_of_id = :r AND deleted_at IS NULL',
            ['a' => $accountId, 'r' => $originalId]
        );
        if ($isRemoteAuthor && $row['uri'] !== null && $user !== null) {
            $base = \Fedijet\Fed\Actor::baseUrl($x->c, (int) $account['domain_id']);
            $actorUri = $base . '/users/' . $account['username'];
            $announce = \Fedijet\Fed\Activity::announceActivity(
                $actorUri,
                (string) $row['uri'],
                $actorUri . '/announces/' . $originalId
            );
            \Fedijet\Fed\Deliver::toActorInbox($x->c, \Fedijet\Fed\Activity::undoActivity($actorUri, $announce), $user, (int) $author['id']);
        }
        $json = $x->c->serializers()->status($row, $accountId);
        $json['reblogged'] = false;

        return $json;
    }

    private static function favourites(Ctx $x, Request $q): Response
    {
        $accountId = $x->requireAccountId();
        $rows = $x->c->statuses()->favouritesOf($accountId, (int) $q->str('limit', '20'));

        return Response::json(array_map(fn (array $r): array => $x->c->serializers()->status($r, $accountId), $rows));
    }

    private static function timelineHome(Ctx $x, Request $q): Response
    {
        return Response::json(self::timelineHomeFor(
            $x,
            $q->str('max_id') ?: null,
            $q->str('since_id') ?: null,
            (int) $q->str('limit', '20'),
            $x->requireAccountId()
        ));
    }

    /** @return array<int, array<string, mixed>> serialized home timeline statuses */
    public static function timelineHomeFor(Ctx $x, ?string $maxId, ?string $sinceId, int $limit, int $accountId): array
    {
        $rows = $x->c->statuses()->homeTimeline($accountId, $maxId, $sinceId, $limit);

        return array_map(fn (array $r): array => $x->c->serializers()->status($r, $accountId), $rows);
    }

    /** @return array<int, int> mentioned account ids found in the text */
    private static function extractMentions(Ctx $x, string $content): array
    {
        $ids = [];
        if (preg_match_all('/@([a-zA-Z0-9_]+)(?:@([a-zA-Z0-9.-]+))?/', $content, $m, PREG_SET_ORDER) === 0) {
            return $ids;
        }
        foreach ($m as $mention) {
            $host = $mention[2] ?? '';
            $domain = $host === '' ? null : $x->c->domains()->findByHost(strtolower($host));
            if ($host !== '' && $domain === null) {
                // Remote domain: resolve the mentioned actor (account row or
                // webfinger) so federated mentions and DMs get delivered.
                $remote = \Fedijet\Fed\Remote::resolveAccount($x->c, $mention[1] . '@' . strtolower($host), $x->user);
                if ($remote !== null) {
                    $ids[] = (int) $remote['id'];
                }
                continue;
            }
            if ($host === '') {
                // No domain given: prefer the active domain, fall back to any local match.
                $row = $x->c->db()->queryOne(
                    'SELECT a.id FROM accounts a
                     WHERE a.disabled = false AND a.is_remote = false AND lower(a.username) = lower(:n) AND a.domain_id = :d',
                    ['n' => $mention[1], 'd' => $x->domain['id']]
                ) ?? $x->c->db()->queryOne(
                    'SELECT a.id FROM accounts a
                     WHERE a.disabled = false AND a.is_remote = false AND lower(a.username) = lower(:n)',
                    ['n' => $mention[1]]
                );
            } else {
                $row = $x->c->db()->queryOne(
                    'SELECT a.id FROM accounts a
                     WHERE a.disabled = false AND lower(a.username) = lower(:n) AND a.host = :h',
                    ['n' => $mention[1], 'h' => strtolower($host)]
                );
            }
            if ($row !== null) {
                $ids[] = (int) $row['id'];
            }
        }

        return array_values(array_unique($ids));
    }

    private static function timelineDirect(Ctx $x, Request $q): Response
    {
        $accountId = $x->requireAccountId();
        $rows = $x->c->statuses()->directTimeline(
            $accountId,
            $q->str('max_id') ?: null,
            max((int) $q->str('limit', '20'), 20)
        );
        $hidden = array_fill_keys($x->c->statuses()->hiddenConversationKeys($accountId), true);
        $out = [];
        foreach ($rows as $row) {
            $key = implode(',', self::conversationOthers($x, $row, $accountId));
            if (isset($hidden[$key])) {
                continue;
            }
            $out[] = $x->c->serializers()->status($row, $accountId);
            if (count($out) >= min(max((int) $q->str('limit', '20'), 1), 40)) {
                break;
            }
        }

        return Response::json($out);
    }

    private static function conversationDelete(Ctx $x, string $id): Response
    {
        $accountId = $x->requireAccountId();
        $deleted = false;
        foreach ($x->c->statuses()->directTimeline($accountId, null, 200) as $row) {
            $key = implode(',', self::conversationOthers($x, $row, $accountId));
            if ((string) crc32($key) === $id) {
                $x->c->statuses()->hideConversation($accountId, $key);
                $deleted = true;
            }
        }

        return Response::json([], $deleted ? 200 : 404);
    }

    private static function conversationRead(Ctx $x, string $id): Response
    {
        $accountId = $x->requireAccountId();
        foreach ($x->c->statuses()->directTimeline($accountId, null, 200) as $row) {
            $key = implode(',', self::conversationOthers($x, $row, $accountId));
            if ((string) crc32($key) === $id) {
                return Response::json(['id' => $id, 'unread' => false]);
            }
        }

        return Response::json(['id' => $id, 'unread' => false]);
    }

    /** Conversation key: sorted ids of the other participants (viewer relative). @return array<int, int> */
    private static function conversationOthers(Ctx $x, array $row, int $accountId): array
    {
        $others = [];
        if ((int) $row['account_id'] !== $accountId) {
            $others[] = (int) $row['account_id'];
        }
        foreach ($x->c->statuses()->mentionsFor((int) $row['id']) as $mention) {
            if ($mention['account_id'] !== $accountId) {
                $others[] = $mention['account_id'];
            }
        }
        $others = array_values(array_unique($others));
        sort($others);

        return $others;
    }

    private static function conversations(Ctx $x, Request $q): Response
    {
        $accountId = $x->requireAccountId();
        $rows = $x->c->statuses()->directTimeline($accountId, null, 60);
        $hidden = array_fill_keys($x->c->statuses()->hiddenConversationKeys($accountId), true);

        // Group DMs into conversations by the set of other participants.
        $groups = [];
        foreach ($rows as $row) {
            $others = self::conversationOthers($x, $row, $accountId);
            $key = implode(',', $others);
            if (isset($hidden[$key])) {
                continue;
            }
            $groups[$key]['last_id'] = max((int) $row['id'], $groups[$key]['last_id'] ?? 0);
            foreach ($others as $other) {
                $groups[$key]['accounts'][$other] = true;
            }
        }

        $out = [];
        foreach ($groups as $key => $group) {
            $last = $x->c->statuses()->find($group['last_id']);
            if ($last === null) {
                continue;
            }
            $accounts = [];
            foreach (array_keys($group['accounts']) as $otherId) {
                $accountRow = $x->c->accounts()->find((int) $otherId);
                if ($accountRow !== null) {
                    $accounts[] = $x->c->serializers()->account($accountRow, $accountId, $x->domain['host']);
                }
            }
            $out[] = [
                'id' => (string) crc32((string) $key),
                'unread' => false,
                'accounts' => $accounts,
                'last_status' => $x->c->serializers()->status($last, $accountId),
            ];
        }

        return Response::json($out);
    }

    private static function timelinePublic(Ctx $x, Request $q): Response
    {
        $accountId = $x->requireAccountId();
        // Mastodon client conventions: ?local=true -> this instance's posts,
        // ?remote=true -> federated posts, none -> both.
        $scope = 'mixed';
        if (filter_var($q->str('local', ''), FILTER_VALIDATE_BOOL)) {
            $scope = 'local';
        } elseif (filter_var($q->str('remote', ''), FILTER_VALIDATE_BOOL)) {
            $scope = 'remote';
        }
        $rows = $x->c->statuses()->publicTimeline(
            $x->domain['id'],
            $scope,
            $q->str('max_id') ?: null,
            (int) $q->str('limit', '20'),
            $accountId
        );

        return Response::json(array_map(fn (array $r): array => $x->c->serializers()->status($r, $accountId), $rows));
    }

    private static function mediaUpload(Ctx $x, Request $q): Response
    {
        $accountId = $x->requireAccountId();
        $tmp = (string) ($q->files['file'] ?? '');
        if ($tmp === '' || !is_file($tmp)) {
            throw new ApiError(422, 'file is required.');
        }
        $name = $_FILES['file']['name'] ?? 'upload';
        $mime = mime_content_type($tmp) ?: 'application/octet-stream';
        $id = $x->c->media()->upload(
            $x->domain['id'],
            $accountId,
            $tmp,
            is_array($name) ? 'upload' : (string) $name,
            (string) $mime,
            $q->str('description') ?: null,
        );
        $row = $x->c->media()->find($id) ?? throw new ApiError(500, 'Upload failed.');

        return Response::json($x->c->serializers()->mediaAttachment($row));
    }

    private static function mediaGet(Ctx $x, int $id): Response
    {
        $x->requireAccountId();
        $row = $x->c->media()->find($id) ?? throw new ApiError(404, 'Record not found.');

        return Response::json($x->c->serializers()->mediaAttachment($row));
    }

    private static function mediaUpdate(Ctx $x, Request $q, int $id): Response
    {
        $accountId = $x->requireAccountId();
        $row = $x->c->media()->find($id) ?? throw new ApiError(404, 'Record not found.');
        if ((int) $row['account_id'] !== $accountId) {
            throw new ApiError(403, 'Not your media.');
        }
        if ($q->str('description') !== '') {
            $x->c->media()->setDescription($id, $accountId, $q->str('description'));
        }
        $row = $x->c->media()->find($id) ?? throw new ApiError(404, 'Record not found.');

        return Response::json($x->c->serializers()->mediaAttachment($row));
    }

    private static function mediaBinary(Ctx $x, array $p): Response
    {
        $row = $x->c->media()->find((int) $p['id']) ?? throw new ApiError(404, 'Record not found.');
        $data = $x->c->media()->data((int) $p['id']);
        if ($data === null) {
            throw new ApiError(404, 'Record not found.');
        }

        return new \Fedijet\Http\Response(200, $data, [
            'Content-Type' => (string) $row['mime_type'],
            'Content-Length' => (string) strlen($data),
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    /** @return array<string, mixed> */
    /**
     * Account search shared by /api/v2/search and /api/v1/accounts/search.
     * @return array<int, array<string, mixed>>
     */
    private static function searchAccounts(Ctx $x, string $term, int $limit): array
    {
        $accountId = (int) ($x->account['id'] ?? 0);
        // Allow "user" or "user@domain" queries; default to the active domain.
        [$name, $termHost] = array_pad(explode('@', $term, 2), 2, null);
        $params = ['p' => '%' . str_replace(['%', '_'], ['\\%', '\\_'], strtolower($name)) . '%', 'limit' => $limit];
        if ($termHost !== null && $termHost !== '') {
            $params['h'] = strtolower($termHost);
            $cond = 'a.host = :h AND lower(a.username) LIKE :p';
        } else {
            $cond = 'lower(a.username) LIKE :p';
        }
        $rows = $x->c->db()->query(
            "SELECT a.*, a.username, a.host AS domain_host
             FROM accounts a
             WHERE a.disabled = false AND {$cond}
             ORDER BY a.username
             LIMIT :limit",
            $params
        );
        $accounts = array_map(fn (array $r): array => $x->c->serializers()->account($r, $accountId, $x->domain['host']), $rows);
        if ($termHost !== null && $termHost !== '' && $rows === []
            && $x->c->domains()->findByHost(strtolower($termHost)) === null) {
            // Unknown remote domain: resolve via webfinger so users can be found and followed.
            $remote = \Fedijet\Fed\Remote::resolveAccount($x->c, $name . '@' . strtolower($termHost), $x->user);
            if ($remote !== null) {
                $accounts[] = $x->c->serializers()->account($remote, $accountId, $x->domain['host']);
            }
        }

        return $accounts;
    }

    private static function familiarFollowers(Ctx $x, Request $q): Response
    {
        $accountId = $x->requireAccountId();
        $ids = $q->input('id') ?? $q->query('id');
        $out = [];
        foreach (is_array($ids) ? $ids : (is_scalar($ids) ? [$ids] : []) as $targetId) {
            $targetId = (int) $targetId;
            if ($x->c->accounts()->find($targetId) === null) {
                continue;
            }
            $rows = $x->c->db()->query(
                'SELECT a.*, a.username, a.host AS domain_host
                 FROM follows their_followers
                 JOIN accounts a ON a.id = their_followers.account_id
                 WHERE their_followers.target_account_id = :t
                   AND a.disabled = false
                   AND EXISTS (SELECT 1 FROM follows mine
                               WHERE mine.account_id = :me AND mine.target_account_id = a.id AND mine.pending = false)
                 ORDER BY a.id
                 LIMIT 3',
                ['t' => $targetId, 'me' => $accountId]
            );
            $out[] = [
                'id' => (string) $targetId,
                'accounts' => array_map(
                    fn (array $r): array => $x->c->serializers()->account($r, $accountId, $x->domain['host']),
                    $rows
                ),
            ];
        }

        return Response::json($out);
    }

    private static function accountsSearch(Ctx $x, Request $q): Response
    {
        $accountId = $x->requireAccountId();
        $term = trim($q->str('q'));
        $limit = min(max((int) $q->str('limit', '20'), 1), 40);

        return Response::json($term === '' ? [] : self::searchAccounts($x, $term, $limit));
    }

    private static function instancePolicyPage(Ctx $x, string $setting): Response
    {
        $raw = $x->c->domains()->getSetting(null, $setting, '');
        $text = is_string($raw) ? trim($raw) : '';

        return Response::json([
            'updated_at' => (new \DateTimeImmutable('now'))->format('Y-m-d\TH:i:s.000P'),
            'content' => \Fedijet\Html\Content::render($text),
        ]);
    }

    private static function extendedDescription(Ctx $x): Response
    {
        $raw = $x->c->domains()->getSetting(null, 'instance.description', '');
        $text = is_string($raw) ? trim($raw) : '';

        return Response::json([
            'updated_at' => (new \DateTimeImmutable('now'))->format('Y-m-d\TH:i:s.000P'),
            'content' => \Fedijet\Html\Content::render($text),
        ]);
    }

    private static function search(Ctx $x, Request $q): Response
    {
        $accountId = $x->requireAccountId();
        $term = trim($q->str('q'));
        $type = $q->str('type'); // accounts, statuses, hashtags or empty for all
        $limit = min(max((int) $q->str('limit', '20'), 1), 40);

        $accounts = ($term !== '' && ($type === '' || $type === 'accounts'))
            ? self::searchAccounts($x, $term, $limit)
            : [];

        $statuses = [];
        if ($term !== '' && ($type === '' || $type === 'statuses')) {
            $rows = $x->c->db()->query(
                "SELECT s.*, a.username, a.host AS domain_host
                 FROM statuses s
                 JOIN accounts a ON a.id = s.account_id
                                                   WHERE s.deleted_at IS NULL AND a.disabled = false
                   AND s.domain_id = :d AND s.visibility IN ('public', 'unlisted')
                   AND s.content ILIKE :p
                 ORDER BY s.id DESC
                 LIMIT :limit",
                ['d' => $x->domain['id'], 'p' => '%' . str_replace(['%', '_'], ['\\%', '\\_'], $term) . '%', 'limit' => $limit]
            );
            $statuses = array_map(fn (array $r): array => $x->c->serializers()->status($r, $accountId), $rows);
        }

        $hashtags = [];
        if ($term !== '' && ($type === '' || $type === 'hashtags')) {
            $host = $x->domain['host'];
            $hashtags = array_map(
                static fn (array $t): array => [
                    'name' => $t['name'],
                    'url' => "https://{$host}/tags/" . $t['name'],
                    'history' => [],
                    'following' => false,
                ],
                $x->c->statuses()->searchTags($term, $limit)
            );
        }

        return Response::json([
            'accounts' => $accounts,
            'statuses' => $statuses,
            'hashtags' => $hashtags,
        ]);
    }

    private static function block(Ctx $x, int $id, bool $block): Response
    {
        $accountId = $x->requireAccountId();
        $target = $x->c->accounts()->find($id) ?? throw new ApiError(404, 'Record not found.');
        $block
            ? $x->c->accounts()->block($accountId, (int) $target['id'])
            : $x->c->accounts()->unblock($accountId, (int) $target['id']);

        return Response::json($x->c->serializers()->relationship($accountId, $target));
    }

    private static function mute(Ctx $x, int $id, bool $mute): Response
    {
        $accountId = $x->requireAccountId();
        $target = $x->c->accounts()->find($id) ?? throw new ApiError(404, 'Record not found.');
        $mute
            ? $x->c->accounts()->mute($accountId, (int) $target['id'])
            : $x->c->accounts()->unmute($accountId, (int) $target['id']);

        return Response::json($x->c->serializers()->relationship($accountId, $target));
    }

    private static function hiddenAccountList(Ctx $x, Request $q, string $table): Response
    {
        $accountId = $x->requireAccountId();
        $rows = $x->c->accounts()->accountList($table, $accountId, $q->str('max_id') ?: null, (int) $q->str('limit', '40'));

        return Response::json(array_map(
            fn (array $r): array => $x->c->serializers()->account($r, $accountId, $x->domain['host']),
            $rows
        ));
    }

    private static function bookmark(Ctx $x, int $id, bool $bookmark): Response
    {
        $accountId = $x->requireAccountId();
        $row = self::resolveOriginal($x, $id);
        $bookmark
            ? $x->c->statuses()->bookmark($accountId, (int) $row['id'])
            : $x->c->statuses()->unbookmark($accountId, (int) $row['id']);

        return Response::json($x->c->serializers()->status($row, $accountId));
    }

    private static function bookmarks(Ctx $x, Request $q): Response
    {
        $accountId = $x->requireAccountId();
        $rows = $x->c->statuses()->bookmarksOf($accountId, $q->str('max_id') ?: null, (int) $q->str('limit', '20'));

        return Response::json(array_map(fn (array $r): array => $x->c->serializers()->status($r, $accountId), $rows));
    }

    private static function pin(Ctx $x, int $id, bool $pin): Response
    {
        $accountId = $x->requireAccountId();
        $row = self::resolveOriginal($x, $id);
        if ((int) $row['account_id'] !== $accountId) {
            throw new ApiError(422, 'You can only pin your own statuses.');
        }
        $pin
            ? $x->c->statuses()->pin($accountId, (int) $row['id'])
            : $x->c->statuses()->unpin($accountId, (int) $row['id']);

        return Response::json($x->c->serializers()->status($row, $accountId));
    }

    private static function scheduledJson(Ctx $x, array $row): array
    {
        $mediaIds = json_decode((string) $row['media_ids'], true) ?? [];

        return Publisher::scheduledJson($row, array_map(
            fn (int|string $mid): array => $x->c->media()->find((int) $mid) ?? [],
            is_array($mediaIds) ? $mediaIds : []
        ), $x->c->serializers());
    }

    private static function scheduledList(Ctx $x, Request $q): Response
    {
        $accountId = $x->requireAccountId();
        $rows = $x->c->statuses()->scheduledFor($accountId, $q->str('max_id') ?: null, (int) $q->str('limit', '20'));

        return Response::json(array_map(fn (array $r): array => self::scheduledJson($x, $r), $rows));
    }

    private static function scheduledShow(Ctx $x, int $id): Response
    {
        $accountId = $x->requireAccountId();
        $row = $x->c->statuses()->findScheduled($id, $accountId) ?? throw new ApiError(404, 'Record not found.');

        return Response::json(self::scheduledJson($x, $row));
    }

    private static function scheduledReschedule(Ctx $x, Request $q, int $id): Response
    {
        $accountId = $x->requireAccountId();
        $row = $x->c->statuses()->findScheduled($id, $accountId) ?? throw new ApiError(404, 'Record not found.');
        $when = trim($q->str('scheduled_at'));
        if ($when === '') {
            throw new ApiError(422, 'scheduled_at is required.');
        }
        try {
            $at = new \DateTimeImmutable($when);
        } catch (\Exception) {
            throw new ApiError(422, 'Invalid scheduled_at.');
        }
        if ($at <= new \DateTimeImmutable('now')) {
            throw new ApiError(422, 'scheduled_at must be in the future.');
        }
        $x->c->statuses()->reschedule($id, $accountId, $at->format('Y-m-d\TH:i:sP'));
        \Fedijet\Log\Log::info('schedule: rescheduled', ['id' => $id, 'scheduled_at' => $at->format('c')]);

        return Response::json(self::scheduledJson($x, $x->c->statuses()->findScheduled($id, $accountId) ?? $row));
    }

    private static function scheduledCancel(Ctx $x, int $id): Response
    {
        $accountId = $x->requireAccountId();
        $x->c->statuses()->findScheduled($id, $accountId) ?? throw new ApiError(404, 'Record not found.');
        $x->c->statuses()->cancelScheduled($id, $accountId);
        \Fedijet\Log\Log::info('schedule: cancelled', ['id' => $id]);

        return Response::json([]);
    }

    private static function editStatus(Ctx $x, Request $q, int $id): Response
    {
        $accountId = $x->requireAccountId();
        $user = $x->requireUser();
        $row = $x->c->statuses()->find($id) ?? throw new ApiError(404, 'Record not found.');
        if ((int) $row['account_id'] !== $accountId) {
            throw new ApiError(403, 'You can only edit your own statuses.');
        }
        if ((bool) ($row['reblog_of_id'] !== null)) {
            throw new ApiError(422, 'Boosts cannot be edited.');
        }
        $content = trim($q->str('status'));
        $mediaIds = $q->input('media_ids');
        if ($content === '' && ($mediaIds === null || $mediaIds === [])) {
            throw new ApiError(422, 'Cannot save an empty status.');
        }
        $maxChars = self::statusMaxChars($x);
        if (mb_strlen($content) > $maxChars) {
            throw new ApiError(422, "Status is too long: " . mb_strlen($content) . " characters (limit {$maxChars}).");
        }
        $x->c->statuses()->updateStatus(
            $id,
            $content,
            $q->str('spoiler_text'),
            filter_var($q->str('sensitive', ''), FILTER_VALIDATE_BOOL) ?: false,
            \Fedijet\Repo\StatusRepo::extractTags($content)
        );
        $updated = $x->c->statuses()->find($id) ?? throw new ApiError(500, 'Could not update status.');
        $base = \Fedijet\Fed\Actor::baseUrl($x->c, (int) $x->account['domain_id']);
        $cUri = $row['uri'] !== null && $row['uri'] !== '' ? (string) $row['uri']
            : $base . '/users/' . $x->account['username'] . '/statuses/' . $id;
        $updated['uri'] = $cUri;
        if (in_array($updated['visibility'], ['public', 'unlisted'], true)) {
            \Fedijet\Fed\Deliver::toFollowers($x->c, \Fedijet\Fed\Activity::updateActivity($x->c, $updated), $user, $accountId);
        } elseif ($updated['visibility'] === 'direct') {
            foreach ($x->c->statuses()->mentionsFor($id) as $mention) {
                \Fedijet\Fed\Deliver::toActorInbox($x->c, \Fedijet\Fed\Activity::updateActivity($x->c, $updated), $user, $mention['account_id']);
            }
        }
        \Fedijet\Log\Log::info('status: edited', ['id' => $id, 'author' => $x->account['username']]);

        return Response::json($x->c->serializers()->status($updated, $accountId));
    }

    private static function domainBlocks(Ctx $x): Response
    {
        return Response::json($x->c->accounts()->domainBlocks($x->requireAccountId()));
    }

    private static function domainBlock(Ctx $x, Request $q, bool $block): Response
    {
        $accountId = $x->requireAccountId();
        $domain = strtolower(trim($q->str('domain')));
        if ($domain === '') {
            throw new ApiError(422, 'domain is required.');
        }
        $block
            ? $x->c->accounts()->domainBlock($accountId, $domain)
            : $x->c->accounts()->domainUnblock($accountId, $domain);

        return Response::json([]);
    }

    private static function followedTags(Ctx $x): Response
    {
        $accountId = $x->requireAccountId();
        $host = $x->domain['host'];

        return Response::json(array_map(
            static fn (string $tag): array => [
                'name' => $tag,
                'url' => "https://{$host}/tags/{$tag}",
                'history' => [],
                'following' => true,
            ],
            $x->c->statuses()->followedTags($accountId)
        ));
    }

    private static function tagFollow(Ctx $x, string $name, bool $follow): Response
    {
        $accountId = $x->requireAccountId();
        $tag = trim($name, '#');
        if ($tag === '') {
            throw new ApiError(422, 'Invalid tag name.');
        }
        $follow
            ? $x->c->statuses()->followTag($accountId, $tag)
            : $x->c->statuses()->unfollowTag($accountId, $tag);
        $host = $x->domain['host'];

        return Response::json([
            'name' => mb_strtolower($tag),
            'url' => "https://{$host}/tags/" . mb_strtolower($tag),
            'history' => [],
            'following' => $follow,
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    private static function featuredTagList(Ctx $x, int $accountId): array
    {
        $host = $x->domain['host'];

        return array_map(
            static fn (array $t): array => [
                'id' => (string) $t['id'],
                'name' => $t['tag'],
                'url' => "https://{$host}/@{$x->account['username']}/tagged/{$t['tag']}",
                'statuses_count' => $t['statuses_count'],
                'last_status_at' => null,
            ],
            $x->c->statuses()->featuredTagsOf($accountId)
        );
    }

    private static function featuredTags(Ctx $x, ?int $id): Response
    {
        $accountId = $x->requireAccountId();
        $targetId = $id ?? $accountId;
        $x->c->accounts()->find($targetId) ?? throw new ApiError(404, 'Record not found.');

        return Response::json(self::featuredTagList($x, $targetId));
    }

    private static function addFeaturedTag(Ctx $x, Request $q): Response
    {
        $accountId = $x->requireAccountId();
        $name = trim($q->str('name'), '#');
        if ($name === '') {
            throw new ApiError(422, 'name is required.');
        }
        $id = $x->c->statuses()->addFeaturedTag($accountId, $name);
        $host = $x->domain['host'];

        return Response::json([
            'id' => (string) $id,
            'name' => mb_strtolower($name),
            'url' => "https://{$host}/@{$x->account['username']}/tagged/" . mb_strtolower($name),
            'statuses_count' => 0,
            'last_status_at' => null,
        ]);
    }

    private static function removeFeaturedTag(Ctx $x, int $id): Response
    {
        $accountId = $x->requireAccountId();
        $x->c->statuses()->removeFeaturedTag($accountId, $id);

        return Response::json([]);
    }

    private static function listsIndex(Ctx $x, Request $q): Response
    {
        $accountId = $x->requireAccountId();
        $contains = $q->str('account_id');
        $rows = $x->c->lists()->forAccount($accountId, $contains !== '' ? (int) $contains : null);

        return Response::json(array_map(fn (array $r): array => $x->c->serializers()->list($r), $rows));
    }

    private static function listsCreate(Ctx $x, Request $q): Response
    {
        $accountId = $x->requireAccountId();
        $title = trim($q->str('title'));
        if ($title === '') {
            throw new ApiError(422, 'title is required.');
        }
        $policy = in_array($q->str('replies_policy'), ['followed', 'list', 'none'], true) ? $q->str('replies_policy') : 'list';
        $id = $x->c->lists()->create($accountId, $title, $policy);
        \Fedijet\Log\Log::info('list: created', ['id' => $id, 'title' => $title, 'owner' => $accountId]);

        return Response::json($x->c->serializers()->list(['id' => $id, 'title' => $title, 'replies_policy' => $policy]));
    }

    private static function listsShow(Ctx $x, int $id): Response
    {
        $accountId = $x->requireAccountId();
        $row = $x->c->lists()->find($id, $accountId) ?? throw new ApiError(404, 'Record not found.');

        return Response::json($x->c->serializers()->list($row));
    }

    private static function listsUpdate(Ctx $x, Request $q, int $id): Response
    {
        $accountId = $x->requireAccountId();
        $row = $x->c->lists()->find($id, $accountId) ?? throw new ApiError(404, 'Record not found.');
        $title = trim($q->str('title', (string) $row['title']));
        if ($title === '') {
            throw new ApiError(422, 'title is required.');
        }
        $x->c->lists()->rename($id, $accountId, $title);

        return Response::json($x->c->serializers()->list(['id' => $id, 'title' => $title, 'replies_policy' => $row['replies_policy']]));
    }

    private static function listsDelete(Ctx $x, int $id): Response
    {
        $accountId = $x->requireAccountId();
        $x->c->lists()->find($id, $accountId) ?? throw new ApiError(404, 'Record not found.');
        $x->c->lists()->delete($id, $accountId);

        return Response::json([]);
    }

    private static function listsAccounts(Ctx $x, Request $q, int $id): Response
    {
        $accountId = $x->requireAccountId();
        $x->c->lists()->find($id, $accountId) ?? throw new ApiError(404, 'Record not found.');
        $rows = $x->c->lists()->accounts($id, $q->str('max_id') ?: null, (int) $q->str('limit', '40'));

        return Response::json(array_map(
            fn (array $r): array => $x->c->serializers()->account($r, $accountId, $x->domain['host']),
            $rows
        ));
    }

    private static function listsAccountsAdd(Ctx $x, Request $q, int $id): Response
    {
        $accountId = $x->requireAccountId();
        $x->c->lists()->find($id, $accountId) ?? throw new ApiError(404, 'Record not found.');
        $ids = $q->input('account_ids') ?? [];
        if (!is_array($ids)) {
            throw new ApiError(422, 'account_ids must be an array.');
        }
        foreach ($ids as $memberId) {
            $member = $x->c->accounts()->find((int) $memberId);
            if ($member !== null && (int) $member['id'] !== $accountId) {
                $x->c->lists()->addAccount($id, (int) $member['id']);
            }
        }

        return Response::json([]);
    }

    private static function listsAccountsRemove(Ctx $x, Request $q, int $id): Response
    {
        $accountId = $x->requireAccountId();
        $x->c->lists()->find($id, $accountId) ?? throw new ApiError(404, 'Record not found.');
        $ids = $q->input('account_ids') ?? [];
        if (is_array($ids)) {
            foreach ($ids as $memberId) {
                $x->c->lists()->removeAccount($id, (int) $memberId);
            }
        }

        return Response::json([]);
    }

    private static function timelineList(Ctx $x, Request $q, int $id): Response
    {
        $accountId = $x->requireAccountId();
        $x->c->lists()->find($id, $accountId) ?? throw new ApiError(404, 'Record not found.');
        $rows = $x->c->lists()->timeline($id, $accountId, $q->str('max_id') ?: null, (int) $q->str('limit', '20'));

        return Response::json(array_map(fn (array $r): array => $x->c->serializers()->status($r, $accountId), $rows));
    }

    private static function customEmojis(Ctx $x): Response
    {
        $base = \Fedijet\Fed\Actor::baseUrl($x->c, $x->domain['id']);

        return Response::json($x->c->emojis()->all($base));
    }

    private static function instanceRules(Ctx $x): Response
    {
        $rules = [];
        $stored = $x->c->domains()->getSetting(null, 'instance.rules');
        if (is_array($stored)) {
            foreach (array_values($stored) as $i => $text) {
                if (is_string($text) && trim($text) !== '') {
                    $rules[] = ['id' => (string) ($i + 1), 'text' => trim($text)];
                }
            }
        }

        return Response::json($rules);
    }

    private static function instanceActivity(Ctx $x): Response
    {
        $db = $x->c->db();
        $out = [];
        $now = new \DateTimeImmutable('monday this week 00:00:00Z');
        for ($i = 11; $i >= 0; $i--) {
            $weekStart = $now->modify("-{$i} weeks");
            $weekEnd = $weekStart->modify('+1 week');
            $out[] = [
                'week_at' => $weekStart->format('Y-m-d\TH:i:s.000P'),
                'statuses' => (int) $db->queryOne(
                    'SELECT count(*) AS n FROM statuses WHERE created_at >= :s AND created_at < :e',
                    ['s' => $weekStart->format('Y-m-d\TH:i:sP'), 'e' => $weekEnd->format('Y-m-d\TH:i:sP')]
                )['n'],
                'logins' => (int) $db->queryOne(
                    'SELECT count(*) AS n FROM oauth_tokens WHERE created_at >= :s AND created_at < :e',
                    ['s' => $weekStart->format('Y-m-d\TH:i:sP'), 'e' => $weekEnd->format('Y-m-d\TH:i:sP')]
                )['n'],
                'registrations' => (int) $db->queryOne(
                    'SELECT count(*) AS n FROM users WHERE created_at >= :s AND created_at < :e',
                    ['s' => $weekStart->format('Y-m-d\TH:i:sP'), 'e' => $weekEnd->format('Y-m-d\TH:i:sP')]
                )['n'],
            ];
        }

        return Response::json($out);
    }

    private static function timelineTag(Ctx $x, Request $q, string $tag): Response
    {
        $accountId = $x->requireAccountId();
        $rows = $x->c->statuses()->byTag(
            $tag,
            $accountId,
            $q->str('max_id') ?: null,
            (int) $q->str('limit', '20')
        );

        return Response::json(array_map(fn (array $r): array => $x->c->serializers()->status($r, $accountId), $rows));
    }

    private static function report(Ctx $x, Request $q): Response
    {
        $accountId = $x->requireAccountId();
        $target = $x->c->accounts()->find((int) $q->str('account_id'))
            ?? throw new ApiError(404, 'Record not found.');
        if ((int) $target['id'] === $accountId) {
            throw new ApiError(422, 'You cannot report yourself.');
        }
        $statusId = null;
        if ($q->str('status_ids') !== '') {
            $statusId = (int) $q->str('status_ids');
        }
        $comment = mb_substr(trim($q->str('comment')), 0, 1000);
        \Fedijet\Log\Log::info('report: submitted', [
            'reporter' => $accountId,
            'target' => (int) $target['id'],
            'status' => $statusId,
            'comment' => $comment,
        ]);
        $x->c->db()->execute(
            'INSERT INTO reports (account_id, target_account_id, status_id, comment, forward, category)
             VALUES (:a, :t, :s, :c, :f, :cat)',
            [
                'a' => $accountId,
                't' => (int) $target['id'],
                's' => $statusId,
                'c' => $comment,
                'f' => filter_var($q->str('forward', ''), FILTER_VALIDATE_BOOL) && (bool) $target['is_remote'],
                'cat' => in_array($q->str('category'), ['spam', 'violation', 'legal', 'other'], true) ? $q->str('category') : 'other',
            ]
        );
        $id = (int) $x->c->db()->queryOne('SELECT max(id) FROM reports WHERE account_id = :a', ['a' => $accountId])['max'];

        return Response::json(['id' => (string) $id, 'action_taken' => false]);
    }

    private static function notifications(Ctx $x, Request $q): Response
    {
        $accountId = $x->requireAccountId();
        $rows = $x->c->notifications()->forAccount(
            $accountId,
            $q->str('max_id') ?: null,
            (int) $q->str('limit', '30')
        );
        $out = [];
        foreach ($rows as $row) {
            $status = null;
            if ($row['status_id'] !== null && in_array($row['type'], ['mention', 'favourite', 'reblog', 'status'], true)) {
                $status = $x->c->statuses()->find((int) $row['status_id']);
                if ($status === null) {
                    continue; // deleted status - skip the notification
                }
            }
            $out[] = $x->c->serializers()->notification($row, $accountId, $status);
        }

        $x->c->notifications()->markAllSeen($accountId);

        return Response::json($out);
    }

    /** GET /api/v2/notifications/unread_count */
    private static function notificationsUnreadCount(Ctx $x): Response
    {
        return Response::json(['count' => $x->c->notifications()->unreadCount($x->requireAccountId())]);
    }

    private static function notification(Ctx $x, int $id): Response
    {
        $accountId = $x->requireAccountId();
        $rows = $x->c->notifications()->forAccount($accountId, null, 200);
        foreach ($rows as $row) {
            if ((int) $row['id'] === $id) {
                $status = $row['status_id'] !== null ? $x->c->statuses()->find((int) $row['status_id']) : null;

                return Response::json($x->c->serializers()->notification($row, $accountId, $status));
            }
        }

        throw new ApiError(404, 'Record not found.');
    }

    private static function notificationsClear(Ctx $x): Response
    {
        $x->c->notifications()->clear($x->requireAccountId());

        return Response::json([]);
    }

    private static function notificationsDismiss(Ctx $x, int $id): Response
    {
        $x->c->notifications()->dismiss($x->requireAccountId(), $id);

        return Response::json([]);
    }

    private static function webPage(string $title, string $body, ?string $apLink = null): Response
    {
        $alt = $apLink === null ? '' : '<link rel="alternate" type="application/activity+json" href="' . htmlspecialchars($apLink, ENT_QUOTES, 'UTF-8') . '">';
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . $alt . '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title></head>'
            . '<body>' . $body . '</body></html>';

        return new Response(200, $html, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    private static function webStatus(Ctx $x, array $p): Response
    {
        $status = $x->c->statuses()->find((int) $p['id']);
        if ($status === null || $status['username'] !== $p['username']) {
            return new Response(404, '<!doctype html><meta charset="utf-8"><title>Not found</title><p>Record not found.</p>', ['Content-Type' => 'text/html; charset=utf-8']);
        }
        $text = (bool) ($status['content_is_html'] ?? false)
            ? strip_tags((string) $status['content'])
            : (string) $status['content'];
        $apUri = (string) ($status['uri'] ?? '');

        return self::webPage(
            '@' . $status['username'] . ': ' . mb_substr($text, 0, 60),
            '<article><header><strong>@' . htmlspecialchars($status['username'], ENT_QUOTES, 'UTF-8') . '</strong></header>'
            . '<p>' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</p></article>',
            $apUri !== '' ? $apUri : null
        );
    }

    private static function storeProfileImage(Ctx $x, int $accountId, string $tmpPath, string $column): void
    {
        $mime = mime_content_type($tmpPath) ?: 'application/octet-stream';
        if (!str_starts_with($mime, 'image/')) {
            throw new ApiError(422, 'Avatar and header must be images.');
        }
        $mediaId = $x->c->media()->upload(
            (int) $x->domain['id'],
            $accountId,
            $tmpPath,
            $column === 'avatar_url' ? 'avatar' : 'header',
            (string) $mime,
            null
        );
        $base = \Fedijet\Fed\Actor::baseUrl($x->c, (int) $x->domain['id']);
        $x->c->accounts()->setProfileMedia($accountId, $column, $base . '/media/' . $mediaId);
    }

    private static function statusMaxChars(Ctx $x): int
    {
        $max = $x->c->domains()->getSetting(null, 'status.max_chars', 500);

        return max(1, min((int) (is_numeric($max) ? $max : 500), 10000));
    }

    private static function pushSubscriptionStub(): Response
    {
        // Fedilab registers a push subscription on login; we accept it and
        // report an inactive Web Push endpoint (no push server in this phase).
        return Response::json([
            'id' => '1',
            'endpoint' => '',
            'alerts' => [],
            'server_key' => '',
            'policy' => 'none',
        ]);
    }

    private static function instanceV2(Ctx $x): Response
    {
        $base = \Fedijet\Fed\Actor::baseUrl($x->c, $x->domain['id']);
        $users = count($x->c->users()->all($x->domain['id']));

        return Response::json([
            'domain' => $x->domain['host'],
            'title' => $x->domain['host'],
            'version' => '4.0.0 (compatible; Fedijet 0.1)',
            'source_url' => 'https://github.com/aikencz/fedijet',
            'description' => 'Fedijet instance ' . $x->domain['host'],
            'usage' => ['users' => ['active_month' => $users]],
            'thumbnail' => ['url' => $base . '/media/default_header.png'],
            'languages' => ['en'],
            'configuration' => [
                'urls' => [],
                'accounts' => ['max_featured_tags' => 10],
                'statuses' => [
                    'max_characters' => self::statusMaxChars($x),
                    'max_media_attachments' => 4,
                    'characters_reserved_per_url' => 23,
                ],
            ],
            'registrations' => [
                'enabled' => false,
                'approval_required' => false,
            ],
            'contact' => ['email' => '', 'account' => null],
            'rules' => [],
        ]);
    }

    private static function preferences(): array
    {
        return [
            'posting:default:visibility' => 'public',
            'posting:default:sensitive' => false,
            'posting:default:language' => 'en',
            'reading:expand:media' => 'default',
            'reading:expand:spoilers' => false,
        ];
    }
}
