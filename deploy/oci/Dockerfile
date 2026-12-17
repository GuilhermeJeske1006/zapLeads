# ZapLeads production image (linux/arm64 on OCI Ampere A1; also builds on amd64).
# One image runs every PHP role: php-fpm (web), queue workers, scheduler, Reverb.
# Build context is the repository root: docker build -f deploy/oci/Dockerfile .

# ---- Front-end assets (VITE_* values are baked into the JavaScript here) ----
FROM node:22-bookworm-slim AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY vite.config.js postcss.config.js tailwind.config.js ./
COPY resources ./resources
COPY public ./public
# Tailwind v4 scans Blade/PHP for class names.
COPY app ./app
ARG VITE_REVERB_APP_KEY
ARG VITE_REVERB_HOST
ARG VITE_REVERB_PORT=443
ARG VITE_REVERB_SCHEME=https
ENV VITE_REVERB_APP_KEY=$VITE_REVERB_APP_KEY \
    VITE_REVERB_HOST=$VITE_REVERB_HOST \
    VITE_REVERB_PORT=$VITE_REVERB_PORT \
    VITE_REVERB_SCHEME=$VITE_REVERB_SCHEME
RUN npm run build

# ---- Composer dependencies ----
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --ignore-platform-reqs

# ---- Runtime ----
FROM php:8.4-fpm-bookworm AS app

ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_pgsql pgsql pdo_sqlite redis gd intl zip bcmath pcntl opcache exif sockets \
 && apt-get update \
 && apt-get install -y --no-install-recommends unzip curl ca-certificates postgresql-client sqlite3 tini \
 && rm -rf /var/lib/apt/lists/*

# DuckDB CLI: places:import reads Overture Maps with it (monthly, scheduler).
ARG DUCKDB_VERSION=2.0.1
RUN arch="$(dpkg --print-architecture)"; case "$arch" in arm64|amd64) ;; *) exit 1;; esac; \
    curl -fsSL "https://github.com/duckdb/duckdb/releases/download/v${DUCKDB_VERSION}/duckdb-cli-linux-${arch}.tar.gz" \
    | tar -xz -C /usr/local/bin duckdb \
 && chmod +x /usr/local/bin/duckdb && duckdb --version

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY deploy/oci/php/php.ini /usr/local/etc/php/conf.d/zz-zapleads.ini
COPY deploy/oci/php/fpm-pool.conf /usr/local/etc/php-fpm.d/zz-zapleads.conf

WORKDIR /var/www/html
COPY --chown=www-data:www-data . .
COPY --chown=www-data:www-data --from=vendor /app/vendor ./vendor
COPY --chown=www-data:www-data --from=assets /app/public/build ./public/build

RUN rm -rf .env tests node_modules storage/app/* database/*.sqlite bootstrap/cache/*.php public/hot public/storage \
 && mkdir -p storage/app/public storage/app/private storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
 && composer dump-autoload --no-dev --optimize --classmap-authoritative --no-interaction \
 && php artisan package:discover --ansi \
 && chown -R www-data:www-data storage bootstrap/cache

COPY --chmod=0755 deploy/oci/entrypoint.sh /usr/local/bin/zapleads-entrypoint

USER www-data
# www-data's home (/var/www) is not writable: tinker/psysh keep config there.
ENV XDG_CONFIG_HOME=/tmp/.config
ENTRYPOINT ["/usr/bin/tini", "--", "zapleads-entrypoint"]
CMD ["php-fpm"]

# ---- Web server: Caddy (TLS, static files, php_fastcgi to "app", WebSocket proxy to "reverb") ----
FROM caddy:2-alpine AS web
COPY deploy/oci/Caddyfile /etc/caddy/Caddyfile
COPY --from=app /var/www/html/public /var/www/html/public
