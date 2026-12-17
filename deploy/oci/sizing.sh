# Sourced on the VM before `docker compose up` (deploy.sh, autodeploy.sh): sizes Postgres memory,
# the Redis cap, php-fpm children and queue workers from the VM's RAM.
#   < 6 GB  (Hostinger KVM 1, 4 GB):     pg 512MB, fpm 6,  workers 2+1
#   < 12 GB (Hostinger KVM 2, OCI 2/12): pg 1GB,   fpm 10, workers 3+1
#   more    (OCI A1 4/24):               pg RAM/6, fpm 12/24, workers 4+2 / 6+2
# worker-receita only runs where the .env imports the Receita here (RECEITA_AUTO_IMPORT=true).
mem_mb=$(awk '/MemTotal/{printf "%d", $2/1024}' "${MEMINFO:-/proc/meminfo}")
if [ "$mem_mb" -lt 6000 ]; then
    export PG_SHARED_BUFFERS=512MB PG_EFFECTIVE_CACHE=1536MB PG_WORK_MEM=8MB PG_MAINTENANCE_MEM=256MB REDIS_MAXMEMORY=256mb
    export FPM_MAX_CHILDREN=6 FPM_START_SERVERS=2 FPM_MIN_SPARE=1 FPM_MAX_SPARE=3 WORKERS_DEFAULT=2 WORKERS_ENRICHMENT=1
elif [ "$mem_mb" -lt 12000 ]; then
    export PG_SHARED_BUFFERS=1GB PG_EFFECTIVE_CACHE=4GB PG_WORK_MEM=16MB PG_MAINTENANCE_MEM=512MB REDIS_MAXMEMORY=512mb
    export FPM_MAX_CHILDREN=10 FPM_START_SERVERS=3 FPM_MIN_SPARE=2 FPM_MAX_SPARE=5 WORKERS_DEFAULT=3 WORKERS_ENRICHMENT=1
else
    mem_gb=$(( mem_mb / 1024 ))
    export PG_SHARED_BUFFERS="$(( mem_gb / 6 ))GB" PG_EFFECTIVE_CACHE="$(( mem_gb / 2 ))GB" PG_WORK_MEM=32MB PG_MAINTENANCE_MEM=1GB REDIS_MAXMEMORY=1gb
    export FPM_MAX_CHILDREN=$(( mem_gb >= 20 ? 24 : 12 )) FPM_START_SERVERS=4 FPM_MIN_SPARE=2 FPM_MAX_SPARE=8
    export WORKERS_DEFAULT=$(( mem_gb >= 20 ? 6 : 4 )) WORKERS_ENRICHMENT=2
fi
if grep -qE '^RECEITA_AUTO_IMPORT="?true' "${ENV_PATH:-/opt/zapleads/.env}"; then export WORKERS_RECEITA=1; else export WORKERS_RECEITA=0; fi
echo "RAM ${mem_mb}MB: pg ${PG_SHARED_BUFFERS}/${PG_EFFECTIVE_CACHE}, redis ${REDIS_MAXMEMORY}, fpm ${FPM_MAX_CHILDREN}, workers ${WORKERS_DEFAULT}+${WORKERS_ENRICHMENT}+${WORKERS_RECEITA}"
