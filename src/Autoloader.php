<?php

declare(strict_types=1);

namespace Fedijet;

/**
 * Minimal PSR-4 autoloader for the Fedijet\ namespace (src/).
 */
final class Autoloader
{
    public static function register(): void
    {
        spl_autoload_register(static function (string $class): void {
            if (!str_starts_with($class, 'Fedijet\\')) {
                return;
            }
            $path = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen('Fedijet\\'))) . '.php';
            if (is_file($path)) {
                require $path;
            }
        });
    }
}
