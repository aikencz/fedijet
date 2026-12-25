# Fedijet

Fedijet is a multi-domain communication server for the fediverse, written in PHP 8.3+.

## Features

- **PHP 8.3 – 8.6** (no framework, PSR-style components)
- **PostgreSQL 17 – 19** – all data, including media files, stored in the database
- **Multiple domains** – each user belongs to exactly one domain; each domain can have its own settings
- **No public registration** – users are created by an administrator (via CLI)
- **Roles**: `user`, `domain_admin`, `superadmin`
- **Mastodon-compatible REST API (v1)** – works with Fedilab and other Mastodon clients
- **Phase 1**: local-only messages (no federation yet); the architecture is prepared for
  ActivityPub and other transports in later phases

## Requirements

- PHP 8.3 or newer (tested on 8.4) with extensions `pdo_pgsql`, `mbstring`, `fileinfo`
- PostgreSQL 17 or newer (tested on 17)

## Installation

```bash
cp config/config.example.php config/config.php
# edit config/config.php – database credentials only; everything else lives in the DB
php bin/console migrate
php bin/console domain:add social.example.net
php bin/console user:add alice --domain=social.example.net --role=superadmin
```

## Configuration

`config/config.php` contains **only** the database connection parameters.
All runtime configuration is stored in the `config` table in the database
(globally or per-domain), managed with `php bin/console config:set` / `config:get`.

## Web server

Point the document root at `public/`. The `Host` header selects the active domain.
See [docs/DEPLOY.md](docs/DEPLOY.md) for nginx/Apache configuration and client
login troubleshooting.

## CLI administration

```bash
php bin/console help
```

Commands: `migrate`, `domain:add`, `domain:list`, `config:set`, `config:get`,
`user:add`, `user:list`, `user:role`, `user:passwd`, `user:disable`, `user:enable`,
`token:revoke`.
