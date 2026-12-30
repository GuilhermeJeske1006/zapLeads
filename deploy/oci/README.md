# Deploy em produção (Hostinger VPS ou Oracle Cloud)

Um VM Linux roda a pilha inteira em Docker Compose. Serve um VPS da Hostinger (KVM 1/2, x86_64) ou o
Always Free da Oracle (Ampere A1, arm64); o `deploy.sh` dimensiona memória e processos pela RAM:

| RAM | Exemplo | Postgres | php-fpm | workers default + enrichment |
|---|---|---|---|---|
| < 6 GB | Hostinger KVM 1 (4 GB) | 512 MB | 6 | 2 + 1 |
| < 12 GB | Hostinger KVM 2 (8 GB), OCI A1 2/12 | 1 GB | 10 | 3 + 1 |
| 12–19 GB | — | RAM/6 | 12 | 4 + 2 |
| ≥ 20 GB | OCI A1 4/24 | RAM/6 | 24 | 6 + 2 |

Serviços:

| Serviço | O que faz |
|---|---|
| `web` | Caddy: HTTPS automático (Let's Encrypt), arquivos estáticos, PHP via FastCGI, WebSocket `/app/*` → Reverb. Porta interna `:8081` só aceita `/webhook/*` (WuzAPI → app). |
| `app` | php-fpm 8.4 (opcache + JIT) |
| `reverb` | WebSockets do chat/progresso |
| `scheduler` | `schedule:work` |
| `worker-default` (×2 a ×6) | fila `default`: respostas do bot, envios, rascunhos |
| `worker-enrichment` (×1 ou ×2) | `default,enrichment` |
| `worker-receita` | import mensal da Receita (horas); não sobe com `RECEITA_AUTO_IMPORT=false` |
| `postgres` | bancos `zapleads`, `receita` e `wuzapi` |
| `redis` | cache, sessão, locks |
| `wuzapi` | gateway WhatsApp (asternic/wuzapi, commit fixo) |

Só o Caddy publica portas (80/443). A fila continua `database` (o painel de operações conta `jobs`/`failed_jobs`).

## Arquivos

- `oci-launch.sh` — roda no **Cloud Shell** da OCI: cria VCN/subnet/regras (22, 80, 443 tcp, 443 udp) e tenta criar o VM até ter capacidade (4 OCPU/24 GB, senão 2/12). Log em `~/zl-launch.log`.
- `cloud-init.sh` — preparo do Ubuntu 22.04/24.04 (Docker, firewall, swap 4 GB, cron de backup). Executado por `deploy.sh setup`. Usa o Docker que já vier na imagem.
- `make-env.py` — gera `.secrets/production.env` a partir do `.env` local (mantém `APP_KEY` e chaves de integração, gera senhas de banco/Redis/Reverb). `--no-imports`: VM pequeno, imports mensais rodam nesta máquina.
- `autodeploy.sh` — roda no VM pelo timer: deploy de cada push na `main`. `sizing.sh` e `rsync-excludes.txt` são compartilhados com o `deploy.sh`.
- `deploy.sh` — `setup`, `code` (sincroniza, builda no VM, sobe, migra), `data` (restaura dumps e arquivos, uma vez só), `receita` e `places` (copias mensais geradas nesta máquina).
- `sqlite-to-pgsql.php` — copia o SQLite local para um Postgres já migrado.
- `backup.sh` — dump diário 03:10 (`zapleads`, `wuzapi` + arquivos), 14 dias em `/opt/zapleads/backups`.

`.secrets/` e `backups/` não vão para o git.

`<host>` é `usuario@ip`; só o IP vira `ubuntu@ip` (OCI). Na Hostinger: `root@<ip>`.

## Primeiro deploy na Hostinger (KVM 1 / KVM 2)

1. hPanel → VPS: sistema **Ubuntu 24.04** (limpo ou "com Docker"), data center mais próximo (São Paulo).
2. hPanel → VPS → **Chaves SSH**: adicionar o conteúdo de `~/.ssh/zapleads_oci.pub`.
3. Firewall do hPanel: se ativar, liberar 22, 80, 443 tcp e 443 udp. Sem regras, tudo passa.

```bash
python3 deploy/oci/make-env.py --domain app.1-2-3-4.sslip.io --wuzapi-env ~/projetos/wuzapi/.env --no-imports
deploy/oci/deploy.sh root@1.2.3.4 all
```

Com `--no-imports` o servidor não baixa a Receita (≈ 7 GB, horas de CPU) nem roda o DuckDB do Places:
rodam no Mac e sobem prontos (ver "Receita e Places mensais"). Os dumps de dados seguem o passo 3 abaixo.

Upgrade KVM 1 → KVM 2: é na mesma máquina (IP e dados ficam). Depois dele, `deploy.sh root@<ip> code`
para recalcular memória e processos.

## Primeiro deploy na Oracle Cloud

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

`data` troca a senha do login de desenvolvimento (`admin@catalogo.test`) por uma aleatória, guardada em `.secrets/dev-admin-password`. Ele roda uma vez: de novo, sobrescreveria o banco de produção com o dump local, então recusa sem `FORCE=1`.

## Releases

```bash
deploy/oci/deploy.sh <ip> code
```

Builda as imagens no próprio VM (arm64 ou x86_64, sem registry), recria os containers e roda `migrate --force`. Num VM de 1 vCPU o build leva uns 10–15 min. Vai o código commitado (HEAD, registrado em `/opt/zapleads/app/REVISION`); alterações sem commit ficam de fora, a menos que se use `DEPLOY_WORKTREE=1`. Assets Vite levam `REVERB_APP_KEY` e `APP_DOMAIN` no build: mudou o domínio, rode `code` de novo.

## Deploy automático a cada push

```bash
deploy/oci/deploy.sh root@<ip> autodeploy     # uma vez
```

O VM confere o GitHub a cada minuto (timer `zapleads-autodeploy`) e, quando a `main` muda, faz o mesmo
que `deploy.sh code`: copia o commit, builda, sobe e migra. Começa do que já está no GitHub: só o próximo
push dispara. Um commit que falhou não é tentado de novo até o próximo push. O `.env` continua indo só
por `deploy.sh code` (o servidor não tem os segredos no GitHub). Repositório privado: deploy key
somente leitura no GitHub e `REPO_URL=git@github.com:...`.

```bash
ssh root@<ip> tail -f /opt/zapleads/autodeploy.log     # deploys e falhas
ssh root@<ip> systemctl list-timers zapleads-autodeploy
ssh root@<ip> systemctl disable --now zapleads-autodeploy.timer   # desligar
```

## Receita e Places mensais (VM com `--no-imports`)

```bash
# Receita: importar aqui e mandar a cópia (restaura ao lado da atual e troca; precisa de disco para as duas)
docker compose up -d receita-db
php artisan receita:import
docker exec <receita-db> pg_dump -U receita -d receita -Fc --no-owner --no-acl > deploy/oci/backups/receita.dump
deploy/oci/deploy.sh root@<ip> receita

# Places: importar aqui e mandar o arquivo
php artisan places:import
deploy/oci/deploy.sh root@<ip> places
```

## Depois do primeiro deploy

- WhatsApp (WuzAPI): reconectar cada canal pelo QR em `/empresa`.
- Twilio / Meta: apontar webhooks para `https://<domínio>/webhook/twilio` e `/webhook/whatsapp-cloud`.
- Domínio próprio: DNS A → IP do VM, `make-env.py --domain novo`, `deploy.sh <ip> code`.
- Backups ficam no mesmo disco: `deploy.sh <host> backup` copia os dumps para `~/zapleads-backups/vm` nesta máquina (rode toda semana; guarda 60 dias). Na Hostinger, os backups semanais do painel cobrem o disco inteiro.

## Operação

```bash
ssh -i ~/.ssh/zapleads_oci root@<ip>      # OCI: ubuntu@<ip>
cd /opt/zapleads/app
DC="docker compose -f deploy/oci/docker-compose.yml --env-file /opt/zapleads/.env"
$DC ps
$DC logs -f --tail 100 app worker-default
$DC exec app php artisan operations:health
$DC exec app php artisan tinker
```

Escala: VM maior (o `deploy.sh code` recalcula pela RAM). Sinais para subir: buscas lentas, swap sempre em uso, fila acumulando em `operations:health`. Para mais VMs: mover `storage/app` para object storage e apontar `DB_HOST`/`REDIS_HOST` para este.

## Sites extras no mesmo Caddy

Arquivos `*.caddy` em `/opt/osrm/caddy` (ou `CADDY_EXTRA_DIR`) entram no Caddy do `web`. Ficam fora do repositório: hoje é o roteador OSRM da Veddi (container `osrm` na rede `zapleads_default`, dados em `/opt/osrm/data`, recriados por `/opt/osrm/build.sh`). Depois de mudar um arquivo: `docker exec zapleads-web-1 caddy reload --config /etc/caddy/Caddyfile`.
