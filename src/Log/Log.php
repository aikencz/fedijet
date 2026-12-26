<?php

declare(strict_types=1);

namespace Fedijet\Log;

use Fedijet\Container;

/**
 * File logger with levels, configured via global settings:
 *   log.level  - "error" | "warning" | "info" | "debug" (default "error")
 *   log.path   - log file path (default: sys_get_temp_dir()/fedijet.log)
 *
 * Never throws: logging must not break request handling.
 */
final class Log
{
    private const LEVELS = ['error' => 1, 'warning' => 2, 'info' => 3, 'debug' => 4];

    private static ?Container $container = null;
    /** @var array{level: int, path: string}|null */
    private static ?array $settings = null;

    public static function register(Container $container): void
    {
        self::$container = $container;
        self::$settings = null;
    }

    /** @param array<string, mixed> $context */
    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public static function warning(string $message, array $context = []): void
    {
        self::write('warning', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public static function debug(string $message, array $context = []): void
    {
        self::write('debug', $message, $context);
    }

    /** @param array<string, mixed> $context */
    private static function write(string $level, string $message, array $context): void
    {
        try {
            $settings = self::settings();
            if (self::LEVELS[$level] > $settings['level']) {
                return;
            }
            $line = sprintf(
                '[%s] %s: %s%s',
                (new \DateTimeImmutable('now'))->format('Y-m-d\\TH:i:s.vP'),
                strtoupper($level),
                $message,
                $context === [] ? '' : ' ' . json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            ) . PHP_EOL;
            @file_put_contents($settings['path'], $line, FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
            // Logging must never break the request.
        }
    }

    /** @return array{level: int, path: string} */
    private static function settings(): array
    {
        if (self::$settings !== null) {
            return self::$settings;
        }
        $level = 'error';
        $path = sys_get_temp_dir() . '/fedijet.log';
        if (self::$container !== null) {
            $configured = self::$container->domains()->getSetting(null, 'log.level');
            if (is_string($configured) && isset(self::LEVELS[strtolower($configured)])) {
                $level = strtolower($configured);
            }
            $configuredPath = self::$container->domains()->getSetting(null, 'log.path');
            if (is_string($configuredPath) && $configuredPath !== '') {
                $path = $configuredPath;
            }
        }
        self::$settings = ['level' => self::LEVELS[$level], 'path' => $path];

        return self::$settings;
    }
}
