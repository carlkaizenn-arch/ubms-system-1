#!/bin/sh
set -eu

cd /app

# Render cron services use the same image without starting Apache or running migrations.
if [ "$#" -eq 1 ]; then
    case "$1" in
        analytics-generate)
            exec su -s /bin/sh -c 'exec php artisan analytics:generate --no-interaction' www-data
            ;;
        analytics-queue)
            exec su -s /bin/sh -c 'exec php artisan queue:work analytics --queue=analytics --stop-when-empty --timeout=600 --tries=2 --no-interaction' www-data
            ;;
    esac
fi

if [ "$#" -ne 1 ] || [ "$1" != "render-start" ]; then
    echo "Use the Dockerfile's default Render start command." >&2
    exit 1
fi

if [ "${APP_ENV:-production}" != "production" ]; then
    echo "Set APP_ENV=production in Render." >&2
    exit 1
fi

case "${APP_DEBUG:-false}" in
    false|0) ;;
    *)
        echo "Set APP_DEBUG=false in Render." >&2
        exit 1
        ;;
esac

if [ -z "${APP_KEY:-}" ]; then
    echo "Set APP_KEY in Render; do not generate it during deployment." >&2
    exit 1
fi

if [ -z "${APP_URL:-}" ] && [ -n "${RENDER_EXTERNAL_URL:-}" ]; then
    APP_URL="$RENDER_EXTERNAL_URL"
    export APP_URL
fi

case "${APP_URL:-}" in
    https://*) ;;
    *)
        echo "Set APP_URL to the Render HTTPS service URL." >&2
        exit 1
        ;;
esac

if [ "${DB_CONNECTION:-pgsql}" != "pgsql" ]; then
    echo "Set DB_CONNECTION=pgsql for the Supabase PostgreSQL database." >&2
    exit 1
fi

if [ -n "${DB_URL:-}" ]; then
    echo "Leave DB_URL unset and configure the Supabase session pooler with DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, and DB_PASSWORD." >&2
    exit 1
fi

if [ -z "${DB_HOST:-}" ] \
    || [ -z "${DB_PORT:-}" ] \
    || [ -z "${DB_DATABASE:-}" ] \
    || [ -z "${DB_USERNAME:-}" ] \
    || [ -z "${DB_PASSWORD:-}" ]; then
    echo "Set DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, and DB_PASSWORD for the Supabase session pooler." >&2
    exit 1
fi

if [ "${DB_SSLMODE:-}" != "require" ]; then
    echo "Set DB_SSLMODE=require for the Supabase PostgreSQL connection." >&2
    exit 1
fi

if [ "${PRODUCT_IMAGE_DISK:-supabase}" != "supabase" ]; then
    echo "Set PRODUCT_IMAGE_DISK=supabase; Render's local filesystem is ephemeral." >&2
    exit 1
fi

if [ -z "${AWS_ACCESS_KEY_ID:-}" ] \
    || [ -z "${AWS_SECRET_ACCESS_KEY:-}" ] \
    || [ -z "${AWS_DEFAULT_REGION:-}" ] \
    || [ -z "${AWS_BUCKET:-}" ] \
    || [ -z "${AWS_ENDPOINT:-}" ]; then
    echo "Set AWS_ACCESS_KEY_ID, AWS_SECRET_ACCESS_KEY, AWS_DEFAULT_REGION, AWS_BUCKET, and AWS_ENDPOINT for Supabase Storage." >&2
    exit 1
fi

case "$AWS_ENDPOINT" in
    https://*) ;;
    *)
        echo "Set AWS_ENDPOINT to the HTTPS S3 endpoint shown in Supabase Storage settings." >&2
        exit 1
        ;;
esac

if [ "${AWS_USE_PATH_STYLE_ENDPOINT:-true}" != "true" ]; then
    echo "Set AWS_USE_PATH_STYLE_ENDPOINT=true for Supabase Storage." >&2
    exit 1
fi

install -d -o www-data -g www-data \
    bootstrap/cache \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/testing \
    storage/framework/views \
    storage/logs

case "${RUN_MIGRATIONS:-true}" in
    true|1)
        su -s /bin/sh -c 'php artisan migrate --force' www-data
        ;;
    false|0)
        echo "Skipping migrations because RUN_MIGRATIONS is disabled."
        ;;
    *)
        echo "Set RUN_MIGRATIONS to true or false." >&2
        exit 1
        ;;
esac

su -s /bin/sh -c 'php artisan config:cache && php artisan route:cache && php artisan view:cache' www-data

port="${PORT:-10000}"
case "$port" in
    ''|*[!0-9]*)
        echo "PORT must be a numeric TCP port." >&2
        exit 1
        ;;
esac

sed -ri "s/^Listen 80$/Listen ${port}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \\*:80>/<VirtualHost *:${port}>/" /etc/apache2/sites-available/000-default.conf

exec apache2-foreground
