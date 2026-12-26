<?php

declare(strict_types=1);

namespace Fedijet;

final class Config
{
    /** @param array<string, mixed> $data */
    public function __construct(private readonly array $data)
    {
    }

    public static function load(string $file): self
    {
        if (!is_file($file)) {
            throw new \RuntimeException("Config file not found: {$file}. Copy config/config.example.php to config/config.php.");
        }
        /** @var array<string, mixed> $data */
        $data = require $file;
        if (!is_array($data) || !isset($data['db']) || !is_array($data['db'])) {
            throw new \RuntimeException('Config file must return an array with a "db" section.');
        }

        return new self($data);
    }

    /** @return array<string, mixed> */
    public function db(): array
    {
        /** @var array<string, mixed> */
        return $this->data['db'];
    }
}
