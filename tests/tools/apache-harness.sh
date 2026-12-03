#!/usr/bin/env bash
# Starts Apache 2.4 + PHP-FPM serving this project twice, so HTTP tests exercise the real .htaccess rules:
#   http://127.0.0.1:$PORT/            → document-root deployment
#   http://127.0.0.1:$PORT/shop/nested/ → nested sub-directory deployment (Alias)
#
# Usage: tests/tools/apache-harness.sh start|stop
# Env: HTTPD_BIN, HTTPD_MODULES, PHP_FPM_BIN, PORT (default 18090), FPM_PORT (default 19000), RUN_DIR
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
PORT="${PORT:-18090}"
FPM_PORT="${FPM_PORT:-19000}"
RUN_DIR="${RUN_DIR:-${TMPDIR:-/tmp}/mf-apache}"
HTTPD_BIN="${HTTPD_BIN:-$(command -v httpd || command -v apache2)}"
HTTPD_MODULES="${HTTPD_MODULES:-/usr/lib/apache2/modules}"
PHP_FPM_BIN="${PHP_FPM_BIN:-$(command -v php-fpm || true)}"
WEB_USER="${WEB_USER:-nobody}"
WEB_GROUP="${WEB_GROUP:-$(id -gn "$WEB_USER" 2>/dev/null || echo nogroup)}"
PHP_TZ="${PHP_TZ:-UTC}"
# Extra php-fpm -d flags, e.g. "-d opcache.enable=1 -d opcache.validate_timestamps=0" (worst-case production OPcache)
PHP_FPM_EXTRA="${PHP_FPM_EXTRA:-}"   # php.ini date.timezone for FPM workers (the app forces UTC internally)

case "${1:-start}" in
  stop)
    [ -f "$RUN_DIR/httpd.pid" ] && kill "$(cat "$RUN_DIR/httpd.pid")" 2>/dev/null || true
    [ -f "$RUN_DIR/fpm.pid" ] && kill "$(cat "$RUN_DIR/fpm.pid")" 2>/dev/null || true
    exit 0 ;;
esac

mkdir -p "$RUN_DIR"
# PHP-FPM pool runs as the current user so the app can write uploads/private files in the checkout.
cat > "$RUN_DIR/php-fpm.conf" <<EOF
[global]
pid = $RUN_DIR/fpm.pid
error_log = $RUN_DIR/fpm-error.log
daemonize = yes
[www]
listen = 127.0.0.1:$FPM_PORT
pm = static
pm.max_children = 8
clear_env = no
catch_workers_output = yes
php_admin_value[upload_max_filesize] = 8M
php_admin_value[post_max_size] = 10M
php_admin_value[session.save_path] = $RUN_DIR
php_admin_value[error_log] = $RUN_DIR/php-error.log
php_admin_value[date.timezone] = $PHP_TZ
EOF
FPM_ARGS=(-y "$RUN_DIR/php-fpm.conf")
[ "$(id -u)" = "0" ] && FPM_ARGS+=(-R)
# shellcheck disable=SC2206
[ -n "$PHP_FPM_EXTRA" ] && FPM_ARGS+=($PHP_FPM_EXTRA)
"$PHP_FPM_BIN" "${FPM_ARGS[@]}"

cat > "$RUN_DIR/httpd.conf" <<EOF
ServerName 127.0.0.1
Listen 127.0.0.1:$PORT
PidFile $RUN_DIR/httpd.pid
DefaultRuntimeDir $RUN_DIR
Mutex file:$RUN_DIR default
ErrorLog $RUN_DIR/httpd-error.log
LogLevel warn
User $WEB_USER
Group $WEB_GROUP
<IfModule !mpm_event_module>
  LoadModule mpm_event_module $HTTPD_MODULES/mod_mpm_event.so
</IfModule>
<IfModule !unixd_module>
  LoadModule unixd_module $HTTPD_MODULES/mod_unixd.so
</IfModule>
<IfModule !authz_core_module>
  LoadModule authz_core_module $HTTPD_MODULES/mod_authz_core.so
</IfModule>
<IfModule !dir_module>
  LoadModule dir_module $HTTPD_MODULES/mod_dir.so
</IfModule>
<IfModule !mime_module>
  LoadModule mime_module $HTTPD_MODULES/mod_mime.so
</IfModule>
<IfModule !rewrite_module>
  LoadModule rewrite_module $HTTPD_MODULES/mod_rewrite.so
</IfModule>
<IfModule !headers_module>
  LoadModule headers_module $HTTPD_MODULES/mod_headers.so
</IfModule>
<IfModule !setenvif_module>
  LoadModule setenvif_module $HTTPD_MODULES/mod_setenvif.so
</IfModule>
<IfModule !alias_module>
  LoadModule alias_module $HTTPD_MODULES/mod_alias.so
</IfModule>
<IfModule !env_module>
  LoadModule env_module $HTTPD_MODULES/mod_env.so
</IfModule>
<IfModule !expires_module>
  LoadModule expires_module $HTTPD_MODULES/mod_expires.so
</IfModule>
<IfModule !proxy_module>
  LoadModule proxy_module $HTTPD_MODULES/mod_proxy.so
</IfModule>
<IfModule !proxy_fcgi_module>
  LoadModule proxy_fcgi_module $HTTPD_MODULES/mod_proxy_fcgi.so
</IfModule>
<IfModule !log_config_module>
  LoadModule log_config_module $HTTPD_MODULES/mod_log_config.so
</IfModule>
TypesConfig /dev/null
AddType text/css .css
AddType application/javascript .js
AddType image/svg+xml .svg
AddType image/png .png
AddType image/jpeg .jpg
AddType image/webp .webp
AddType font/woff2 .woff2
LogFormat "%h %>s %r" short
CustomLog $RUN_DIR/access.log short
# Like a production vhost: nothing outside the project is served and parent .htaccess files are ignored.
<Directory />
  AllowOverride None
  Require all denied
</Directory>
DocumentRoot "$ROOT"
Alias /shop/nested "$ROOT"
<Directory "$ROOT">
  AllowOverride All
  Require all granted
</Directory>
<FilesMatch "\.php$">
  SetHandler "proxy:fcgi://127.0.0.1:$FPM_PORT"
</FilesMatch>
EOF
"$HTTPD_BIN" -f "$RUN_DIR/httpd.conf" -k start
for i in $(seq 1 40); do
  curl -s -o /dev/null "http://127.0.0.1:$PORT/assets/img/logo.svg" && break
  sleep 0.25
done
echo "Apache listening on http://127.0.0.1:$PORT (root) and http://127.0.0.1:$PORT/shop/nested (sub-directory)"
