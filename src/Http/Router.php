<?php

declare(strict_types=1);

namespace Fedijet\Http;

/**
 * Minimal, fast router with {param} placeholders.
 * A route handler is any callable(mixed $ctx, Request, array $params): Response.
 * When "auth" is true the route requires an authenticated user; the decision
 * itself is made by the caller (App), which owns authentication.
 */
final class Router
{
    /** @var array<int, array{method: string, pattern: string, handler: callable, auth: bool}> */
    private array $routes = [];

    public function get(string $pattern, callable $handler, bool $auth = true): void
    {
        $this->add('GET', $pattern, $handler, $auth);
    }

    public function post(string $pattern, callable $handler, bool $auth = false): void
    {
        $this->add('POST', $pattern, $handler, $auth);
    }

    public function put(string $pattern, callable $handler, bool $auth = true): void
    {
        $this->add('PUT', $pattern, $handler, $auth);
    }

    public function patch(string $pattern, callable $handler, bool $auth = true): void
    {
        $this->add('PATCH', $pattern, $handler, $auth);
    }

    public function delete(string $pattern, callable $handler, bool $auth = true): void
    {
        $this->add('DELETE', $pattern, $handler, $auth);
    }

    private function add(string $method, string $pattern, callable $handler, bool $auth): void
    {
        $this->routes[] = ['method' => $method, 'pattern' => $pattern, 'handler' => $handler, 'auth' => $auth];
    }

    /**
     * @return array{handler: callable, params: array<string, string>, auth: bool}|null
     */
    /** Clients occasionally request paths with a trailing slash. */
    private function normalize(string $path): string
    {
        return $path === '/' ? '/' : rtrim($path, '/');
    }

    public function match(string $method, string $path): ?array
    {
        $path = $this->normalize($path);
        foreach ($this->routes as $route) {
            $regex = '#^' . preg_replace('/\{([a-zA-Z_]+)\}/', '(?P<$1>[^/]+)', $route['pattern']) . '$#';
            if (preg_match((string) $regex, $path, $m) !== 1) {
                continue;
            }
            if ($route['method'] !== $method) {
                continue;
            }
            /** @var array<string, string> $params */
            $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);

            return ['handler' => $route['handler'], 'params' => $params, 'auth' => $route['auth']];
        }

        return null;
    }

    public function pathExists(string $path): bool
    {
        $path = $this->normalize($path);
        foreach ($this->routes as $route) {
            $regex = '#^' . preg_replace('/\{([a-zA-Z_]+)\}/', '(?P<$1>[^/]+)', $route['pattern']) . '$#';
            if (preg_match((string) $regex, $path) === 1) {
                return true;
            }
        }

        return false;
    }
}
