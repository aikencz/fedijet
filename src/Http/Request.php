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

    /**
     * Minimal multipart/form-data parser for methods where the SAPI does
     * not populate $_POST/$_FILES (anything but POST).
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private static function parseMultipart(string $contentType, string $raw): array
    {
        if (!preg_match('/boundary=("[^"]+"|[^;]+)/i', $contentType, $m)) {
            return [[], []];
        }
        $boundary = '--' . trim($m[1], '"');
        $flat = [];
        $files = [];
        $segments = explode($boundary, $raw);
        array_shift($segments);
        array_pop($segments);
        foreach ($segments as $segment) {
            $segment = ltrim($segment, "\r\n");
            $split = strpos($segment, "\r\n\r\n");
            if ($split === false) {
                continue;
            }
            $head = substr($segment, 0, $split);
            $content = substr($segment, $split + 4);
            $content = substr($content, -2) === "\r\n" ? substr($content, 0, -2) : $content;
            if (preg_match('/name="([^"]*)"(?:;\s*filename="([^"]*)")?/', $head, $h) !== 1) {
                continue;
            }
            $name = $h[1];
            if (isset($h[2]) && $h[2] !== '') {
                $tmp = (string) tempnam(sys_get_temp_dir(), 'fedijet_upload_');
                if (file_put_contents($tmp, $content) !== false) {
                    $files[$name] = $tmp;
                }
            } else {
                $flat[$name] = $content;
            }
        }
        $body = [];
        parse_str(http_build_query($flat), $body);

        return [$body, $files];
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
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'));
        /** @var array<string, string> $query */
        $query = [];
        if (isset($uri['query'])) {
            parse_str($uri['query'], $query);
        }
        $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
        /** @var array<string, mixed> $body */
        $body = [];
        /** @var array<string, string> $extraFiles */
        $extraFiles = [];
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
            if (($method === 'POST' || $method === 'GET') && $_POST !== []) {
                $body = $_POST;
            } else {
                // PHP only parses multipart for POST; clients such as Fedilab
                // upload through PATCH, so parse the body ourselves.
                // The boundary is case-sensitive; pass the raw header.
                [$body, $parsedFiles] = self::parseMultipart((string) ($_SERVER['CONTENT_TYPE'] ?? ''), (string) file_get_contents('php://input'));
                $extraFiles = $parsedFiles;
            }
        }
        /** @var array<string, string> $files */
        $files = [];
        foreach ($_FILES as $key => $info) {
            if (is_array($info) && ($info['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $files[(string) $key] = (string) ($info['tmp_name'] ?? '');
            }
        }
        foreach ($extraFiles as $key => $tmp) {
            if (!isset($files[$key])) {
                $files[$key] = $tmp;
            }
        }

        return new self(
            $method,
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
