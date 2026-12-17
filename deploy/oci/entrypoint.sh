#!/usr/bin/env bash
# Runs before every ZapLeads container role (php-fpm, workers, scheduler, Reverb).
set -euo pipefail
cd /var/www/html

# storage/app is a volume: recreate the folders Laravel expects on a fresh one.
mkdir -p storage/app/public storage/app/private storage/app/places storage/app/simulador storage/app/receita \
         storage/framework/cache storage/framework/sessions storage/framework/views storage/logs
[[ -L public/storage ]] || ln -sfn ../storage/app/public public/storage

# Wait for Postgres (compose starts it first, but it may still be recovering).
for i in $(seq 1 60); do
    if php -r 'try { new PDO("pgsql:host=".getenv("DB_HOST").";port=".(getenv("DB_PORT")?:5432).";dbname=".getenv("DB_DATABASE"), getenv("DB_USERNAME"), getenv("DB_PASSWORD")); exit(0); } catch (Throwable $e) { exit(1); }'; then
        break
    fi
    [[ $i -eq 60 ]] && { echo "entrypoint: database unreachable" >&2; exit 1; }
    sleep 2
done

# Env comes from the container, so caches are built here, per container.
php artisan config:cache --no-ansi -q
php artisan route:cache --no-ansi -q
php artisan view:cache --no-ansi -q
php artisan event:cache --no-ansi -q

exec "$@"
