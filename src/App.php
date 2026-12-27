<?php

declare(strict_types=1);

namespace Fedijet;

use Fedijet\Http\Request;
use Fedijet\Http\Response;
use Fedijet\Http\Router;

/**
 * Request context for API handlers: the active domain, the authenticated user
 * and their account (both null for unauthenticated routes).
 */
final class Ctx
{
    public function __construct(
        public readonly Container $c,
        /** @var array{id: int, host: string, disabled: bool} */
        public array $domain,
        /** @var array{id: int, domain_id: int, username: string, email: ?string, role: string, disabled: bool}|null */
        public ?array $user,
        /** @var array<string, mixed>|null */
        public ?array $account,
    ) {
    }

    public function requireUser(): array
    {
        if ($this->user === null) {
            throw new Api\ApiError(401, 'The access token is invalid.');
        }

        return $this->user;
    }

    public function requireAccountId(): int
    {
        if ($this->account === null) {
            throw new Api\ApiError(401, 'The access token is invalid.');
        }

        return (int) $this->account['id'];
    }
}

final class App
{
    private Router $router;

    public function __construct(private readonly Container $c)
    {
        $this->router = new Router();
        Api\V1::routes($this->router, $this->c);
        \Fedijet\Fed\Fed::routes($this->router);
    }

    private static ?string $currentHost = null;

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
                if ($req->path === '/' || $req->path === '') {
                    return Response::text('Fedijet. The web client will live here.', 200);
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

            return Response::json(['error' => $e->getMessage()], $e->status);
        } catch (\InvalidArgumentException $e) {
            \Fedijet\Log\Log::info('api: invalid argument', [
                'method' => $req->method,
                'path' => $req->path,
                'error' => $e->getMessage(),
            ]);

            return Response::json(['error' => $e->getMessage()], 422);
        }
    }
}
