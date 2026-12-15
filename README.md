# ISPConfig 3 — Nginx Reverse Proxy Plugin (v2.0)

[![CI](https://github.com/MixasikM/ispconfig3-nginx-reverse-proxy/actions/workflows/ci.yml/badge.svg?branch=v2)](https://github.com/MixasikM/ispconfig3-nginx-reverse-proxy/actions/workflows/ci.yml)

**Documentation:** [Upgrade Guide (v1.x → v2.0)](UPGRADE.md) · [Changelog](CHANGELOG.md) · [License](LICENSE)

Event-driven ISPConfig 3 server plugin and templates to run **Nginx** in front of **Apache 2.4** as a reverse proxy on **Debian (11/12/13)** and **Ubuntu (22.04/24.04/26.04)** with **ISPConfig 3.2 / 3.3** and **PHP 8.0–8.4**.

> **Upstream Note:** Native support for *Apache behind an Nginx proxy* is planned on the ISPConfig 3.4 roadmap (issue `#6479`). This v2.0 release bridges ISPConfig 3.2/3.3 cleanly right now with an upstream-friendly plugin architecture.

## How It Works

- **Nginx** binds public ports `80` and `443` (optional per-site IPv4/IPv6), terminates TLS 1.2/1.3 & HTTP/2, handles ACME HTTP-01 challenges (`/.well-known/acme-challenge/`), performs HTTP→HTTPS and SEO redirects, serves/caches static assets, and proxies dynamic requests (and `/stats/`) to Apache over HTTP/1.1 keepalive (`127.0.0.1:82`).
- **Apache 2.4** runs exclusively on `127.0.0.1:82`, processes `.htaccess`, PHP-FPM/FCGI/CGI, and restores real visitor IPs (`mod_remoteip`) and `HTTPS=on` (`mod_setenvif`) without creating duplicate SSL vhosts or backend redirect loops.
- **Safe validation:** Every vhost change writes atomically, runs `nginx -t`, rolls back to the previous working config with a `.vhost.err` artifact if validation fails, and reloads Nginx only on success.

## Features (v2.0)

- Full **PHP 8.0–8.4** compatibility (`E_ALL` clean).
- Native **ISPConfig 3.2/3.3 `acme.sh`** support (`<doc_root>/ssl/<domain>-le.crt`), plus **Certbot** fallback (`/etc/letsencrypt/live/...`) and merged `.nginx.crt` chains for commercial SSL certificates.
- Respects ISPConfig **`rewrite_to_https`**, **`enable_http2`**, **`errordocs`**, all 6 **`seo_redirect`** modes + **`alias_seo_redirects`**, **`vhost`**, **`vhostsubdomain`**, **`vhostalias`**, **`alias`**, **`subdomain`**, and **`active = 'n'`**.
- Automatic Nginx version detection for HTTP/2 (`http2 on;` on Nginx ≥ 1.25.1, `listen ... http2` on older Nginx such as Debian 12's 1.22).
- Multi-tenant safe `edge-cache` (`proxy_cache_key` includes `$host`), WebSocket support (`proxy_http_version 1.1`), and proxied `/stats/` preserving Apache `.htpasswd_stats` authentication.

## Prerequisites

- Debian 11/12/13 or Ubuntu 22.04/24.04/26.04 with ISPConfig 3.2 or 3.3 configured in **Apache** mode.
- `nginx` installed (`apt install nginx`).
- Apache modules: `remoteip`, `headers`, `setenvif`, `rewrite`, `proxy_fcgi` (if using PHP-FPM).

## Installation (Debian / Ubuntu)

1. **Back up existing Apache & Nginx configs** before making changes:

   ```bash
   cp /etc/apache2/ports.conf /etc/apache2/ports.conf.bak
   ```

2. **Configure Apache backend on `127.0.0.1:82` with `mod_remoteip` and `HTTPS=on`:**

   ```bash
   cp etc/apache2/ports.conf /etc/apache2/ports.conf
   cp etc/apache2/conf-available/remoteip-reverse-proxy.conf /etc/apache2/conf-available/
   a2enmod remoteip headers setenvif
   a2enconf remoteip-reverse-proxy
   ```

   *(Note: ISPConfig's panel vhost on `:8080` and apps vhost on `:8081` keep their own `Listen` directives and remain unaffected.)*

3. **Install Nginx configuration snippets and `conf.d` files:**

   ```bash
   mkdir -p /etc/nginx/conf.d /var/cache/nginx/edge /var/cache/nginx/tmp
   chown -R www-data:www-data /var/cache/nginx

   cp etc/nginx/letsencrypt.conf /etc/nginx/
   cp etc/nginx/proxy_params.conf /etc/nginx/
   cp etc/nginx/ssl_settings.conf /etc/nginx/
   cp etc/nginx/static.conf /etc/nginx/

   cp etc/nginx/conf.d/proxy_cache.conf /etc/nginx/conf.d/
   cp etc/nginx/conf.d/restrictions.conf /etc/nginx/conf.d/
   cp etc/nginx/conf.d/upstreams.conf /etc/nginx/conf.d/
   ```

   Ensure `/etc/nginx/nginx.conf` includes `/etc/nginx/conf.d/*.conf;` and `/etc/nginx/sites-enabled/*;` inside `http {}` (standard on Debian/Ubuntu).

4. **Install ISPConfig custom templates and plugin:**

   ```bash
   mkdir -p /usr/local/ispconfig/server/conf-custom
   cp usr/local/ispconfig/server/conf-custom/nginx_reverse_proxy_plugin.vhost.conf.master /usr/local/ispconfig/server/conf-custom/
   cp usr/local/ispconfig/server/conf-custom/vhost.conf.master /usr/local/ispconfig/server/conf-custom/

   cp usr/local/ispconfig/server/plugins-available/nginx_reverse_proxy_plugin.inc.php /usr/local/ispconfig/server/plugins-available/
   ln -sfn /usr/local/ispconfig/server/plugins-available/nginx_reverse_proxy_plugin.inc.php /usr/local/ispconfig/server/plugins-enabled/nginx_reverse_proxy_plugin.inc.php
   ```

5. **Resync websites in ISPConfig & restart services:**

   - In the ISPConfig Web UI, go to **Tools → Resync → Websites** and run a resync (so existing sites switch Apache to `:82` and generate Nginx vhosts).
   - Wait for `/usr/local/ispconfig/server/server.sh` cron (or run it manually once) and verify:

   ```bash
   apache2ctl -t && systemctl restart apache2
   nginx -t && systemctl restart nginx
   ```

## Upgrading from v1.x

If you already run v1.x in production, follow the step-by-step migration checklist in [UPGRADE.md](UPGRADE.md) (covering `/etc/nginx/conf.d/restrictions.conf`, `rewrite_to_https`, opt-in HSTS, `acme.sh`, and `mod_remoteip`). Full release notes are in [CHANGELOG.md](CHANGELOG.md).

## Operational Notes

- **Static files vs `.htaccess`:** `etc/nginx/static.conf` serves existing static assets directly from disk (and caches dynamic fallbacks in `edge-cache` keyed by `$scheme$request_method$host$request_uri`). If a site relies on Apache `.htaccess` rules (such as password protection or `Require ip`) to restrict access to static files like `.jpg`/`.pdf`/`.css`, remove `include /etc/nginx/static.conf;` or override that path in `nginx_directives`.
- **HSTS:** Opt-in inside `/etc/nginx/ssl_settings.conf` (commented out by default so test/staging domains are not locked to HTTPS prematurely).
- **IPv6:** `listen [ipv6]:...` is emitted only when a site has `ipv6_address` configured in ISPConfig. If your Apache backend also listens on `[::1]:82`, uncomment `# Listen [::1]:82` in `/etc/apache2/ports.conf` and `# server [::1]:82;` in `/etc/nginx/conf.d/upstreams.conf`.
- **Custom `nginx_directives` in Apache mode & ISPConfig 3.3.3+:** When ISPConfig runs in Apache server mode, the default panel UI hides the `nginx_directives` textarea (you can still set `web_domain.nginx_directives` via the ISPConfig Remote API or DB). On ISPConfig 3.3.3+, note `/usr/local/ispconfig/security/nginx_directives.blacklist` enforces directive validation when saving sites.

## Testing & Development

Run the PHP unit/template test suite and Apache syntax verification locally:

```bash
find usr tests -type f -name '*.php' -print0 | xargs -0 -n1 php -l
php tests/run.php
bash tests/validate-apache.sh
```

Inside a disposable Nginx container (or CI), run:

```bash
CI=true HTTP2_MODE=modern bash tests/validate-nginx.sh
```

## License

Licensed under the [BSD 3-Clause License](LICENSE).

## Disclaimer

Provided as-is without warranty. Always test on staging and back up `/etc/nginx`, `/etc/apache2`, and `/usr/local/ispconfig/server/conf-custom` before deploying to production.
