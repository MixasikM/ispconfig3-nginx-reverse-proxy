# Changelog

## v2.0.0

### Fixed
- **PHP 8.0–8.4 compatibility:** Initialized all variables and array keys, fixed `count()` `TypeError` on `false`/`null` DB results, removed `escapeshellcmd()` misuse on filesystem paths, and fixed `str_replace()` deprecation on `null`.
- **Let's Encrypt (`acme.sh` & Certbot):** Fixed fatal undefined `create_relative_link()` call when `website_symlinks_rel = 'y'`; added direct support for ISPConfig 3.2/3.3 `acme.sh` fullchain `-le.crt` files while preserving safe Certbot fallback; fixed `ln -s` without `-f`.
- **Custom SSL intermediate chains:** Fixed `update()` using raw `.crt` instead of merged `.nginx.crt` (`.crt` + `.bundle`).
- **HTTP→HTTPS & SEO redirects:** Respected ISPConfig `rewrite_to_https`, separated `$ssl_enabled` from `$http_to_https`, moved HTTP redirect into `location /` using `$host` instead of `$server_name` (fixing alias redirects and ACME HTTP-01 validation), implemented all 6 `seo_redirect` modes + `alias_seo_redirects` with `/.well-known/acme-challenge/` exclusion.
- **Apache backend redirect loop & missing directives:** Updated `vhost.conf.master` to ISPConfig 3.2/3.3 Apache 2.4 (`*:82`), removed unused `:444` SSL vhosts and backend `rewrite_to_https` (eliminating `ERR_TOO_MANY_REDIRECTS`), and stopped skipping `apache_directives`.
- **Cache poisoning & `/stats/` bypass:** Added `$host` to `proxy_cache_key` in `proxy_cache.conf`; replaced hardcoded `client1/web1/.htpasswd_stats` and regex-bypassable `location /stats/` with `location ^~ /stats/` proxied to Apache.
- **Nginx lifecycle & safety:** Fixed `delete()` typo (`==` → `=`) and `$data['old']['parent_domain_id']` lookup, fixed `client_delete()` client-to-group query (`sys_group`), added `vhostalias` support, prevented duplicate reloads, enforced `active = 'n'` on insert, and added atomic write + `nginx -t` validation + `.vhost.err` rollback.
- **Modern Nginx & TLS configs:** Auto-detected `http2 on;` (Nginx ≥ 1.25.1) vs `listen ... http2`, made IPv6 `listen` conditional on `ipv6_address`, removed missing `dhparams.pem` / `TLSv1` / `TLSv1.1` / `3DES` / `ssl_stapling` from `ssl_settings.conf`, enabled WebSocket `proxy_http_version 1.1` + upstream `keepalive`, expanded `static.conf` MIME extensions (`webp`, `avif`, `woff`, `woff2`), moved `restrictions.conf` to `conf.d/`, and added Apache `remoteip-reverse-proxy.conf`.

### Added
- `LICENSE` (BSD-3-Clause), `.gitignore`, `UPGRADE.md`, `CHANGELOG.md`, and rewritten Debian/Ubuntu `README.md`.
- Automated PHP unit/template test suite (`tests/run.php`), Apache 2.4 config validator (`tests/validate-apache.sh`), Nginx config validator (`tests/validate-nginx.sh`), and GitHub Actions CI workflow (`.github/workflows/ci.yml`).
