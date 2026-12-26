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
        return gmdate('D, d M Y H:i:s') . ' UTC';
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
     * Verifies an incoming Signature header against the request values.
     * $keyFor receives the keyId and must return the actor's public key PEM
     * (fetching the actor is up to the caller) or null.
     *
     * @param callable(string): ?string $keyFor
     */
    public static function verifyHeader(
        string $signatureHeader,
        string $method,
        string $pathAndQuery,
        string $host,
        string $digest,
        string $date,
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

        $values = [
            'request-target' => strtolower($method) . ' ' . $pathAndQuery,
            'host' => $host,
            'date' => $date,
            'digest' => $digest,
        ];
        $lines = [];
        foreach (preg_split('/\s+/', strtolower($headerNames)) ?: [] as $name) {
            if ($name === '') {
                continue;
            }
            if ($name === '(request-target)') {
                $lines[] = '(request-target): ' . $values['request-target'];
            } elseif (isset($values[$name])) {
                $lines[] = $name . ': ' . $values[$name];
            } else {
                return false; // signed header we cannot reconstruct
            }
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
