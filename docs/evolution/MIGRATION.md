# Estratégia de Migração e Rollback

## 1. Migrations Aditivas Criadas

1. `database/migrations/2026_12_14_000001_create_agents.php`
   - Cria tabelas `agents`, `agent_versions` e `agent_runs`.
   - Adiciona coluna `empresas.agent_engine_ativo` (`boolean`, default `false`).
   - Reversível via `down()` sem afetar dados legados.
2. `database/migrations/2026_12_14_000002_create_empresa_users.php`
   - Cria tabela `empresa_users` (`empresa_id`, `user_id`, `role`, unique `(empresa_id, user_id)`).
   - Não altera nem remove `empresas.user_id`.
   - Reversível via `down()`.
3. `database/migrations/2026_12_14_000003_create_brands_and_domains.php`
   - Cria tabelas `brands` e `domains`.
   - Adiciona colunas opcionais `empresas.brand_id` e `empresas.modulos_habilitados`.
   - Reversível via `down()`.
4. `database/migrations/2026_12_14_000004_create_integrations_and_tools.php`
   - Cria tabelas `integrations`, `tools`, `agent_tools`, `tool_runs` e `approval_requests`.
   - Reversível via `down()`.
5. `database/migrations/2026_12_14_000005_create_workflows_knowledge_and_templates.php`
   - Cria tabelas `workflows`, `workflow_versions`, `workflow_runs`, `knowledge_bases`, `documents`, `document_chunks`, `solution_templates`, `custom_field_definitions` e `custom_field_values`.
   - Reversível via `down()`.
6. `database/migrations/2026_12_14_000006_create_multiagent_and_operations.php`
   - Estende `agent_runs` (`parent_run_id`, `depth`, `root_correlation_id`, `modelo`, `custo_usd`) e cria `agent_delegations`, `brand_users`, `audit_logs`, `usage_records` e `tenant_quotas`.
   - Reversível via `down()`.
7. `database/migrations/2026_12_14_000007_add_agent_prospecting_flag.php`
   - Adiciona coluna `empresas.agent_prospecting_ativo` (`boolean`, default `false`) para habilitar de forma opt-in o `ProspectingAgentAdapter`.
   - Reversível via `down()`.

Nenhuma migration destrutiva ou fase `contract` foi executada.

## 2. Sequência Segura (Expand -> Backfill -> Validate)

```bash
# 1. Backup antes de aplicar em ambiente com dados reais (exemplo SQLite)
php scripts/backup-sqlite.php database/database.sqlite /caminho/protegido/backup.sqlite

# 2. Expand (migrations aditivas)
php artisan migrate --force

# 3. Dry-run do backfill de memberships
php artisan tenancy:backfill-memberships --dry-run

# 4. Backfill idempotente em lotes (pode ser reexecutado com segurança)
php artisan tenancy:backfill-memberships --chunk=200
```

Validações obrigatórias após o backfill:
- Confirmar que `Bloqueados: 0` (ou revisar manualmente quaisquer empresas listadas antes de qualquer fase futura).
- Confirmar que a contagem de `empresa_users` com `role = 'owner'` corresponde ao número de `empresas` válidas.

## 3. Ativação Controlada do Motor de Agentes (Piloto)

Por padrão (`AGENT_ENGINE_ENABLED=false` e `empresas.agent_engine_ativo=false`), o sistema mantém 100% do comportamento legado.

Para ativar em uma empresa piloto:
```bash
# Criar agente rascunho clonando ai_persona atual da empresa
php artisan agents:manage criar <empresa_id>

# (Opcional) Atualizar rascunho com arquivo JSON validado
php artisan agents:manage rascunho <empresa_id> --arquivo=agente.json

# Publicar versão imutável
php artisan agents:manage publicar <empresa_id>

# Ativar para a empresa piloto (requer AGENT_ENGINE_ENABLED=true no .env)
php artisan agents:manage ativar <empresa_id>
```

## 4. Plano de Rollback

- **Rollback de comportamento (imediato, sem downtime)**:
  - White label / domínios: definir `WHITE_LABEL_ENABLED=false` (padrão) ou desativar domínio específico com `php artisan domains:manage desativar --host=<hostname>`.
  - Agentes (global): definir `AGENT_ENGINE_ENABLED=false` (e recarregar config/workers). Todas as empresas voltam imediatamente para `AIService::gerarMensagem()`.
  - Agentes (por empresa): `php artisan agents:manage desativar <empresa_id>`.
  - Agentes (por versão): `php artisan agents:manage rollback <empresa_id> --versao=<N>`.
- **Rollback de schema (somente se necessário e sem dependência em produção)**:
  - `php artisan migrate:rollback --step=7` (validado em banco SQLite isolado).
- Desativar a flag não perde eventos nem duplica envios: mensagens recebidas continuam entrando pelo `InboundMessageService` e sendo enviadas uma única vez pelo `AutoRespondJob`.
