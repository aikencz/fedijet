<?php

declare(strict_types=1);

namespace Fedijet;

/**
 * Container: minimal, lazy wiring for the API.
 * All repos and services share a single DB connection.
 */
final class Container
{
    /** @var array<class-string, object> */
    private array $services = [];

    public function __construct(public readonly Config $config)
    {
        \Fedijet\Log\Log::register($this);
    }

    public function db(): Db\Connection
    {
        return $this->get(Db\Connection::class, fn (): Db\Connection => new Db\Connection($this->config->db()));
    }

    public function tokenService(): Auth\TokenService
    {
        return $this->get(Auth\TokenService::class, fn (): Auth\TokenService => new Auth\TokenService($this->db()));
    }

    public function domains(): Repo\DomainRepo
    {
        return $this->get(Repo\DomainRepo::class, fn (): Repo\DomainRepo => new Repo\DomainRepo($this->db()));
    }

    public function users(): Repo\UserRepo
    {
        return $this->get(Repo\UserRepo::class, fn (): Repo\UserRepo => new Repo\UserRepo($this->db(), $this->tokenService()));
    }

    public function accounts(): Repo\AccountRepo
    {
        return $this->get(Repo\AccountRepo::class, fn (): Repo\AccountRepo => new Repo\AccountRepo($this->db()));
    }

    public function webSessions(): Repo\WebSessionRepo
    {
        return $this->get(Repo\WebSessionRepo::class, fn (): Repo\WebSessionRepo => new Repo\WebSessionRepo($this->db()));
    }

    public function passwordResets(): Repo\PasswordResetRepo
    {
        return $this->get(Repo\PasswordResetRepo::class, fn (): Repo\PasswordResetRepo => new Repo\PasswordResetRepo($this->db()));
    }

    public function statuses(): Repo\StatusRepo
    {
        return $this->get(Repo\StatusRepo::class, fn (): Repo\StatusRepo => new Repo\StatusRepo($this->db()));
    }

    public function notifications(): Repo\NotificationRepo
    {
        return $this->get(Repo\NotificationRepo::class, fn (): Repo\NotificationRepo => new Repo\NotificationRepo($this->db()));
    }

    public function lists(): Repo\ListRepo
    {
        return $this->get(Repo\ListRepo::class, fn (): Repo\ListRepo => new Repo\ListRepo($this->db()));
    }

    public function emojis(): Repo\EmojiRepo
    {
        return $this->get(Repo\EmojiRepo::class, fn (): Repo\EmojiRepo => new Repo\EmojiRepo($this->db()));
    }

    public function media(): Repo\MediaRepo
    {
        return $this->get(Repo\MediaRepo::class, fn (): Repo\MediaRepo => new Repo\MediaRepo($this->db()));
    }

    public function serializers(): Api\Serializers
    {
        return $this->get(Api\Serializers::class, fn (): Api\Serializers => new Api\Serializers($this->db(), $this->accounts(), $this->media(), $this->statuses(), $this->domains(), $this->emojis()));
    }

    /**
     * @param class-string $key
     */
    private function get(string $key, \Closure $factory): object
    {
        if (!isset($this->services[$key])) {
            $this->services[$key] = $factory();
        }

        return $this->services[$key];
    }
}
