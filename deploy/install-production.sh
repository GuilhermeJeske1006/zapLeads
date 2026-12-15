#!/usr/bin/env bash
# Production bootstrap helper for ZapLeads autonomous operation.
# Run as the application user in the project root after configuring .env.
set -euo pipefail

cd "$(dirname "$0")/.."

echo "==> Checking PHP and .env..."
php -v >/dev/null
[[ -f .env ]] || { echo "Missing .env file. Copy .env.example and configure credentials first." >&2; exit 1; }

echo "==> Running database migrations..."
php artisan migrate --force

echo "==> Ensuring storage symlink..."
php artisan storage:link 2>/dev/null || true

echo "==> Refreshing Laravel caches..."
php artisan config:cache
php artisan route:cache
php artisan view:cache

echo "==> Bootstrapping autonomous operations..."
php artisan operations:bootstrap

cat <<'NEXT'

Next steps on the server (run as root once):
  1. Copy deploy/zapleads-supervisor.conf to /etc/supervisor/conf.d/zapleads.conf
     and adjust directory, user and PHP path.
  2. supervisorctl reread && supervisorctl update && supervisorctl status
  3. Wait 1 minute and verify: php artisan operations:health
  4. Configure deploy/zapleads-cron.example on an external monitor + backup host.
  5. Activate an empresa in full-auto mode:
     - Via UI: /piloto -> "Ativar modo 100% autônomo"
     - Or CLI: php artisan operations:bootstrap --empresa=ID --full-auto
NEXT
