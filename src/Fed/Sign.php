<?php

declare(strict_types=1);

namespace Fedijet\Fed;

/**
 * HTTP Signatures (draft-cavage-http-signatures-12), rsa-sha256,
 * as used by ActivityPub implementations.
 */
final class Sign
{
    public static function digest(string $body): string
    {
        return 'SHA-256=' . base64_encode(hash('sha256', $body, true));
    }

    public static function date(): string
    {
        // RFC 2616 IMF-fixdate requires the literal "GMT" zone, not "UTC".
        return gmdate('D, d M Y H:i:s') . ' GMT';
    }

    /**
     * Builds a Signature header for an outgoing request.
     */
    public static function signatureHeader(
        string $privatePem,
        string $keyId,
        string $method,
        string $pathAndQuery,
        string $host,
        string $digest,
        string $date,
    ): string {
        $headers = '(request-target) host date digest';
        $signing = strtolower("(request-target): " . strtolower($method) . " {$pathAndQuery}\n")
            . "host: {$host}\ndate: {$date}\ndigest: {$digest}";
        $signature = Keys::sign($privatePem, $signing);

        return sprintf(
            'keyId="%s",algorithm="rsa-sha256",headers="%s",signature="%s"',
            $keyId,
            $headers,
            $signature
        );
    }

    /**
     * Signed GET headers for fetching from authorized-fetch instances.
     * @return array<string, string>
     */
    public static function signedGetHeaders(string $privatePem, string $keyId, string $url): array
    {
        $parts = parse_url($url);
        $host = (string) ($parts['host'] ?? '');
        $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $date = self::date();
        $accept = 'application/activity+json, application/ld+json';
        $signing = "(request-target): get {$path}\nhost: {$host}\ndate: {$date}\naccept: {$accept}";
        $signature = Keys::sign($privatePem, $signing);

        return [
            'Host' => $host,
            'Date' => $date,
            'Accept' => $accept,
            'Signature' => sprintf(
                'keyId="%s",algorithm="rsa-sha256",headers="(request-target) host date accept",signature="%s"',
                $keyId,
                $signature
            ),
        ];
    }

    /**
     * Verifies an incoming Signature header against the request values.
     * $keyFor receives the keyId and must return the actor's public key PEM
     * (fetching the actor is up to the caller) or null.
     *
     * @param callable(string): ?string $keyFor
     */
    /**
     * @param array<string, string> $requestHeaders all received request headers
     *      (lowercased names); any signed header is reconstructed from them
     * @param callable(string): ?string $keyFor
     */
    public static function verifyHeader(
        string $signatureHeader,
        string $method,
        string $pathAndQuery,
        array $requestHeaders,
        callable $keyFor,
    ): bool {
        $params = [];
        foreach (explode(',', $signatureHeader) as $part) {
            if (preg_match('/^\s*([a-zA-Z0-9_-]+)="([^"]*)"\s*$/', $part, $m)) {
                $params[$m[1]] = $m[2];
            }
        }
        $keyId = $params['keyId'] ?? '';
        $signature = $params['signature'] ?? '';
        $headerNames = $params['headers'] ?? 'date';
        if ($keyId === '' || $signature === '') {
            \Fedijet\Log\Log::debug('sign: missing keyId or signature in header', ['params' => array_keys($params)]);

            return false;
        }

        $headers = array_change_key_case($requestHeaders, CASE_LOWER);
        $headers['(request-target)'] = strtolower($method) . ' ' . $pathAndQuery;
        $lines = [];
        foreach (preg_split('/\s+/', strtolower($headerNames)) ?: [] as $name) {
            if ($name === '') {
                continue;
            }
            if (!array_key_exists($name, $headers)) {
                \Fedijet\Log\Log::debug('sign: signed header not received', [
                    'header' => $name,
                    'signed' => $headerNames,
                    'received' => array_keys($headers),
                ]);

                return false;
            }
            $lines[] = ($name === '(request-target)' ? '(request-target)' : $name) . ': ' . $headers[$name];
        }
        $public = $keyFor($keyId);
        if ($public === null || $public === '') {
            \Fedijet\Log\Log::debug('sign: no public key for keyId', ['keyId' => $keyId]);

            return false;
        }
        $ok = Keys::verify($public, implode("\n", $lines), $signature);
        if (!$ok) {
            \Fedijet\Log\Log::debug('sign: openssl verify failed', [
                'keyId' => $keyId,
                'signing_string' => implode(' | ', $lines),
                'signed_headers' => $headerNames,
            ]);
        }

        return $ok;
    }
}
