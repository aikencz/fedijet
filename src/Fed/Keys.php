<?php

declare(strict_types=1);

namespace Fedijet\Fed;

final class Keys
{
    /** @return array{0: string, 1: string} public PEM, private PEM */
    public static function generate(): array
    {
        $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($res, $private);
        $details = openssl_pkey_get_details($res);

        return [$details['key'], $private];
    }

    public static function sign(string $privatePem, string $data): string
    {
        openssl_sign($data, $sig, $privatePem, OPENSSL_ALGO_SHA256);

        return base64_encode($sig);
    }

    public static function verify(string $publicPem, string $data, string $signatureB64): bool
    {
        $sig = base64_decode($signatureB64, true);
        if ($sig === false) {
            return false;
        }

        return openssl_verify($data, $sig, $publicPem, OPENSSL_ALGO_SHA256) === 1;
    }
}
