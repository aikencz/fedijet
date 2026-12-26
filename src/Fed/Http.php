<?php

declare(strict_types=1);

namespace Fedijet\Fed;

use Fedijet\Container;

/**
 * Minimal HTTP client for federation traffic (curl based, short timeouts).
 */
final class Http
{
    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, contentType: string}
     */
    public static function send(string $method, string $url, array $headers = [], string $body = ''): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => self::headerLines($headers),
        ]);
        if ($body !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $res = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);

        return ['status' => $status, 'body' => is_string($res) ? $res : '', 'contentType' => $contentType];
    }

    /** @param array<string, string> $headers @return array<int, string> */
    private static function headerLines(array $headers): array
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        return $lines;
    }

    /**
     * Development/testing helper: maps a real host to another base URL
     * (global config "fed.host_map", e.g. {"remote.example":"http://127.0.0.1:8100"}).
     */
    public static function baseUrlForHost(Container $c, string $host): string
    {
        $host = strtolower($host);
        $map = $c->domains()->getSetting(null, 'fed.host_map');
        if (is_array($map) && isset($map[$host]) && is_string($map[$host])) {
            return rtrim($map[$host], '/');
        }

        return 'https://' . $host;
    }
}
