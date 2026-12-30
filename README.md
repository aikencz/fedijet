# Fedijet

Fedijet is a multi-domain communication server for the fediverse, written in PHP 8.3+.

## Features

- **PHP 8.3 – 8.6** (no framework, PSR-style components)
- **PostgreSQL 17 – 19** – all data, including media files, stored in the database
- **Multiple domains** – each user belongs to exactly one domain; each domain can have its own settings
- **No public registration** – users are created by an administrator (via CLI)
- **Roles**: `user`, `domain_admin`, `superadmin`
- **Mastodon-compatible REST API (v1)** – works with Fedilab and other Mastodon clients
- **ActivityPub federation** – webfinger, actors, signed inbox delivery,
  follow handshake, federated posts, boosts, likes and deletes
- Phase 1 local-only behavior is now superseded by federation; transports stay
  pluggable for additional protocols later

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

## Federation (ActivityPub)

Each registered domain acts as a fediverse server. Endpoints:
`/.well-known/webfinger`, `/.well-known/nodeinfo`, `/nodeinfo/2.0`,
`/users/{name}` (actor), `/users/{name}/outbox`, `/users/{name}/inbox`,
shared `/inbox`. Users get an RSA keypair automatically (or run
`php bin/console keys:generate` for pre-existing users).

Federation requires **HTTPS with a valid certificate** in production – remote
servers fetch actors and verify HTTP signatures over public URLs. Client
sign-in still goes through the Mastodon API.

Settings: `http.base_url` (per domain) overrides the public base URL used in
actor/instance URLs (useful behind proxies); `fed.host_map` (global, JSON)
maps hosts to alternate base URLs – development only.

## Logging

Global settings `log.level` (`error` | `warning` | `info` | `debug`,
default `error`) and `log.path` (default: system temp dir) control file
logging. Federation logs every inbox activity (reception, signature
verification, processing result), webfinger/actor fetches, delivery
attempts with remote HTTP responses, and API error responses.

```bash
php bin/console config:set log.level '"debug"'
php bin/console config:set log.path '"/var/log/fedijet.log"'
```

The log directory must be writable by the PHP-FPM user. Log writes never
break request handling.

## Status length limit

The global setting `status.max_chars` (default 500) caps status length;
clients read it from the instance metadata (`configuration.statuses.
max_characters`):

```bash
php bin/console config:set status.max_chars '5000'
```

## Web client

Each configured domain serves a small web client at its web root (`/`).
Phase 1 covers signing in and out, changing the password and editing the
signed-in account's profile settings.

- The client is a dependency-free single-page app (`public/app/`) served
  entirely from this server; assets never load from third parties
  (enforced by a strict Content-Security-Policy).
- Web sessions use an HttpOnly, SameSite=Lax cookie (`fedijet_session`,
  30 days); only a SHA-256 hash of the session token is stored
  (migration 017). Changing the password signs out all other sessions.
- State-changing web endpoints verify the request origin (CSRF defense
  in depth alongside SameSite=Lax).
- Dark theme is the default; a light theme is included and the theme is
  switchable client-side. Themes are token sets in
  `public/app/assets/web.css`, so adding another theme is one block of CSS.
- The Fedilab API is untouched; profile changes made in the web client
  are immediately visible through the API.
- Profile settings also cover the avatar, the profile header image and
  the default post language (BCP 47, e.g. "cs" or "en-US"). Images are
  stored in the media table and served from /media/{id}; the account
  serializer and the ActivityPub actor document pick them up
  automatically (icon/image in the Person document).

## Administration (web)

The web client shows an administration section based on the signed-in
user's role:

- superadmin: global server settings plus the visited domain's settings
- domain_admin: only the settings of their own domain
- user: no administration (hidden, endpoints answer 403)

Settings live in the DB config (config table) and take effect
immediately. Editable keys with validation: instance.description,
instance.privacy_policy, instance.terms, instance.rules, status.max_chars,
media.proxy_cache_ttl_hours, media.proxy_cache_max_mb, domain.default,
fed.host_map (global) and http.base_url (per domain). All changes are
logged (`admin: setting saved` with the acting user).

## Media proxy cache limits

Remote attachments are proxied through this instance and cached in the
database. Two global settings control the cache:

```bash
# how long a cached copy is considered fresh, in hours (default 720 = 30 days;
# 0 disables expiry)
php bin/console config:set media.proxy_cache_ttl_hours '720'

# maximum total size of cached remote media, in MB (default 512; 0 disables
# the limit). The oldest cached entries are evicted first and simply
# refetch on the next view.
php bin/console config:set media.proxy_cache_max_mb '512'
```

## Scheduled statuses

Statuses posted with `scheduled_at` are stored in `scheduled_statuses`
and published by a console command:

```bash
php bin/console schedule:publish
```

Run it from a systemd timer (see `deploy/fedijet-schedule.service` and
`deploy/fedijet-schedule.timer`):

```bash
cp deploy/fedijet-schedule.* /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now fedijet-schedule.timer
```

Adjust `WorkingDirectory` and the PHP binary path in the service file
for your installation.

## CLI administration

```bash
php bin/console help
```

Commands: `migrate`, `domain:add`, `domain:list`, `config:set`, `config:get`,
`user:add`, `user:list`, `user:role`, `user:passwd`, `user:disable`, `user:enable`,
`token:revoke`.
