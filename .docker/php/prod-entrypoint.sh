#!/bin/sh
# Production entrypoint. Never generates a key and never migrates (the deploy script does that).
set -e

cd /app

if [ -z "${APP_KEY:-}" ]; then
    echo "FATAL: APP_KEY is empty. Set it in .env.production (see .env.production.example)." >&2
    exit 1
fi

mkdir -p storage/logs storage/framework/cache storage/framework/sessions storage/framework/views storage/app/public
chown -R www-data:www-data storage bootstrap/cache

# Config is read from the container environment (env_file), so caches are built at start.
# config:cache is skipped on purpose: config/sentry.php holds a Closure (before_send), which
# config:cache cannot serialize. Replace it with a [Class, 'method'] callable to enable it.
runuser -u www-data -- php artisan route:cache
runuser -u www-data -- php artisan view:cache
runuser -u www-data -- php artisan event:cache

if [ "${1:-}" = "php-fpm" ]; then
    exec "$@"
fi
exec runuser -u www-data -- "$@"
