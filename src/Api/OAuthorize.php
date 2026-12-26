<?php

declare(strict_types=1);

namespace Fedijet\Api;

use Fedijet\Ctx;
use Fedijet\Http\Request;
use Fedijet\Http\Response;

/**
 * OAuth 2.0 browser flow: GET /oauth/authorize shows a login form,
 * POST issues a one-time code and redirects back to the client.
 */
final class OAuthorize
{
    public static function routes(\Fedijet\Http\Router $r): void
    {
        $r->get('/oauth/authorize', fn (Ctx $x, Request $q): Response => self::form($x, $q, null), auth: false);
        $r->post('/oauth/authorize', fn (Ctx $x, Request $q): Response => self::submit($x, $q), auth: false);
    }

    /** @param array<string, string> $params */
    private static function page(string $title, string $body, int $status = 200): Response
    {
        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . htmlspecialchars($title) . '</title>'
            . '<style>body{font-family:system-ui,sans-serif;background:#191b22;color:#e6e6fa;display:flex;'
            . 'min-height:100vh;margin:0;align-items:center;justify-content:center}'
            . '.card{background:#282c37;border-radius:8px;padding:2rem;width:min(92vw,360px)}'
            . 'h1{font-size:1.2rem;margin:0 0 .2rem}p{color:#9baec8;margin:.2rem 0 1rem}'
            . 'input{width:100%;box-sizing:border-box;padding:.6rem;margin:.35rem 0;border:1px solid #606984;'
            . 'border-radius:4px;background:#191b22;color:#fff;font-size:1rem}'
            . 'button{width:100%;padding:.6rem;margin-top:.8rem;border:0;border-radius:4px;'
            . 'background:#5b6ee1;color:#fff;font-size:1rem}'
            . '.err{color:#ff7043;margin:.6rem 0 0}</style></head><body>'
            . '<div class="card">' . $body . '</div></body></html>';

        return new Response($status, $html, [
            'Content-Type' => 'text/html; charset=utf-8',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-store',
        ]);
    }

    private static function form(Ctx $x, Request $q, ?string $error): Response
    {
        $params = self::validate($x, $q);
        if (!$params['ok']) {
            return self::page('Authorization error', '<h1>Authorization error</h1><p class="err">'
                . htmlspecialchars((string) $params['error']) . '</p>', 400);
        }
        ['client_id' => $clientId, 'redirect_uri' => $redirectUri, 'scope' => $scope, 'state' => $state] = $params;

        $hidden = '';
        foreach ([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => $scope,
            'state' => $state,
        ] as $name => $value) {
            $hidden .= '<input type="hidden" name="' . $name . '" value="' . htmlspecialchars((string) $value) . '">';
        }
        $err = $error === null ? '' : '<p class="err">' . htmlspecialchars($error) . '</p>';
        $domain = htmlspecialchars($x->domain['host']);

        return self::page('Authorize', "<h1>{$domain}</h1><p>Sign in to authorize the application.</p>"
            . '<form method="post" action="/oauth/authorize">'
            . $hidden
            . '<input name="username" placeholder="Username" autocomplete="username" required autofocus>'
            . '<input name="password" type="password" placeholder="Password" autocomplete="current-password" required>'
            . $err
            . '<button type="submit">Sign in</button>'
            . '</form>');
    }

    private static function submit(Ctx $x, Request $q): Response
    {
        $params = self::validate($x, $q);
        if (!$params['ok']) {
            return self::page('Authorization error', '<h1>Authorization error</h1><p class="err">'
                . htmlspecialchars((string) $params['error']) . '</p>', 400);
        }

        $username = trim($q->str('username'));
        $user = $x->c->users()->authenticate($x->domain['id'], $username, $q->str('password'));
        if ($user === null) {
            return self::form($x, $q, 'Wrong username or password.');
        }

        $code = $x->c->tokenService()->issueCode(
            (int) $params['client_id'],
            $user['id'],
            (string) $params['redirect_uri'],
            (string) $params['scope']
        );

        $sep = str_contains((string) $params['redirect_uri'], '?') ? '&' : '?';
        $location = $params['redirect_uri'] . $sep . 'code=' . urlencode($code);
        if ($params['state'] !== '') {
            $location .= '&state=' . urlencode((string) $params['state']);
        }

        return new Response(302, '', ['Location' => $location, 'Cache-Control' => 'no-store']);
    }

    /** @return array{ok: bool, error?: string, client_id?: int, redirect_uri?: string, scope?: string, state?: string} */
    private static function validate(Ctx $x, Request $q): array
    {
        $clientId = (int) $q->str('client_id');
        if ($clientId < 1) {
            return ['ok' => false, 'error' => 'Missing client_id.'];
        }
        $app = $x->c->db()->queryOne('SELECT id, redirect_uri FROM oauth_apps WHERE id = :i', ['i' => $clientId]);
        if ($app === null) {
            return ['ok' => false, 'error' => 'Unknown client_id.'];
        }
        $redirectUri = $q->str('redirect_uri');
        if ($redirectUri === '' || ($app['redirect_uri'] !== '' && $redirectUri !== $app['redirect_uri'])) {
            return ['ok' => false, 'error' => 'redirect_uri does not match the registered application.'];
        }
        $scope = $q->str('scope') ?: $q->str('scopes') ?: 'read write follow';

        return [
            'ok' => true,
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'scope' => $scope,
            'state' => $q->str('state'),
        ];
    }
}
