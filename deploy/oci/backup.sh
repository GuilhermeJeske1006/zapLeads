#!/usr/bin/env bash
# Daily dump of the app and WuzAPI databases (the Receita copy is re-imported monthly, not dumped).
# Keeps 14 days in /opt/zapleads/backups. Copy them off the VM too (Object Storage, another host).
set -euo pipefail
cd /opt/zapleads/app
DC=(docker compose -f deploy/oci/docker-compose.yml --env-file /opt/zapleads/.env)
stamp="$(date +%F-%H%M)"

for db in zapleads wuzapi; do
    "${DC[@]}" exec -T postgres sh -c "pg_dump -U \"\$POSTGRES_USER\" -Fc -d $db -f /backups/$db-$stamp.dump"
done
# Uploaded files (catalog images, sales materials).
"${DC[@]}" exec -T app tar -czf - -C /var/www/html/storage/app public private > "/opt/zapleads/backups/files-$stamp.tgz"

find /opt/zapleads/backups -name '*.dump' -mtime +14 -delete
find /opt/zapleads/backups -name 'files-*.tgz' -mtime +14 -delete
echo "backup: $stamp ok"
