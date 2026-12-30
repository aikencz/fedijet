<?php

declare(strict_types=1);

namespace Fedijet\Http;

final class Request
{
    /** @var array<string, string> */
    public readonly array $headers;

    /** @var array<string, string> */
    public readonly array $query;

    /** @param array<string, string> $query @param array<string, mixed> $body @param array<string, string> $headers lowercase keys */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        array $query,
        public readonly array $body,
        array $headers,
        /** @var array<string, string> */
        public readonly array $files,
    ) {
        $this->headers = $headers;
        $this->query = $query;
    }

    /** @return array<string, string> */
    private static function normalizeHeaders(array $server): array
    {
        $headers = [];
        foreach ($server as $key => $value) {
            if (str_starts_with((string) $key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr((string) $key, 5)));
                $headers[$name] = (string) $value;
            }
        }
        // The SAPI exposes these without the HTTP_ prefix; keep them for
        // HTTP signature verification (servers may sign content-type).
        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $key => $name) {
            if (isset($server[$key]) && !isset($headers[$name])) {
                $headers[$name] = (string) $server[$key];
            }
        }

        return $headers;
    }

    public static function fromGlobals(): self
    {
        $uri = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'));
        /** @var array<string, string> $query */
        $query = [];
        if (isset($uri['query'])) {
            parse_str($uri['query'], $query);
        }
        $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
        /** @var array<string, mixed> $body */
        $body = [];
        if ($contentType !== '' && str_contains($contentType, 'application/json')) {
            $raw = file_get_contents('php://input');
            $decoded = json_decode((string) $raw, true);
            if (is_array($decoded)) {
                $body = $decoded;
            }
        } elseif (str_contains($contentType, 'application/x-www-form-urlencoded')) {
            parse_str((string) file_get_contents('php://input'), $parsed);
            $body = $parsed;
        } elseif (str_contains($contentType, 'multipart/form-data')) {
            $body = $_POST;
        }
        /** @var array<string, string> $files */
        $files = [];
        foreach ($_FILES as $key => $info) {
            if (is_array($info) && ($info['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $files[(string) $key] = (string) ($info['tmp_name'] ?? '');
            }
        }

        return new self(
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            (string) ($uri['path'] ?? '/'),
            $query,
            $body,
            self::normalizeHeaders($_SERVER),
            $files,
        );
    }

    public function host(): string
    {
        $host = $this->headers['host'] ?? '';

        return strtolower(preg_replace('/:\d+$/', '', $host) ?? '');
    }

    public function bearerToken(): ?string
    {
        $header = $this->headers['authorization'] ?? '';
        if (preg_match('/^Bearer\s+(\S+)$/i', $header, $m)) {
            return $m[1];
        }

        return null;
    }

    /** @return array<string, string> */
    public function cookies(): array
    {
        $raw = $this->headers['cookie'] ?? '';
        $cookies = [];
        foreach (explode(';', $raw) as $pair) {
            $pair = trim($pair);
            if ($pair === '' || !str_contains($pair, '=')) {
                continue;
            }
            [$name, $value] = explode('=', $pair, 2);
            $name = urldecode(trim($name));
            if ($name !== '') {
                $cookies[$name] = urldecode(trim($value));
            }
        }

        return $cookies;
    }

    public function isSecure(): bool
    {
        return ($this->headers['x-forwarded-proto'] ?? '') === 'https';
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $default;
    }

    public function str(string $key, string $default = ''): string
    {
        $v = $this->body[$key] ?? $this->query[$key] ?? null;

        return is_scalar($v) ? (string) $v : $default;
    }
}
