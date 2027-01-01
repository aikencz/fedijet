<?php

declare(strict_types=1);

namespace Fedijet;

use Fedijet\Http\Request;
use Fedijet\Http\Response;
use Fedijet\Http\Router;


final class App
{
    private Router $router;

    public function __construct(private readonly Container $c)
    {
        $this->router = new Router();
        Api\V1::routes($this->router, $this->c);
        \Fedijet\Fed\Fed::routes($this->router);
        Web\Web::routes($this->router, $this->c);
    }

    private static ?string $currentHost = null;

    /**
     * GET requests for browser navigation (not API/AP/static paths) get the
     * web client shell; the app then handles routing client-side.
     */
    private static function isWebRequest(Request $req): bool
    {
        if ($req->method !== 'GET' && $req->method !== 'HEAD') {
            return false;
        }
        $reserved = ['/api/', '/oauth/', '/users/', '/inbox', '/.well-known/', '/nodeinfo',
            '/media/', '/emoji/', '/admin', '/web/', '/keys'];
        foreach ($reserved as $prefix) {
            if ($req->path === rtrim($prefix, '/') || str_starts_with($req->path, $prefix)) {
                return false;
            }
        }

        return true;
    }

    private static function spaShell(): Response
    {
        $file = dirname(__DIR__) . '/public/app/index.html';
        $html = @file_get_contents($file);
        if ($html === false) {
            return Response::text('Web client is not installed.', 404);
        }
        // Browsers may keep statically-served assets in heuristic caches;
        // point the shell at a fresh URL whenever the files change.
        foreach (['web.css', 'web.js'] as $asset) {
            $assetFile = dirname(__DIR__) . '/public/app/assets/' . $asset;
            $version = (string) (@filemtime($assetFile) ?: '1');
            $html = str_replace("/app/assets/{$asset}", "/app/assets/{$asset}?v={$version}", $html);
        }

        return new Response(200, $html, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            'Content-Security-Policy' => "default-src 'self'; img-src 'self' data: https:; "
                . "style-src 'self'; script-src 'self'; connect-src 'self'; "
                . "frame-ancestors 'none'; base-uri 'none'; form-action 'self'",
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'X-Frame-Options' => 'DENY',
        ]);
    }

    /** The request's host, for serializers that need absolute URLs. */
    public static function currentHost(): ?string
    {
        return self::$currentHost;
    }

    public function run(Request $req): Response
    {
        try {
            if (PHP_VERSION_ID < 80300) {
                throw new Api\ApiError(500, 'Fedijet requires PHP 8.3 or newer.');
            }

            $match = $this->router->match($req->method, $req->path);
            if ($match === null) {
                if ($this->router->pathExists($req->path)) {
                    throw new Api\ApiError(405, 'Method not allowed.');
                }
                if (self::isWebRequest($req)) {
                    return self::spaShell();
                }

                throw new Api\ApiError(404, 'Record not found.');
            }

            $domain = null;
            $host = $req->host();
            self::$currentHost = $host;
            if ($host !== '') {
                $domain = $this->c->domains()->findByHost($host);
                if ($domain === null) {
                    // Development setups may serve several domains through one
                    // host (http.base_url per domain); match those too.
                    foreach ($this->c->domains()->all() as $candidate) {
                        $base = $this->c->domains()->getSetting($candidate['id'], 'http.base_url');
                        if (is_string($base) && strtolower((string) (parse_url($base, PHP_URL_HOST) ?? '')) === $host) {
                            $domain = $candidate;
                            break;
                        }
                    }
                }
                if ($domain === null) {
                    $defaultHost = $this->c->domains()->getSetting(null, 'domain.default');
                    if (is_string($defaultHost)) {
                        $domain = $this->c->domains()->findByHost($defaultHost);
                    }
                }
            }
            if ($domain === null) {
                $domain = $this->c->domains()->findByHost((string) $this->c->domains()->getSetting(null, 'domain.default'));
            }
            if ($domain === null) {
                throw new Api\ApiError(404, 'Unknown domain.');
            }

            $user = null;
            $account = null;
            $token = $req->bearerToken();
            if ($token !== null) {
                $verified = $this->c->tokenService()->verify($token);
                if ($verified !== null) {
                    $user = $this->c->users()->findById($verified['user_id']);
                    $account = $user === null ? null : $this->c->accounts()->findByUserId($user['id']);
                }
            }

            $ctx = new Ctx($this->c, $domain, $user, $account);
            if ($match['auth'] && $user === null) {
                throw new Api\ApiError(401, 'This method requires an authenticated user.');
            }

            return ($match['handler'])($ctx, $req, $match['params']);
        } catch (Api\ApiError $e) {
            \Fedijet\Log\Log::info('api: error response', [
                'method' => $req->method,
                'path' => $req->path,
                'status' => $e->status,
                'error' => $e->getMessage(),
            ]);

            return Response::json(['error' => $e->getMessage()] + $e->data, $e->status);
        } catch (\InvalidArgumentException $e) {
            \Fedijet\Log\Log::info('api: invalid argument', [
                'method' => $req->method,
                'path' => $req->path,
                'error' => $e->getMessage(),
            ]);

            return Response::json(['error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            // Unexpected failures (missing migration, DB outage...) must be
            // diagnosable from the log and must not leak internals to clients.
            \Fedijet\Log\Log::error('http: unhandled error', [
                'method' => $req->method,
                'path' => $req->path,
                'error' => $e->getMessage(),
                'at' => basename($e->getFile()) . ':' . $e->getLine(),
            ]);

            return Response::json(['error' => 'Na serveru došlo k chybě. Zkuste to později.'], 500);
        }
    }
}
