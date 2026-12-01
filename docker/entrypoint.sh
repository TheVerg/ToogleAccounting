#!/usr/bin/env sh
set -eu

if [ "${APP_ENV:-production}" = "production" ]; then
    if [ -z "${APP_KEY:-}" ]; then
        echo "APP_KEY is required in production." >&2
        exit 1
    fi

    gosu www-data php artisan config:cache
    gosu www-data php artisan route:cache
    gosu www-data php artisan view:cache
fi

# The PHP-FPM master must start as root: it opens the container's stderr
# (/proc/self/fd/2) for its log and then runs the request workers as
# www-data (user/group in www.conf). Everything else runs as www-data.
if [ "${1:-}" = "php-fpm" ]; then
    exec "$@"
fi

exec gosu www-data "$@"
