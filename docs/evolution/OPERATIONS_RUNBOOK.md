# Runbook Operacional — Backups, Restauração e Incidentes

## 1. Backups e Verificação de Integridade

### Backup a quente (SQLite)
```bash
php scripts/backup-sqlite.php database/database.sqlite /caminho/protegido/backup-$(date +%Y%m%d-%H%M).sqlite
```

### Verificação automática de integridade
```bash
php artisan operations:manage backup-verify --arquivo=/caminho/protegido/backup-YYYYMMDD-HHMM.sqlite
```
Confirma `PRAGMA integrity_check = ok` e contagem de tabelas sem tocar no banco ativo.

### Teste periódico de restauração (ambiente isolado)
1. Copiar o último backup para arquivo isolado (`/tmp/restore-test.sqlite`).
2. Executar `php artisan operations:manage backup-verify --arquivo=/tmp/restore-test.sqlite`.
3. Validar contagens críticas (`empresas`, `users`, `leads`, `conversations`, `agents`, `usage_records`, `audit_logs`) em modo somente leitura:
   ```bash
   DB_CONNECTION=sqlite DB_DATABASE=/tmp/restore-test.sqlite php artisan operations:manage status
   ```
4. Remover o arquivo temporário `/tmp/restore-test.sqlite` após o teste.

## 2. Procedimentos de Incidente e Kill Switch

### Contenção imediata (sem deploy)
- **Por tenant (isolado)**:
  ```bash
  php artisan operations:manage kill-switch-ativar --empresa=<ID> --motivo="Incidente #123"
  ```
  Ou via painel `/operacoes` (owner/admin) ou `/admin/operacoes` (superadmin).
  Efeito imediato: interrompe `AgentEngine` (fallback seguro para legado), `AgentDelegationService`, `ToolExecutor` e `WorkflowEngine` apenas para aquela empresa, com registro imutável em `audit_logs`.
- **Global por escopo (`all`, `agent_engine`, `delegations`, `tools`, `workflows`)**:
  ```bash
  php artisan operations:manage kill-switch-ativar --scope=agent_engine --motivo="Erro de provedor IA"
  ```
- **Retomada após mitigação**:
  ```bash
  php artisan operations:manage kill-switch-desativar --empresa=<ID>
  # ou global:
  php artisan operations:manage kill-switch-desativar --scope=agent_engine
  ```

### Recuperação de fila (`failed_jobs`)
1. Simular (dry-run) antes de reenfileirar:
   ```bash
   php artisan operations:manage recover-queue --limit=20 --dry-run
   ```
2. Executar recuperação controlada (auditada em `audit_logs`):
   ```bash
   php artisan operations:manage recover-queue --limit=20
   ```

### Observabilidade e auditoria
- Snapshot global: `php artisan operations:manage status` ou `/admin/operacoes` (superadmin).
- Snapshot por marca: `/marca/{brand}/painel` (admin de marca — apenas empresas autorizadas).
- Snapshot por tenant: `php artisan operations:manage status --empresa=<ID>` ou `/operacoes` (admin/operador com RBAC).
- Todos os logs em `audit_logs` passam por `LogRedactor::redactPii()` (redige tokens, chaves, e-mails, telefones, CPF e CNPJ) e são imutáveis (`updating`/`deleting` bloqueados).

## 3. Faturamento e Uso Idempotente
- Registros em `usage_records` usam chave única `(empresa_id, idempotency_key)` para evitar dupla contagem em retries.
- `billing_type = implantation` (implantação única) é mantido separado de `subscription`/`overage` e não consome franquias mensais em `tenant_quotas`.
- Nenhuma cobrança externa real é disparada sem aprovação explícita.
