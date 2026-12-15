#!/usr/bin/env bash
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
APACHE_BIN="${APACHE_BIN:-/usr/sbin/apache2}"
MOD_DIR="${APACHE_MOD_DIR:-/usr/lib/apache2/modules}"

if [[ ! -x "${APACHE_BIN}" ]]; then
    echo "Apache binary not found at ${APACHE_BIN}" >&2
    exit 1
fi

TMP_DIR="$(mktemp -d)"
trap 'rm -rf "${TMP_DIR}"' EXIT

WEB_ROOT="${TMP_DIR}/www"
VHOST_DIR="${TMP_DIR}/vhosts"
mkdir -p "${TMP_DIR}/run" "${TMP_DIR}/logs" "${WEB_ROOT}" "${VHOST_DIR}"

php "${REPO_ROOT}/tests/render-fixtures.php" \
    --apache-dir="${VHOST_DIR}" \
    --web-root="${WEB_ROOT}"

CONF_FILE="${TMP_DIR}/apache2.conf"

cat > "${CONF_FILE}" <<EOF
ServerRoot "${TMP_DIR}"
PidFile "${TMP_DIR}/run/apache2.pid"
ErrorLog "${TMP_DIR}/logs/error.log"
ServerName localhost
DefaultRuntimeDir "${TMP_DIR}/run"

LoadModule mpm_event_module ${MOD_DIR}/mod_mpm_event.so
LoadModule authz_core_module ${MOD_DIR}/mod_authz_core.so
LoadModule authz_host_module ${MOD_DIR}/mod_authz_host.so
LoadModule alias_module ${MOD_DIR}/mod_alias.so
LoadModule dir_module ${MOD_DIR}/mod_dir.so
LoadModule env_module ${MOD_DIR}/mod_env.so
LoadModule mime_module ${MOD_DIR}/mod_mime.so
LoadModule headers_module ${MOD_DIR}/mod_headers.so
LoadModule setenvif_module ${MOD_DIR}/mod_setenvif.so
LoadModule remoteip_module ${MOD_DIR}/mod_remoteip.so
LoadModule rewrite_module ${MOD_DIR}/mod_rewrite.so
LoadModule proxy_module ${MOD_DIR}/mod_proxy.so
LoadModule proxy_fcgi_module ${MOD_DIR}/mod_proxy_fcgi.so
LoadModule dav_module ${MOD_DIR}/mod_dav.so
LoadModule dav_fs_module ${MOD_DIR}/mod_dav_fs.so

Include "${REPO_ROOT}/etc/apache2/ports.conf"
Include "${REPO_ROOT}/etc/apache2/conf-available/remoteip-reverse-proxy.conf"
IncludeOptional "${VHOST_DIR}/*.vhost"
EOF

"${APACHE_BIN}" -t -f "${CONF_FILE}"
