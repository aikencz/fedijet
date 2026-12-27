<?php

declare(strict_types=1);

namespace Fedijet;

/**
 * Request context for API handlers: the active domain, the authenticated user
 * and their account (both null for unauthenticated routes).
 */
final class Ctx
{
    public function __construct(
        public readonly Container $c,
        /** @var array{id: int, host: string, disabled: bool} */
        public array $domain,
        /** @var array{id: int, domain_id: int, username: string, email: ?string, role: string, disabled: bool}|null */
        public ?array $user,
        /** @var array<string, mixed>|null */
        public ?array $account,
    ) {
    }

    public function requireUser(): array
    {
        if ($this->user === null) {
            throw new Api\ApiError(401, 'The access token is invalid.');
        }

        return $this->user;
    }

    public function requireAccountId(): int
    {
        if ($this->account === null) {
            throw new Api\ApiError(401, 'The access token is invalid.');
        }

        return (int) $this->account['id'];
    }
}

