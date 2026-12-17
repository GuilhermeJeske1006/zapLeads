# Deploy na Oracle Cloud (Always Free)

Um VM Ampere A1 (arm64) roda a pilha inteira em Docker Compose:

| Serviço | O que faz |
|---|---|
| `web` | Caddy: HTTPS automático (Let's Encrypt), arquivos estáticos, PHP via FastCGI, WebSocket `/app/*` → Reverb. Porta interna `:8081` só aceita `/webhook/*` (WuzAPI → app). |
| `app` | php-fpm 8.4 (opcache + JIT) |
| `reverb` | WebSockets do chat/progresso |
| `scheduler` | `schedule:work` |
| `worker-default` (×6, ou ×3 com 12 GB) | fila `default`: respostas do bot, envios, rascunhos |
| `worker-enrichment` (×2, ou ×1) | `default,enrichment` |
| `worker-receita` | import mensal da Receita (horas) |
| `postgres` | bancos `zapleads`, `receita` e `wuzapi` |
| `redis` | cache, sessão, locks |
| `wuzapi` | gateway WhatsApp (asternic/wuzapi, commit fixo) |

Só o Caddy publica portas (80/443). A fila continua `database` (o painel de operações conta `jobs`/`failed_jobs`).

## Arquivos

- `oci-launch.sh` — roda no **Cloud Shell** da OCI: cria VCN/subnet/regras (22, 80, 443 tcp, 443 udp) e tenta criar o VM até ter capacidade (4 OCPU/24 GB, senão 2/12). Log em `~/zl-launch.log`.
- `cloud-init.sh` — preparo do Ubuntu (Docker, iptables, swap 4 GB, cron de backup). Executado por `deploy.sh setup`.
- `make-env.py` — gera `.secrets/production.env` a partir do `.env` local (mantém `APP_KEY` e chaves de integração, gera senhas de banco/Redis/Reverb).
- `deploy.sh` — `setup`, `code` (sincroniza, builda no VM, sobe, migra) e `data` (restaura dumps e arquivos).
- `sqlite-to-pgsql.php` — copia o SQLite local para um Postgres já migrado.
- `backup.sh` — dump diário 03:10 (`zapleads`, `wuzapi` + arquivos), 14 dias em `/opt/zapleads/backups`.

`.secrets/` e `backups/` não vão para o git.

## Primeiro deploy

```bash
# 1. VM: no Cloud Shell da OCI
bash oci-launch.sh ~/zapleads.pub        # chave: ~/.ssh/zapleads_oci.pub

# 2. .env de produção (domínio temporário: app.<ip com traços>.sslip.io)
python3 deploy/oci/make-env.py --domain app.1-2-3-4.sslip.io --wuzapi-env ~/projetos/wuzapi/.env

# 3. Dados locais → dumps (uma vez)
docker exec zl-pg psql -U zapleads -d postgres -c 'create database zapleads_migr'
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5544 DB_DATABASE=zapleads_migr DB_USERNAME=zapleads DB_PASSWORD=… php artisan migrate --force
php deploy/oci/sqlite-to-pgsql.php database/database.sqlite "pgsql:host=127.0.0.1;port=5544;dbname=zapleads_migr" zapleads …
docker exec zl-pg pg_dump -U zapleads -d zapleads_migr -Fc --no-owner --no-acl > deploy/oci/backups/zapleads.dump
docker exec <receita-db> pg_dump -U receita -d receita -Fc --no-owner --no-acl > deploy/oci/backups/receita.dump

# 4. Servidor
deploy/oci/deploy.sh <ip> all
```

`data` troca a senha do login de desenvolvimento (`admin@catalogo.test`) por uma aleatória, guardada em `.secrets/dev-admin-password`.

## Releases

```bash
deploy/oci/deploy.sh <ip> code
```

Builda as imagens no próprio VM (arm64, sem registry), recria os containers e roda `migrate --force`. Assets Vite levam `REVERB_APP_KEY` e `APP_DOMAIN` no build: mudou o domínio, rode `code` de novo.

## Depois do primeiro deploy

- WhatsApp (WuzAPI): reconectar cada canal pelo QR em `/empresa`.
- Twilio / Meta: apontar webhooks para `https://<domínio>/webhook/twilio` e `/webhook/whatsapp-cloud`.
- Domínio próprio: DNS A → IP do VM, `make-env.py --domain novo`, `deploy.sh <ip> code`.
- Backups ficam no mesmo disco: copie `/opt/zapleads/backups` para fora (Object Storage tem 20 GB grátis).

## Operação

```bash
ssh -i ~/.ssh/zapleads_oci ubuntu@<ip>
cd /opt/zapleads/app
DC="docker compose -f deploy/oci/docker-compose.yml --env-file /opt/zapleads/.env"
$DC ps
$DC logs -f --tail 100 app worker-default
$DC exec app php artisan operations:health
$DC exec app php artisan tinker
```

Escala: no mesmo VM, `WORKERS_DEFAULT` / `FPM_MAX_CHILDREN` (o `deploy.sh` calcula pela RAM). Para mais VMs: mover `storage/app` para object storage e apontar `DB_HOST`/`REDIS_HOST` para este.
