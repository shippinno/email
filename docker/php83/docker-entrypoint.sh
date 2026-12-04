#!/bin/sh
set -eu

APP_DIR="/var/www/html"

fix_permissions() {
    target="$1"
    if [ -e "$target" ]; then
        chown -R www-data:www-data "$target" || true
        chmod -R ug+rwX "$target" || true
    fi
}

fix_permissions "${APP_DIR}/storage"
fix_permissions "${APP_DIR}/bootstrap/cache"

# Preserve FPM options passed directly to docker run.
case "$1" in
    -*) set -- php-fpm "$@" ;;
esac

exec "$@"
