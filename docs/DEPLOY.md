# Fedijet deployment

Fedilab (and other Mastodon clients) log in like this:

1. `POST /api/v1/apps` – client registration → returns `client_id`
2. `POST /oauth/token` (password grant) → returns bearer token
3. `GET /api/v1/accounts/verify_credentials` with the token

"Cannot retrieve client id" means step 1 failed. Check, in order:

```bash
curl -d "client_name=Fedilab&redirect_uris=fedilab://oauth2redirect&scopes=read write follow push" \
     https://YOUR-DOMAIN/api/v1/apps
```

- If you get **HTML or a 404 from the web server** (not Fedijet JSON): the web server is not
  routing `/api/...` to `public/index.php`. See the nginx/Apache config below.
- If you get `{"error":"Unknown domain."}`: your domain is not registered in Fedijet. Run
  `php bin/console domain:add YOUR-DOMAIN`. The active domain is selected by the `Host`
  header, so the domain must match exactly what clients connect to (no `www` mismatch,
  correct `Host` forwarding through any reverse proxy).
- If you get a **500 error**: check the PHP error log (missing `pdo_pgsql`, `mbstring` or
  `fileinfo` extension, wrong DB credentials in `config/config.php`, or migrations not
  applied – run `php bin/console migrate`).
- **HTTPS is required** for real deployments; Fedilab rejects plain HTTP for public
  instances unless you explicitly allow insecure connections in the app.

## nginx

```nginx
server {
    listen 443 ssl;
    server_name social.example.net;   # your Fedijet domain

    root /var/www/fedijet/public;
    index index.php;

    location / {
        try_files $uri /index.php?$query_string;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;   # adjust to your PHP-FPM
        fastcgi_param SCRIPT_FILENAME $realpath_root/index.php;
        fastcgi_param HTTPS on;
    }

    client_max_body_size 20m;
}
```

## Apache

Document root must be `public/`. `public/.htaccess` (in the repo) handles rewriting when
`mod_rewrite` is enabled:

```apache
<VirtualHost *:443>
    ServerName social.example.net
    DocumentRoot /var/www/fedijet/public
    <Directory /var/www/fedijet/public>
        AllowOverride All
    </Directory>
</VirtualHost>
```

## After login works

Users do not exist until an administrator creates them:

```bash
php bin/console user:add alice --domain=social.example.net --role=user
```

In Fedilab choose *login with account/password* (e-mail/password mode); Fedijet has no
browser-based OAuth screen in phase 1.
