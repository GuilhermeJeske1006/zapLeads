#!/usr/bin/env bash
# Starts everything ZapLeads needs in development (composer start). Ctrl+C stops the PHP and Vite
# processes; the containers keep running.
set -euo pipefail
cd "$(dirname "$0")/.."

env_value() { { grep -E "^$1=" .env || true; } | tail -n1 | cut -d= -f2- | tr -d "\"'"; }
fail() { echo "start: $*" >&2; exit 1; }

PORT="${APP_PORT:-8000}"
REVERB_PORT_ENV="$(env_value REVERB_SERVER_PORT)"
REVERB_PORT_ENV="${REVERB_PORT_ENV:-8080}"

for port in "$PORT" "$REVERB_PORT_ENV"; do
    if lsof -nP -iTCP:"$port" -sTCP:LISTEN >/dev/null 2>&1; then
        fail "port $port is in use. Stop what is running there first (lsof -nP -iTCP:$port -sTCP:LISTEN)."
    fi
done

webhook="$(env_value WUZAPI_WEBHOOK_URL)"
if [[ -n "$webhook" && "$webhook" != *":$PORT/"* && "$webhook" == *host.docker.internal* ]]; then
    fail "WUZAPI_WEBHOOK_URL ($webhook) does not point to port $PORT: inbound messages would be lost."
fi

docker info >/dev/null 2>&1 || fail "Docker is not running."
docker compose up -d receita-db

wuzapi_dir="$(env_value WUZAPI_COMPOSE_DIR)"
if [[ -n "$wuzapi_dir" ]]; then
    docker compose --project-directory "$wuzapi_dir" -f "$wuzapi_dir/docker-compose.yml" up -d
else
    echo "start: WUZAPI_COMPOSE_DIR not set in .env, assuming WuzAPI is already running."
fi

exec npx concurrently --kill-others \
    --names server,queue,schedule,reverb,vite,logs \
    -c "#93c5fd,#c4b5fd,#86efac,#fcd34d,#fdba74,#fb7185" \
    "php artisan serve --port=$PORT" \
    "php artisan queue:listen --queue=default,enrichment --tries=1 --timeout=0" \
    "php artisan schedule:work" \
    "php artisan reverb:start" \
    "npm run dev" \
    "php artisan pail --timeout=0"
