#!/usr/bin/env bash
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
NGINX_BIN="${NGINX_BIN:-nginx}"
HTTP2_MODE="${HTTP2_MODE:-modern}"
INSTALL_ETC="${INSTALL_ETC:-0}"

if [[ "${INSTALL_ETC}" != "1" && "${CI:-}" != "true" ]]; then
    echo "Refusing to modify /etc/nginx outside CI unless INSTALL_ETC=1 is explicitly set." >&2
    exit 1
fi

if ! command -v "${NGINX_BIN}" >/dev/null 2>&1; then
    echo "Nginx binary '${NGINX_BIN}' not found" >&2
    exit 1
fi

TMP_DIR="$(mktemp -d)"
trap 'rm -rf "${TMP_DIR}"' EXIT

WEB_ROOT="${TMP_DIR}/www"
VHOST_DIR="${TMP_DIR}/vhosts"
mkdir -p "${WEB_ROOT}" "${VHOST_DIR}" \
    /etc/nginx/conf.d \
    /var/cache/nginx/edge \
    /var/cache/nginx/tmp \
    /usr/local/ispconfig/interface/acme/.well-known/acme-challenge \
    /usr/share/awstats/icon

rm -f /etc/nginx/conf.d/default.conf
cp "${REPO_ROOT}/etc/nginx/letsencrypt.conf" /etc/nginx/letsencrypt.conf
cp "${REPO_ROOT}/etc/nginx/proxy_params.conf" /etc/nginx/proxy_params.conf
cp "${REPO_ROOT}/etc/nginx/ssl_settings.conf" /etc/nginx/ssl_settings.conf
cp "${REPO_ROOT}/etc/nginx/static.conf" /etc/nginx/static.conf
cp "${REPO_ROOT}/etc/nginx/conf.d/proxy_cache.conf" /etc/nginx/conf.d/proxy_cache.conf
cp "${REPO_ROOT}/etc/nginx/conf.d/restrictions.conf" /etc/nginx/conf.d/restrictions.conf
cp "${REPO_ROOT}/etc/nginx/conf.d/upstreams.conf" /etc/nginx/conf.d/upstreams.conf

SSL_LEAF="${TMP_DIR}/leaf.crt"
SSL_CERT="${TMP_DIR}/test.crt"
SSL_KEY="${TMP_DIR}/test.key"

if command -v openssl >/dev/null 2>&1; then
    openssl req -x509 -nodes -newkey rsa:2048 \
        -keyout "${SSL_KEY}" \
        -out "${SSL_LEAF}" \
        -days 1 \
        -subj "/CN=https.example.com" >/dev/null 2>&1
    # Duplicate cert block so acme.sh fullchain detection (>=2 PEM blocks) matches
    cat "${SSL_LEAF}" "${SSL_LEAF}" > "${SSL_CERT}"
else
    echo "openssl is required to generate test TLS certificate" >&2
    exit 1
fi

php "${REPO_ROOT}/tests/render-fixtures.php" \
    --nginx-dir="${VHOST_DIR}" \
    --web-root="${WEB_ROOT}" \
    --ssl-cert="${SSL_CERT}" \
    --ssl-key="${SSL_KEY}" \
    --http2-mode="${HTTP2_MODE}"

NGINX_CONF="${TMP_DIR}/nginx.conf"
cat > "${NGINX_CONF}" <<EOF
worker_processes 1;
pid ${TMP_DIR}/nginx.pid;
error_log ${TMP_DIR}/error.log warn;

events {
    worker_connections 128;
}

http {
    include /etc/nginx/mime.types;
    default_type application/octet-stream;

    include /etc/nginx/conf.d/*.conf;
    include ${VHOST_DIR}/*.vhost;
}
EOF

"${NGINX_BIN}" -v
"${NGINX_BIN}" -t -c "${NGINX_CONF}"
