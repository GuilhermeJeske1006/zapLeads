#!/usr/bin/env bash
# Deploys ZapLeads to the OCI VM from this machine.
#
#   deploy/oci/deploy.sh <ip> setup   # once: Docker, firewall, swap, backup cron (deploy/oci/cloud-init.sh)
#   deploy/oci/deploy.sh <ip> code    # every release: sync code + .env, build on the VM, restart, migrate
#   deploy/oci/deploy.sh <ip> data    # once: restore the dumps in deploy/oci/backups + storage files
#   deploy/oci/deploy.sh <ip> all     # setup + code + data
#
# The .env comes from deploy/oci/.secrets/production.env (make-env.py). SSH key: ~/.ssh/zapleads_oci
# (override with SSH_KEY). The images are built on the VM itself (arm64), nothing goes to a registry.
set -euo pipefail

IP=${1:?usage: deploy.sh <ip> setup|code|data|all}
STEP=${2:-code}
HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../.." && pwd)"
KEY=${SSH_KEY:-$HOME/.ssh/zapleads_oci}
ENV_LOCAL="$HERE/.secrets/production.env"
REMOTE=ubuntu@$IP
SSH=(ssh -i "$KEY" -o StrictHostKeyChecking=accept-new -o ServerAliveInterval=30 "$REMOTE")
RSYNC=(rsync -az --info=stats1 -e "ssh -i $KEY -o StrictHostKeyChecking=accept-new")
DC='docker compose -f deploy/oci/docker-compose.yml --env-file /opt/zapleads/.env'

log() { printf '\n\033[1m== %s\033[0m\n' "$*"; }

# Sizing from the VM's RAM: Postgres buffers, php-fpm children, queue workers.
SIZING='mem_gb=$(awk "/MemTotal/{printf \"%d\", \$2/1048576}" /proc/meminfo);
export PG_SHARED_BUFFERS="$(( mem_gb / 6 > 1 ? mem_gb / 6 : 1 ))GB";
export PG_EFFECTIVE_CACHE="$(( mem_gb / 2 > 1 ? mem_gb / 2 : 1 ))GB";
export FPM_MAX_CHILDREN=$(( mem_gb >= 20 ? 24 : 12 ));
export WORKERS_DEFAULT=$(( mem_gb >= 20 ? 6 : 3 ));
export WORKERS_ENRICHMENT=$(( mem_gb >= 20 ? 2 : 1 ));
echo "RAM ${mem_gb}G: pg ${PG_SHARED_BUFFERS}/${PG_EFFECTIVE_CACHE}, fpm ${FPM_MAX_CHILDREN}, workers ${WORKERS_DEFAULT}+${WORKERS_ENRICHMENT}";'

setup() {
    log "setup: packages, firewall, swap, cron"
    "${SSH[@]}" 'sudo bash -s' < "$HERE/cloud-init.sh"
}

code() {
    [ -f "$ENV_LOCAL" ] || { echo "missing $ENV_LOCAL (run make-env.py)"; exit 1; }
    log "sync code"
    "${RSYNC[@]}" --delete \
        --exclude=.git/ --exclude=node_modules/ --exclude=vendor/ --exclude='.env*' \
        --exclude=/storage/app/ --exclude=/storage/logs/ --exclude='/storage/framework/*/*' \
        --exclude=/public/build/ --exclude=/public/hot --exclude=/public/storage \
        --exclude='/database/*.sqlite' --exclude=/deploy/oci/.secrets/ --exclude=/deploy/oci/backups/ \
        --exclude=/graphify-out/ --exclude=.DS_Store \
        "$ROOT/" "$REMOTE:/opt/zapleads/app/"
    "${RSYNC[@]}" --chmod=F600 "$ENV_LOCAL" "$REMOTE:/opt/zapleads/.env"

    log "build + up"
    "${SSH[@]}" "set -e; cd /opt/zapleads/app; $SIZING
        $DC build --pull
        $DC up -d --remove-orphans
        $DC exec -T app php artisan migrate --force
        $DC exec -T app php artisan storage:link >/dev/null 2>&1 || true
        $DC ps --format '{{.Service}}: {{.Status}}' | sort | uniq -c"
}

data() {
    log "upload dumps + storage files"
    "${SSH[@]}" 'mkdir -p /opt/zapleads/import/storage /opt/zapleads/backups'
    for f in zapleads.dump receita.dump; do
        [ -f "$HERE/backups/$f" ] && "${RSYNC[@]}" --partial "$HERE/backups/$f" "$REMOTE:/opt/zapleads/backups/$f"
    done
    "${RSYNC[@]}" --partial \
        --exclude=/receita/ --exclude=/simulador/ --exclude=/operations-self-test/ \
        "$ROOT/storage/app/" "$REMOTE:/opt/zapleads/import/storage/"

    log "restore (app stopped meanwhile)"
    "${SSH[@]}" "set -e; cd /opt/zapleads/app; $SIZING
        $DC stop web app reverb scheduler worker-default worker-enrichment worker-receita wuzapi
        pg() { $DC exec -T postgres sh -c \"\$1\"; }
        if [ -f /opt/zapleads/backups/zapleads.dump ]; then
            pg 'psql -q -U \"\$POSTGRES_USER\" -d postgres -c \"drop database if exists \\\"\$POSTGRES_DB\\\" with (force)\" -c \"create database \\\"\$POSTGRES_DB\\\" owner \\\"\$POSTGRES_USER\\\"\"'
            pg 'pg_restore -U \"\$POSTGRES_USER\" -d \"\$POSTGRES_DB\" --no-owner --role=\"\$POSTGRES_USER\" --exit-on-error -j 2 /backups/zapleads.dump'
            mv /opt/zapleads/backups/zapleads.dump /opt/zapleads/backups/zapleads-imported-\$(date +%F).dump
            echo 'app database restored'
        fi
        if [ -f /opt/zapleads/backups/receita.dump ]; then
            pg 'psql -q -U \"\$POSTGRES_USER\" -d postgres -c \"drop database if exists \\\"\$RECEITA_DB_DATABASE\\\" with (force)\" -c \"create database \\\"\$RECEITA_DB_DATABASE\\\" owner \\\"\$RECEITA_DB_USERNAME\\\"\"'
            pg 'pg_restore -U \"\$RECEITA_DB_USERNAME\" -d \"\$RECEITA_DB_DATABASE\" --no-owner --exit-on-error -j 2 /backups/receita.dump'
            pg 'psql -q -U \"\$RECEITA_DB_USERNAME\" -d \"\$RECEITA_DB_DATABASE\" -c \"vacuum analyze\"'
            rm /opt/zapleads/backups/receita.dump
            echo 'receita database restored'
        fi
        $DC run --rm --no-deps -u root --entrypoint sh -v /opt/zapleads/import/storage:/import:ro app -c \
            'cp -a /import/. /var/www/html/storage/app/ && chown -R www-data:www-data /var/www/html/storage/app'
        rm -rf /opt/zapleads/import
        $DC up -d
        $DC exec -T app php artisan migrate --force"

    # The local dev login (admin@catalogo.test / password) came along with the data: give it a
    # random password, kept only in deploy/oci/.secrets/dev-admin-password.
    local pw_file="$HERE/.secrets/dev-admin-password"
    [ -f "$pw_file" ] || (umask 077; mkdir -p "$HERE/.secrets"; openssl rand -base64 24 | tr -d '\n' > "$pw_file")
    "${SSH[@]}" "cd /opt/zapleads/app; $DC exec -T app php -r '
        require \"vendor/autoload.php\"; \$app = require \"bootstrap/app.php\";
        \$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
        \$n = App\\Models\\User::where(\"email\", \"admin@catalogo.test\")
            ->update([\"password\" => Illuminate\\Support\\Facades\\Hash::make(trim(stream_get_contents(STDIN)))]);
        echo \"dev admin password rotated: {\$n}\\n\";'" < "$pw_file"
}

case "$STEP" in
    setup) setup ;;
    code) code ;;
    data) data ;;
    all) setup; code; data ;;
    *) echo "unknown step: $STEP"; exit 2 ;;
esac
log "done: https://$(grep -E '^APP_DOMAIN=' "$ENV_LOCAL" | cut -d= -f2)"
