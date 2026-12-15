# Upgrading from v1.x to v2.0

Follow this checklist when upgrading an existing v1.x installation to **v2.0**.

## Breaking / Behavioral Changes to Review First

1. **`restrictions.conf` moved into `/etc/nginx/conf.d/`:**
   - v1.x included `/etc/nginx/restrictions.conf` inside every `server {}` block (which prevented overriding `client_max_body_size` per site).
   - v2.0 moves it to `/etc/nginx/conf.d/restrictions.conf` (`http {}` context) with `60s` timeouts instead of `2s`/`4s`.
   - **Action:** Copy the new `/etc/nginx/conf.d/restrictions.conf` and delete `/etc/nginx/restrictions.conf` **after** updating the template and resyncing websites.
2. **`rewrite_to_https` is now respected:**
   - v1.x forced HTTP→HTTPS redirects for every SSL site regardless of the ISPConfig UI checkbox.
   - v2.0 only redirects port 80 → 443 when **Rewrite HTTP to HTTPS** (`rewrite_to_https = 'y'`) is enabled in ISPConfig.
3. **HSTS is opt-in:**
   - `Strict-Transport-Security` is now commented out by default in `/etc/nginx/ssl_settings.conf`. Uncomment it if you previously relied on global HSTS.
4. **Apache `:444` removed & `mod_remoteip` added:**
   - v2.0 `vhost.conf.master` removes the unused `:444` SSL vhost, disables Apache-side `rewrite_to_https` (fixing the infinite redirect loop), uses `<VirtualHost *:82>` (fixing dedicated-IP sites), and relies on `/etc/apache2/conf-available/remoteip-reverse-proxy.conf` for real client IPs and `HTTPS=on`.
5. **Let's Encrypt (`acme.sh` + Certbot):**
   - v2.0 reads `<doc_root>/ssl/<domain>-le.crt` directly for `acme.sh` (ISPConfig 3.2/3.3 default) and keeps a safe fallback to `/etc/letsencrypt/live/<domain>/fullchain.pem` for Certbot installations.

## Step-by-Step Upgrade

1. Back up current configs:
   ```bash
   tar czf /root/nrp-v1-backup.tgz /etc/nginx /etc/apache2/ports.conf /usr/local/ispconfig/server/conf-custom /usr/local/ispconfig/server/plugins-available/nginx_reverse_proxy_plugin.inc.php
   ```
2. Update Apache configs and enable required modules:
   ```bash
   cp etc/apache2/ports.conf /etc/apache2/ports.conf
   cp etc/apache2/conf-available/remoteip-reverse-proxy.conf /etc/apache2/conf-available/
   a2enmod remoteip headers setenvif
   a2enconf remoteip-reverse-proxy
   ```
3. Update Nginx configs (keep old `/etc/nginx/restrictions.conf` temporarily until resync finishes so existing `.vhost` files remain valid during transition):
   ```bash
   mkdir -p /var/cache/nginx/edge /var/cache/nginx/tmp
   chown -R www-data:www-data /var/cache/nginx

   cp etc/nginx/letsencrypt.conf /etc/nginx/
   cp etc/nginx/proxy_params.conf /etc/nginx/
   cp etc/nginx/ssl_settings.conf /etc/nginx/
   cp etc/nginx/static.conf /etc/nginx/
   cp etc/nginx/conf.d/proxy_cache.conf /etc/nginx/conf.d/
   cp etc/nginx/conf.d/upstreams.conf /etc/nginx/conf.d/
   ```
4. Update ISPConfig templates and plugin:
   ```bash
   cp usr/local/ispconfig/server/conf-custom/nginx_reverse_proxy_plugin.vhost.conf.master /usr/local/ispconfig/server/conf-custom/
   cp usr/local/ispconfig/server/conf-custom/vhost.conf.master /usr/local/ispconfig/server/conf-custom/
   cp usr/local/ispconfig/server/plugins-available/nginx_reverse_proxy_plugin.inc.php /usr/local/ispconfig/server/plugins-available/
   ```
5. In ISPConfig Web UI, run **Tools → Resync → Websites** and wait for `/usr/local/ispconfig/server/server.sh` to finish rewriting all vhosts.
6. Now move `restrictions.conf` to `conf.d/` (if you copy `conf.d/restrictions.conf` while `/etc/nginx/restrictions.conf` is no longer included by any vhost):
   ```bash
   rm -f /etc/nginx/restrictions.conf
   cp etc/nginx/conf.d/restrictions.conf /etc/nginx/conf.d/
   ```
7. Validate and reload both services:
   ```bash
   apache2ctl -t && systemctl reload apache2
   nginx -t && systemctl reload nginx
   ```
