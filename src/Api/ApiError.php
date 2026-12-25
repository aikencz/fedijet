<?php

declare(strict_types=1);

namespace Fedijet\Api;

final class ApiError extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}
