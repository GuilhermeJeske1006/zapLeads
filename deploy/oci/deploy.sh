#!/usr/bin/env bash
# Deploys ZapLeads to a Linux VM (OCI Ampere A1, Hostinger KVM, any Ubuntu 22.04/24.04 with SSH) from this machine.
#
#   deploy/oci/deploy.sh <host> setup     # once: Docker, firewall, swap, backup cron (deploy/oci/cloud-init.sh)
#   deploy/oci/deploy.sh <host> code      # every release: sync code + .env, build on the VM, restart, migrate
#   deploy/oci/deploy.sh <host> data      # once: restore the dumps in deploy/oci/backups + storage files
#   deploy/oci/deploy.sh <host> all       # setup + code + data
#   deploy/oci/deploy.sh <host> receita   # monthly on a small VM: swap in deploy/oci/backups/receita.dump
#   deploy/oci/deploy.sh <host> places    # monthly on a small VM: send storage/app/places/places.sqlite
#
# <host> is user@ip, or a bare ip for ubuntu@ip (OCI). Hostinger: root@<ip>.
# The .env comes from deploy/oci/.secrets/production.env (make-env.py). SSH key: ~/.ssh/zapleads_oci
# (override with SSH_KEY). The images are built on the VM itself (arm64 or x86_64), nothing goes to a registry.
set -euo pipefail

TARGET=${1:?usage: deploy.sh <user@ip|ip> setup|code|data|all|receita|places}
STEP=${2:-code}
case "$TARGET" in
    *@*) REMOTE=$TARGET ;;
    *) REMOTE=${SSH_USER:-ubuntu}@$TARGET ;;
esac
REMOTE_USER=${REMOTE%%@*}
HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../.." && pwd)"
KEY=${SSH_KEY:-$HOME/.ssh/zapleads_oci}
ENV_LOCAL="$HERE/.secrets/production.env"
SSH=(ssh -i "$KEY" -o StrictHostKeyChecking=accept-new -o ServerAliveInterval=30 "$REMOTE")
# Flags that macOS openrsync (rsync 2.6.9 compatible) also takes.
RSYNC=(rsync -az -e "ssh -i $KEY -o StrictHostKeyChecking=accept-new")
DC='docker compose -f deploy/oci/docker-compose.yml --env-file /opt/zapleads/.env'

log() { printf '\n\033[1m== %s\033[0m\n' "$*"; }

# Sizing from the VM's RAM: Postgres memory, Redis cap, php-fpm children, queue workers.
#   < 6 GB  (Hostinger KVM 1, 4 GB):  pg 512MB,  fpm 6,  workers 2+1
#   < 12 GB (Hostinger KVM 2, OCI 2/12): pg 1GB, fpm 10, workers 3+1
#   more    (OCI A1 4/24):            pg RAM/6,  fpm 12/24, workers 4+2 / 6+2
# worker-receita only runs where the .env imports the Receita here (RECEITA_AUTO_IMPORT=true).
SIZING='mem_mb=$(awk "/MemTotal/{printf \"%d\", \$2/1024}" /proc/meminfo);
if [ "$mem_mb" -lt 6000 ]; then
    export PG_SHARED_BUFFERS=512MB PG_EFFECTIVE_CACHE=1536MB PG_WORK_MEM=8MB PG_MAINTENANCE_MEM=256MB REDIS_MAXMEMORY=256mb;
    export FPM_MAX_CHILDREN=6 FPM_START_SERVERS=2 FPM_MIN_SPARE=1 FPM_MAX_SPARE=3 WORKERS_DEFAULT=2 WORKERS_ENRICHMENT=1;
elif [ "$mem_mb" -lt 12000 ]; then
    export PG_SHARED_BUFFERS=1GB PG_EFFECTIVE_CACHE=4GB PG_WORK_MEM=16MB PG_MAINTENANCE_MEM=512MB REDIS_MAXMEMORY=512mb;
    export FPM_MAX_CHILDREN=10 FPM_START_SERVERS=3 FPM_MIN_SPARE=2 FPM_MAX_SPARE=5 WORKERS_DEFAULT=3 WORKERS_ENRICHMENT=1;
else
    mem_gb=$(( mem_mb / 1024 ));
    export PG_SHARED_BUFFERS="$(( mem_gb / 6 ))GB" PG_EFFECTIVE_CACHE="$(( mem_gb / 2 ))GB" PG_WORK_MEM=32MB PG_MAINTENANCE_MEM=1GB REDIS_MAXMEMORY=1gb;
    export FPM_MAX_CHILDREN=$(( mem_gb >= 20 ? 24 : 12 )) FPM_START_SERVERS=4 FPM_MIN_SPARE=2 FPM_MAX_SPARE=8;
    export WORKERS_DEFAULT=$(( mem_gb >= 20 ? 6 : 4 )) WORKERS_ENRICHMENT=2;
fi;
if grep -qE "^RECEITA_AUTO_IMPORT=\"?true" /opt/zapleads/.env; then export WORKERS_RECEITA=1; else export WORKERS_RECEITA=0; fi;
echo "RAM ${mem_mb}MB: pg ${PG_SHARED_BUFFERS}/${PG_EFFECTIVE_CACHE}, redis ${REDIS_MAXMEMORY}, fpm ${FPM_MAX_CHILDREN}, workers ${WORKERS_DEFAULT}+${WORKERS_ENRICHMENT}+${WORKERS_RECEITA}";'

setup() {
    log "setup: packages, firewall, swap, cron"
    if [ "$REMOTE_USER" = root ]; then
        "${SSH[@]}" 'APP_USER=root bash -s' < "$HERE/cloud-init.sh"
    else
        "${SSH[@]}" "sudo env APP_USER=$REMOTE_USER bash -s" < "$HERE/cloud-init.sh"
    fi
}

code() {
    [ -f "$ENV_LOCAL" ] || { echo "missing $ENV_LOCAL (run make-env.py)"; exit 1; }
    # The committed code (HEAD), not the work in progress; DEPLOY_WORKTREE=1 sends the folder as it is.
    local src="$ROOT" rev
    rev="$(git -C "$ROOT" rev-parse --short HEAD)"
    if [ "${DEPLOY_WORKTREE:-}" = 1 ]; then
        rev="$rev+worktree"
    else
        [ -z "$(git -C "$ROOT" status --porcelain --untracked-files=no)" ] \
            || echo "note: uncommitted changes are not deployed (DEPLOY_WORKTREE=1 to send them)"
        src="$(mktemp -d)"
        git -C "$ROOT" archive HEAD | tar -x -C "$src"
    fi
    echo "$rev" > "$src/REVISION"
    log "sync code ($rev)"
    "${RSYNC[@]}" --delete \
        --exclude=.git/ --exclude=node_modules/ --exclude=vendor/ --exclude='.env*' \
        --exclude=/storage/app/ --exclude=/storage/logs/ --exclude='/storage/framework/*/*' \
        --exclude=/public/build/ --exclude=/public/hot --exclude=/public/storage \
        --exclude='/database/*.sqlite' --exclude=/deploy/oci/.secrets/ --exclude=/deploy/oci/backups/ \
        --exclude=/graphify-out/ --exclude=.DS_Store \
        "$src/" "$REMOTE:/opt/zapleads/app/"
    if [ "$src" = "$ROOT" ]; then rm -f "$ROOT/REVISION"; else rm -rf "$src"; fi
    "${SSH[@]}" 'umask 077; cat > /opt/zapleads/.env.next && mv /opt/zapleads/.env.next /opt/zapleads/.env' < "$ENV_LOCAL"

    log "build + up"
    "${SSH[@]}" "set -e; cd /opt/zapleads/app; $SIZING
        $DC build --pull
        $DC up -d --remove-orphans
        $DC exec -T app php artisan migrate --force
        $DC exec -T app php artisan storage:link >/dev/null 2>&1 || true
        $DC ps --format '{{.Service}}: {{.Status}}' | sort | uniq -c"
}

data() {
    # Restoring again would put the old local dump over the live database.
    if "${SSH[@]}" 'test -f /opt/zapleads/.data-restored' && [ "${FORCE:-}" != 1 ]; then
        echo "data was already restored on $REMOTE: this would replace the live database with the local dump."
        echo "Run with FORCE=1 only if that is what you want."
        exit 1
    fi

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
        $DC exec -T app php artisan migrate --force
        touch /opt/zapleads/.data-restored"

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

# New Receita copy, imported on another machine (receita:import) and dumped to
# deploy/oci/backups/receita.dump. Restored beside the live one, then swapped in by renaming:
# the app only loses the Receita for the seconds of the swap. Needs disk for both copies.
receita() {
    local dump="$HERE/backups/receita.dump"
    [ -f "$dump" ] || { echo "missing $dump (see README: Receita)"; exit 1; }
    log "upload receita.dump"
    "${SSH[@]}" 'mkdir -p /opt/zapleads/backups'
    "${RSYNC[@]}" --partial "$dump" "$REMOTE:/opt/zapleads/backups/receita-next.dump"

    log "restore beside the live copy, then swap"
    "${SSH[@]}" "set -e; cd /opt/zapleads/app; $SIZING
        pg() { $DC exec -T postgres sh -c \"\$1\"; }
        pg 'psql -q -v ON_ERROR_STOP=1 -U \"\$POSTGRES_USER\" -d postgres -c \"drop database if exists receita_next with (force)\" -c \"create database receita_next owner \\\"\$RECEITA_DB_USERNAME\\\"\"'
        pg 'pg_restore -U \"\$RECEITA_DB_USERNAME\" -d receita_next --no-owner --exit-on-error -j 2 /backups/receita-next.dump'
        pg 'psql -q -v ON_ERROR_STOP=1 -U \"\$RECEITA_DB_USERNAME\" -d receita_next -c \"vacuum analyze\"'
        pg 'psql -q -o /dev/null -v ON_ERROR_STOP=1 -U \"\$POSTGRES_USER\" -d postgres \
            -c \"drop database if exists receita_prev with (force)\" \
            -c \"alter database \\\"\$RECEITA_DB_DATABASE\\\" with allow_connections false\" \
            -c \"select count(pg_terminate_backend(pid, 5000)) from pg_stat_activity where datname = '\''\$RECEITA_DB_DATABASE'\'' and pid <> pg_backend_pid()\" \
            -c \"alter database \\\"\$RECEITA_DB_DATABASE\\\" rename to receita_prev\" \
            -c \"alter database receita_next rename to \\\"\$RECEITA_DB_DATABASE\\\"\" \
            -c \"drop database receita_prev with (force)\"'
        rm /opt/zapleads/backups/receita-next.dump
        echo 'receita database swapped'"
}

# New places copy, imported on another machine (places:import). Copied next to the live file and
# renamed over it, as places:import itself does.
places() {
    local file="$ROOT/storage/app/places/places.sqlite"
    [ -f "$file" ] || { echo "missing $file (run php artisan places:import)"; exit 1; }
    log "upload places.sqlite"
    "${SSH[@]}" 'mkdir -p /opt/zapleads/import'
    "${RSYNC[@]}" --partial "$file" "$REMOTE:/opt/zapleads/import/places.sqlite"
    "${SSH[@]}" "set -e; cd /opt/zapleads/app; $SIZING
        $DC run --rm --no-deps -u root --entrypoint sh -v /opt/zapleads/import:/import:ro app -c \
            'd=/var/www/html/storage/app/places; mkdir -p \$d && cp /import/places.sqlite \$d/places.sqlite.next \
             && chown -R www-data:www-data \$d && mv -f \$d/places.sqlite.next \$d/places.sqlite'
        rm -rf /opt/zapleads/import
        echo 'places copy replaced'"
}

case "$STEP" in
    setup) setup ;;
    code) code ;;
    data) data ;;
    all) setup; code; data ;;
    receita) receita ;;
    places) places ;;
    *) echo "unknown step: $STEP"; exit 2 ;;
esac
log "done: https://$(grep -E '^APP_DOMAIN=' "$ENV_LOCAL" | cut -d= -f2)"
