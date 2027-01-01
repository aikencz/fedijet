<?php

declare(strict_types=1);

namespace Fedijet\Web;

use Fedijet\Api\ApiError;
use Fedijet\Api\V1;
use Fedijet\Container;
use Fedijet\Ctx;
use Fedijet\Http\Request;
use Fedijet\Http\Response;
use Fedijet\Http\Router;

/**
 * Session-based endpoints for the built-in web client. The API used by
 * external apps is untouched; these routes only serve the web UI.
 */
final class Web
{
    private const COOKIE = 'fedijet_session';

    public static function routes(Router $r, Container $c): void
    {
        $r->post('/web/login', fn (Ctx $x, Request $q): Response => self::login($x, $q), auth: false);
        $r->get('/web/timeline', fn (Ctx $x, Request $q): Response => self::timeline($x, $q), auth: false);
        $r->get('/web/profile/{username}', fn (Ctx $x, Request $q, array $p): Response => self::profilePage($x, $q, (string) $p['username']), auth: false);
        $r->get('/web/tags/{name}', fn (Ctx $x, Request $q, array $p): Response => self::tagPage($x, $q, (string) $p['name']), auth: false);
        $r->get('/web/thread/{id}', fn (Ctx $x, Request $q, array $p): Response => self::thread($x, $q, (int) $p['id']), auth: false);
        $r->post('/web/statuses/{id}/favourite', fn (Ctx $x, Request $q, array $p): Response => self::statusAction($x, $q, (int) $p['id'], 'favourite'), auth: false);
        $r->post('/web/statuses/{id}/unfavourite', fn (Ctx $x, Request $q, array $p): Response => self::statusAction($x, $q, (int) $p['id'], 'unfavourite'), auth: false);
        $r->post('/web/statuses/{id}/reblog', fn (Ctx $x, Request $q, array $p): Response => self::statusAction($x, $q, (int) $p['id'], 'reblog'), auth: false);
        $r->post('/web/statuses/{id}/unreblog', fn (Ctx $x, Request $q, array $p): Response => self::statusAction($x, $q, (int) $p['id'], 'unreblog'), auth: false);
        $r->delete('/web/statuses/{id}', fn (Ctx $x, Request $q, array $p): Response => self::deleteStatus($x, $q, (int) $p['id']), auth: false);
        $r->post('/web/password/forgot', fn (Ctx $x, Request $q): Response => self::forgotPassword($x, $q), auth: false);
        $r->get('/password-reset', fn (Ctx $x, Request $q): Response => self::passwordReset($x, $q), auth: false);
        $r->post('/web/logout', fn (Ctx $x, Request $q): Response => self::logout($x, $q), auth: false);
        $r->get('/web/session', fn (Ctx $x, Request $q): Response => self::session($x, $q), auth: false);
        $r->get('/web/settings', fn (Ctx $x, Request $q): Response => self::getSettings($x, $q), auth: false);
        $r->post('/web/settings', fn (Ctx $x, Request $q): Response => self::saveSettings($x, $q), auth: false);
        $r->post('/web/password', fn (Ctx $x, Request $q): Response => self::changePassword($x, $q), auth: false);
        $r->post('/web/avatar', fn (Ctx $x, Request $q): Response => self::uploadProfileImage($x, $q, 'avatar_url'), auth: false);
        $r->post('/web/header', fn (Ctx $x, Request $q): Response => self::uploadProfileImage($x, $q, 'header_url'), auth: false);
        $r->delete('/web/avatar', fn (Ctx $x, Request $q): Response => self::deleteProfileImage($x, $q, 'avatar_url'), auth: false);
        $r->delete('/web/header', fn (Ctx $x, Request $q): Response => self::deleteProfileImage($x, $q, 'header_url'), auth: false);
        $r->get('/web/admin/settings', fn (Ctx $x, Request $q): Response => Admin::settings($x, $q), auth: false);
        $r->post('/web/admin/settings', fn (Ctx $x, Request $q): Response => Admin::save($x, $q), auth: false);
        $r->get('/web/admin/domains', fn (Ctx $x, Request $q): Response => Admin::domains($x, $q), auth: false);
        $r->post('/web/admin/domains', fn (Ctx $x, Request $q): Response => Admin::addDomain($x, $q), auth: false);
        $r->post('/web/admin/domains/settings', fn (Ctx $x, Request $q): Response => Admin::saveDomain($x, $q), auth: false);
        $r->get('/web/admin/users', fn (Ctx $x, Request $q): Response => Admin::users($x, $q), auth: false);
        $r->post('/web/admin/users', fn (Ctx $x, Request $q): Response => Admin::addUser($x, $q), auth: false);
        $r->post('/web/admin/users/role', fn (Ctx $x, Request $q): Response => Admin::setUserRole($x, $q), auth: false);
        $r->post('/web/admin/users/disabled', fn (Ctx $x, Request $q): Response => Admin::setUserDisabled($x, $q), auth: false);
        $r->post('/web/admin/users/password', fn (Ctx $x, Request $q): Response => Admin::setUserPassword($x, $q), auth: false);
    }

    /** @return array{user: array<string, mixed>, account: array<string, mixed>, domain: array<string, mixed>}|null */
    public static function currentUser(Ctx $x, Request $q): ?array
    {
        $raw = $q->cookies()[self::COOKIE] ?? '';
        if ($raw === '' || !preg_match('/^[0-9a-f]{64}$/', $raw)) {
            return null;
        }
        $session = $x->c->webSessions()->findValid($raw);
        if ($session === null) {
            return null;
        }
        $user = $x->c->users()->findById((int) $session['user_id']);
        if ($user === null || (bool) $user['disabled']) {
            return null;
        }
        $account = $x->c->accounts()->findByUserId((int) $user['id']);
        $domain = $x->c->domains()->find((int) $session['domain_id']) ?? $x->domain;

        return ['user' => $user, 'account' => $account, 'domain' => $domain];
    }

    /** Blocks cross-site form posts (defense in depth with SameSite=Lax). */
    public static function assertSameOrigin(Ctx $x, Request $q): void
    {
        $fetchSite = $q->headers['sec-fetch-site'] ?? '';
        if ($fetchSite !== '' && $fetchSite !== 'same-origin' && $fetchSite !== 'none') {
            throw new ApiError(403, 'Cross-site requests are not allowed.');
        }
        $origin = $q->headers['origin'] ?? '';
        if ($origin === '') {
            return; // same-origin fetches may omit Origin
        }
        $originHost = strtolower((string) (parse_url($origin, PHP_URL_HOST) ?? ''));
        $originPort = parse_url($origin, PHP_URL_PORT);
        $originCompare = $originHost . ($originPort !== null && !in_array($originPort, [80, 443], true) ? ':' . $originPort : '');
        // Compare against the full Host header (port included); host()
        // strips the port, which would break non-standard-port setups.
        $requestHost = strtolower((string) ($q->headers['host'] ?? ''));
        if ($originCompare !== '' && $originCompare !== $requestHost) {
            throw new ApiError(403, 'Cross-site requests are not allowed.');
        }
    }

    private static function sessionCookie(Request $q, string $value, int $maxAge): string
    {
        $parts = [
            self::COOKIE . '=' . $value,
            'Path=/',
            'HttpOnly',
            'SameSite=Lax',
            'Max-Age=' . $maxAge,
        ];
        if ($q->isSecure()) {
            $parts[] = 'Secure';
        }

        return implode('; ', $parts);
    }

    /** @return array<string, mixed> */
    private static function profilePayload(array $domain, array $user, array $account): array
    {
        return [
            'username' => (string) $user['username'],
            'domain' => (string) $domain['host'],
            'role' => (string) $user['role'],
            'account_id' => (int) ($account['id'] ?? 0),
            'email' => (string) ($user['email'] ?? ''),
            'display_name' => (string) ($account['display_name'] ?? ''),
            'note' => (string) ($account['note'] ?? ''),
            'locked' => (bool) ($account['locked'] ?? false),
            'bot' => (bool) ($account['bot'] ?? false),
            'default_language' => (string) ($account['default_language'] ?? ''),
            'avatar' => (string) ($account['avatar_url'] ?? ''),
            'header' => (string) ($account['header_url'] ?? ''),
        ];
    }

    private static function login(Ctx $x, Request $q): Response
    {
        self::assertSameOrigin($x, $q);
        $username = ltrim(trim($q->str('username')), '@');
        $password = $q->str('password');
        // Accept "user", "user@domain" and "@user@domain"; the domain
        // part may point at any other locally-configured domain.
        $domain = $x->domain;
        if (str_contains($username, '@')) {
            [$username, $domainHost] = array_pad(explode('@', $username, 2), 2, '');
            $domain = $x->c->domains()->findByHost(strtolower($domainHost));
        }
        $user = $domain === null
            ? null
            : $x->c->users()->authenticate((int) $domain['id'], $username, $password);
        if ($user === null) {
            \Fedijet\Log\Log::info('web: login failed', [
                'username' => mb_substr($username, 0, 60),
                'domain' => $domain['host'] ?? (string) $q->str('username'),
            ]);

            throw new ApiError(401, 'Neplatné přihlašovací údaje.');
        }
        $session = $x->c->webSessions()->create((int) $user['id'], (int) $domain['id']);
        $account = $x->c->accounts()->findByUserId((int) $user['id']);

        return Response::json(self::profilePayload($domain, $user, $account ?? []), 200, [
            'Set-Cookie' => self::sessionCookie($q, $session['raw'], 30 * 24 * 3600),
        ]);
    }

    /** @return array{user: array<string, mixed>, account: array<string, mixed>, domain: array<string, mixed>} */
    private static function requireSession(Ctx $x, Request $q): array
    {
        $current = self::currentUser($x, $q);
        if ($current === null || $current['account'] === null) {
            throw new ApiError(401, 'Not signed in.');
        }

        return $current;
    }

    /** GET /web/timeline — the signed-in user's home timeline, newest first. */
    private static function timeline(Ctx $x, Request $q): Response
    {
        $current = self::requireSession($x, $q);
        $statuses = V1::timelineHomeFor(
            $x,
            $q->str('max_id') ?: null,
            null,
            (int) $q->str('limit', '20'),
            (int) $current['account']['id']
        );

        return Response::json(['statuses' => $statuses]);
    }

    /**
     * GET /web/profile/{username} — public profile of a local user with
     * their statuses. Anonymous visitors only see public posts; the signed-in
     * viewer sees everything they may see (own, followed private, mentions).
     */
    private static function profilePage(Ctx $x, Request $q, string $username): Response
    {
        $username = ltrim(trim($username), '@');
        $account = $x->c->db()->queryOne(
            'SELECT * FROM accounts
             WHERE is_remote = false AND user_id IS NOT NULL AND disabled = false
               AND domain_id = :d AND lower(username) = lower(:u)',
            ['d' => (int) $x->domain['id'], 'u' => $username]
        );
        if ($account === null) {
            throw new ApiError(404, 'Record not found.');
        }
        $current = self::currentUser($x, $q);
        $viewerId = $current !== null && $current['account'] !== null ? (int) $current['account']['id'] : 0;
        $rows = $x->c->statuses()->byAccount(
            (int) $account['id'],
            $viewerId,
            $q->str('max_id') ?: null,
            (int) $q->str('limit', '20'),
            $viewerId === 0 ? 'public' : ''
        );

        return Response::json([
            'account' => $x->c->serializers()->account($account, $viewerId, $x->domain['host']),
            'statuses' => array_map(fn (array $r): array => $x->c->serializers()->status($r, $viewerId), $rows),
        ]);
    }

    /**
     * GET /web/tags/{name} — public posts tagged with a hashtag, local and
     * remote ones this server knows about, newest first.
     */
    private static function tagPage(Ctx $x, Request $q, string $name): Response
    {
        // Path params arrive percent-encoded; tags may contain letters
        // outside ASCII (diacritics).
        $name = rawurldecode(ltrim(trim($name), '#'));
        if ($name === '' || preg_match('/^[\p{L}\p{N}_]{1,64}$/u', $name) !== 1) {
            throw new ApiError(404, 'Record not found.');
        }
        $current = self::currentUser($x, $q);
        $viewerId = $current !== null && $current['account'] !== null ? (int) $current['account']['id'] : null;
        $rows = $x->c->statuses()->byTag(
            $name,
            $viewerId,
            $q->str('max_id') ?: null,
            (int) $q->str('limit', '20')
        );

        return Response::json([
            'tag' => $name,
            'statuses' => array_map(fn (array $r): array => $x->c->serializers()->status($r, $viewerId ?? 0), $rows),
        ]);
    }

    /** GET /web/thread/{id} — one status with its conversation, top-down. */
    private static function thread(Ctx $x, Request $q, int $id): Response
    {
        $current = self::requireSession($x, $q);
        $accountId = (int) $current['account']['id'];
        $row = $x->c->statuses()->find($id) ?? throw new ApiError(404, 'Record not found.');
        // Boost wrappers open the boosted original's conversation.
        if ($row['reblog_of_id'] !== null) {
            $id = (int) $row['reblog_of_id'];
        }
        $context = V1::contextFor($x, $id, $accountId);
        $status = $x->c->serializers()->status(
            $x->c->statuses()->find($id) ?? throw new ApiError(404, 'Record not found.'),
            $accountId
        );

        return Response::json([
            'status' => $status,
            'ancestors' => $context['ancestors'],
            'descendants' => $context['descendants'],
        ]);
    }

    /** POST /web/statuses/{id}/favourite|unfavourite|reblog|unreblog */
    private static function statusAction(Ctx $x, Request $q, int $id, string $kind): Response
    {
        self::assertSameOrigin($x, $q);
        $current = self::requireSession($x, $q);
        $json = match ($kind) {
            'favourite' => V1::favouriteFor($x, $id, true, $current['user'], $current['account']),
            'unfavourite' => V1::favouriteFor($x, $id, false, $current['user'], $current['account']),
            'reblog' => V1::reblogFor($x, $id, true, $current['user'], $current['account']),
            'unreblog' => V1::reblogFor($x, $id, false, $current['user'], $current['account']),
        };

        return Response::json($json);
    }

    /**
     * DELETE /web/statuses/{id} — own posts for everyone; local posts for
     * superadmins and for domain admins on their own domain. Boost wrappers
     * resolve to the boosted original.
     */
    private static function deleteStatus(Ctx $x, Request $q, int $id): Response
    {
        self::assertSameOrigin($x, $q);
        $current = self::requireSession($x, $q);
        $row = $x->c->statuses()->find($id) ?? throw new ApiError(404, 'Record not found.');
        if ($row['reblog_of_id'] !== null) {
            $id = (int) $row['reblog_of_id'];
            $row = $x->c->statuses()->find($id) ?? throw new ApiError(404, 'Record not found.');
        }
        $author = $x->c->accounts()->find((int) $row['account_id']) ?? throw new ApiError(404, 'Record not found.');
        $viewerAccount = $current['account'];
        $role = (string) $current['user']['role'];
        $own = (int) $author['id'] === (int) $viewerAccount['id'];
        $authorLocal = !(bool) $author['is_remote'];
        $mayModerate = $authorLocal
            && ($role === 'superadmin'
                || ($role === 'domain_admin' && (int) $author['domain_id'] === (int) $current['user']['domain_id']));
        if (!$own && !$mayModerate) {
            throw new ApiError(403, 'Tento příspěvek nemůžete smazat.');
        }
        if ($own) {
            $signingUser = $current['user'];
        } else {
            // The server signs admin deletions with the local author's key.
            $signingUser = $x->c->users()->findById((int) $author['user_id']);
            if ($signingUser === null) {
                throw new ApiError(500, 'Local author not found.');
            }
        }
        \Fedijet\Log\Log::info('web: status deleted', [
            'id' => $id,
            'by' => (string) $current['user']['username'],
            'own' => $own,
        ]);

        return V1::deleteStatusFor($x, $id, $signingUser);
    }

    /** POST /web/password/forgot — e-mail a single-use login link. */
    private static function forgotPassword(Ctx $x, Request $q): Response
    {
        self::assertSameOrigin($x, $q);
        // Same handle formats as login: "user", "user@domain", "@user@domain".
        $username = ltrim(trim($q->str('username')), '@');
        $email = strtolower(trim($q->str('email')));
        if ($username !== '' && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            $domain = $x->domain;
            if (str_contains($username, '@')) {
                [$username, $domainHost] = array_pad(explode('@', $username, 2), 2, '');
                $domain = $x->c->domains()->findByHost(strtolower($domainHost));
            }
            if ($domain !== null) {
                // The address may be shared by several accounts; identify the
                // user by domain + username and confirm the address matches.
                $user = $x->c->db()->queryOne(
                    'SELECT * FROM users
                     WHERE domain_id = :d AND lower(username) = lower(:u)
                       AND lower(email) = :e AND disabled = false',
                    ['d' => (int) $domain['id'], 'u' => $username, 'e' => $email]
                );
                if ($user !== null) {
                    $days = self::globalSetting($x, 'web.password_reset_days');
                    $days = is_numeric($days) ? max(1, (int) $days) : 1;
                    $reset = $x->c->passwordResets()->create((int) $user['id'], $days * 24);
                    // Link to the user's own domain, not whichever host the
                    // form was submitted from.
                    $host = (string) ($domain['host'] ?? $q->host());
                    $scheme = $q->isSecure() ? 'https' : 'http';
                    $link = "{$scheme}://{$host}/password-reset?token={$reset['raw']}";
                    $body = "Dobrý den,\n\n"
                        . "Vyžádali jste si odkaz pro přihlášení k účtu {$user['username']} na {$host}.\n"
                        . "Odkaz je platný {$days} " . ($days === 1 ? 'den' : 'dní')
                        . " a lze ho použít jen jednou:\n\n"
                        . "{$link}\n\n"
                        . "Pokud jste si odkaz nevyžádal, můžete tento e-mail ignorovat.\n\nFedijet";
                    Mail::send($x->c, $email, 'Fedijet: odkaz pro přihlášení', $body, $host);
                    \Fedijet\Log\Log::info('web: password reset link issued', ['user_id' => (int) $user['id']]);
                }
            }
        }
        // Always the same answer — never reveal which addresses exist.
        return Response::json(['ok' => true]);
    }

    /** GET /password-reset?token=... — consume the link, sign in, redirect. */
    private static function passwordReset(Ctx $x, Request $q): Response
    {
        $token = (string) ($q->query('token') ?? '');
        $userId = preg_match('/^[0-9a-f]{64}$/', $token) === 1
            ? $x->c->passwordResets()->consume($token)
            : null;
        $user = $userId !== null ? $x->c->users()->findById($userId) : null;
        if ($user === null || (bool) $user['disabled']) {
            \Fedijet\Log\Log::info('web: password reset link invalid or expired');

            return new Response(302, '', ['Location' => '/?reset=invalid']);
        }
        $session = $x->c->webSessions()->create((int) $user['id'], (int) $user['domain_id']);
        \Fedijet\Log\Log::info('web: password reset link used', ['user_id' => (int) $user['id']]);

        return new Response(302, '', [
            'Location' => '/',
            'Set-Cookie' => self::sessionCookie($q, $session['raw'], 30 * 24 * 3600),
        ]);
    }

    private static function globalSetting(Ctx $x, string $key): mixed
    {
        $row = $x->c->db()->queryOne(
            'SELECT value FROM config WHERE domain_id = 0 AND key = :k',
            ['k' => $key]
        );
        if ($row === null) {
            return null;
        }

        return json_decode((string) $row['value'], true);
    }

    private static function logout(Ctx $x, Request $q): Response
    {
        self::assertSameOrigin($x, $q);
        $raw = $q->cookies()[self::COOKIE] ?? '';
        if ($raw !== '') {
            $x->c->webSessions()->delete($raw);
        }

        return Response::json(['ok' => true], 200, [
            'Set-Cookie' => self::sessionCookie($q, '', 0),
        ]);
    }

    private static function session(Ctx $x, Request $q): Response
    {
        $current = self::currentUser($x, $q);
        if ($current === null) {
            throw new ApiError(401, 'Not signed in.');
        }

        return Response::json(self::profilePayload($current['domain'], $current['user'], $current['account']));
    }

    private static function getSettings(Ctx $x, Request $q): Response
    {
        $current = self::currentUser($x, $q);
        if ($current === null) {
            throw new ApiError(401, 'Not signed in.');
        }

        return Response::json(self::profilePayload($current['domain'], $current['user'], $current['account']));
    }

    private static function saveSettings(Ctx $x, Request $q): Response
    {
        self::assertSameOrigin($x, $q);
        $current = self::currentUser($x, $q);
        if ($current === null) {
            throw new ApiError(401, 'Not signed in.');
        }
        $displayName = trim($q->str('display_name'));
        $note = trim($q->str('note'));
        if ($displayName === '') {
            $displayName = (string) $current['user']['username'];
        }
        // Missing fields keep their current value (partial saves).
        $bool = static function (Request $q, string $key, bool $current): bool {
            $raw = $q->str($key);

            return $raw === '' ? $current : ($raw === 'true' || $raw === '1');
        };
        $x->c->accounts()->update(
            (int) $current['account']['id'],
            $displayName,
            $note,
            $bool($q, 'locked', (bool) ($current['account']['locked'] ?? false)),
            $bool($q, 'bot', (bool) ($current['account']['bot'] ?? false))
        );
        if ($q->input('email') !== null) {
            self::saveEmail($x, $q, $current);
        }
        if ($q->input('default_language') !== null) {
            try {
                $x->c->accounts()->setDefaultLanguage(
                    (int) $current['account']['id'],
                    strtolower(trim($q->str('default_language')))
                );
            } catch (\InvalidArgumentException $e) {
                throw new ApiError(422, 'Výchozí jazyk musí být ISO kód, například „cs“ nebo „en-US“.');
            }
        }
        $account = $x->c->accounts()->findByUserId((int) $current['user']['id']);
        $user = $x->c->users()->findById((int) $current['user']['id']) ?? $current['user'];

        return Response::json(self::profilePayload($current['domain'], $user, $account ?? []));
    }

    /**
     * Domains whose typos are common; a close match triggers a confirmation.
     * @var array<int, string>
     */
    private const POPULAR_EMAIL_DOMAINS = [
        'gmail.com', 'google.com', 'googlemail.com', 'outlook.com', 'hotmail.com',
        'live.com', 'msn.com', 'yahoo.com', 'icloud.com', 'me.com', 'proton.me',
        'protonmail.com', 'seznam.cz', 'email.cz', 'centrum.cz', 'volny.cz',
        'post.cz', 'hotmail.cz', 'gmail.cz',
    ];

    /**
     * Validates and stores the account e-mail. Throws 422 with a confirm
     * payload when the domain looks like a typo the user must acknowledge.
     */
    private static function saveEmail(Ctx $x, Request $q, array $current): void
    {
        $email = strtolower(trim($q->str('email')));
        $confirmed = $q->str('email_confirmed') === 'true' || $q->str('email_confirmed') === '1';
        if ($email === '') {
            $x->c->users()->setEmail((int) $current['user']['id'], null);

            return;
        }
        if (mb_strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ApiError(422, 'E-mailová adresa nemá platný formát.');
        }
        $domain = substr(strrchr($email, '@') ?: '', 1);
        if ($domain === '') {
            throw new ApiError(422, 'E-mailová adresa nemá platný formát.');
        }
        if (function_exists('idn_to_ascii') && idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII) === false) {
            throw new ApiError(422, 'Doména e-mailové adresy není platná.');
        }
        $suspicion = self::typoSuspicion($domain);
        if ($suspicion !== null && !$confirmed) {
            throw new ApiError(422, 'Doména „' . $suspicion['typed'] . '“ vypadá jako překlep'
                . ' — mysleli jste „' . $suspicion['suggestion'] . '“?', [
                'confirm' => ['typed' => $suspicion['typed'], 'suggestion' => $suspicion['suggestion']],
            ]);
        }
        if (!checkdnsrr($domain, 'MX') && !checkdnsrr($domain, 'A') && !checkdnsrr($domain, 'AAAA')) {
            throw new ApiError(422, 'Doména „' . $domain . '“ neexistuje (nemá žádný DNS záznam).');
        }
        $x->c->users()->setEmail((int) $current['user']['id'], $email);
        if ($email !== strtolower((string) ($current['user']['email'] ?? ''))) {
            \Fedijet\Log\Log::info('web: e-mail updated', ['user_id' => (int) $current['user']['id']]);
        }
    }

    /**
     * Returns the suspicion details when the typed domain is likely a
     * misspelling of a popular domain, including the .cy/.cz mix-up.
     * @return array{typed: string, suggestion: string}|null
     */
    private static function typoSuspicion(string $domain): ?array
    {
        if (str_ends_with($domain, '.cy')) {
            $cz = substr($domain, 0, -3) . '.cz';

            return ['typed' => $domain, 'suggestion' => $cz];
        }
        $ascii = function_exists('idn_to_ascii')
            ? (string) idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII)
            : $domain;
        foreach (self::POPULAR_EMAIL_DOMAINS as $popular) {
            if ($domain === $popular) {
                continue;
            }
            $distance = levenshtein((string) $ascii, $popular);
            // One typo for short domains, two for long ones.
            $limit = strlen($popular) >= 9 ? 2 : 1;
            if ($distance >= 1 && $distance <= $limit) {
                return ['typed' => $domain, 'suggestion' => $popular];
            }
        }

        return null;
    }

    private static function uploadProfileImage(Ctx $x, Request $q, string $column): Response
    {
        self::assertSameOrigin($x, $q);
        $current = self::currentUser($x, $q);
        if ($current === null) {
            throw new ApiError(401, 'Not signed in.');
        }
        $tmp = (string) ($q->files['file'] ?? '');
        if ($tmp === '' || !is_file($tmp)) {
            throw new ApiError(422, 'Vyberte obrázek.');
        }
        $mime = mime_content_type($tmp) ?: 'application/octet-stream';
        if (!str_starts_with($mime, 'image/')) {
            throw new ApiError(422, 'Avatar i úvodní obrázek musí být obrázek.');
        }
        $mediaId = $x->c->media()->upload(
            (int) $current['domain']['id'],
            (int) $current['account']['id'],
            $tmp,
            $column === 'avatar_url' ? 'avatar' : 'header',
            (string) $mime,
            null
        );
        $base = \Fedijet\Fed\Actor::baseUrl($x->c, (int) $current['domain']['id']);
        $url = $base . '/media/' . $mediaId;
        $x->c->accounts()->setProfileMedia((int) $current['account']['id'], $column, $url);
        \Fedijet\Log\Log::info('web: profile image updated', [
            'user_id' => (int) $current['user']['id'],
            'kind' => $column,
        ]);

        return Response::json(['url' => $url]);
    }

    private static function deleteProfileImage(Ctx $x, Request $q, string $column): Response
    {
        self::assertSameOrigin($x, $q);
        $current = self::currentUser($x, $q);
        if ($current === null) {
            throw new ApiError(401, 'Not signed in.');
        }
        $x->c->accounts()->setProfileMedia((int) $current['account']['id'], $column, null);
        \Fedijet\Log\Log::info('web: profile image removed', [
            'user_id' => (int) $current['user']['id'],
            'kind' => $column,
        ]);

        return Response::json(['url' => null]);
    }

    private static function changePassword(Ctx $x, Request $q): Response
    {
        self::assertSameOrigin($x, $q);
        $current = self::currentUser($x, $q);
        if ($current === null) {
            throw new ApiError(401, 'Not signed in.');
        }
        $user = $x->c->users()->authenticate((int) $x->domain['id'], (string) $current['user']['username'], $q->str('current'));
        if ($user === null) {
            throw new ApiError(422, 'Současné heslo není správné.');
        }
        $next = $q->str('next');
        if ($next !== $q->str('next_confirm')) {
            throw new ApiError(422, 'Nová hesla se neshodují.');
        }
        if ($next === $q->str('current')) {
            throw new ApiError(422, 'Nové heslo se musí lišit od současného.');
        }
        try {
            $x->c->users()->setPassword((int) $current['user']['id'], $next);
        } catch (\InvalidArgumentException $e) {
            throw new ApiError(422, 'Heslo musí mít alespoň 8 znaků.');
        }
        // Sign out everywhere else; this session stays valid.
        $raw = $q->cookies()[self::COOKIE] ?? '';
        if ($raw !== '') {
            $x->c->webSessions()->deleteOthers((int) $current['user']['id'], $raw);
        }
        \Fedijet\Log\Log::info('web: password changed', ['user_id' => (int) $current['user']['id']]);

        return Response::json(['ok' => true]);
    }
}
