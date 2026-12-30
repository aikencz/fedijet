<?php

declare(strict_types=1);

namespace Fedijet\Api;

final class ApiError extends \RuntimeException
{
    /**
     * @param array<string, mixed> $data extra fields for the JSON error body
     */
    public function __construct(public readonly int $status, string $message, public readonly array $data = [])
    {
        parent::__construct($message);
    }
}
