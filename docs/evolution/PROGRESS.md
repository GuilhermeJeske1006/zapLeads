# Progresso e Relatórios por Fase

## Resumo de Status

| Fase | Status | Gate / Aceite |
|---|---|---|
| Fase 0 — Auditoria e baseline | Concluída | Baseline documentado, matriz criada, 4 falhas preexistentes isoladas e registradas |
| Fase 1 — Compatibilidade e isolamento multi-tenant | Concluída (P0) | `TenantContext`, `SetTenantContext`, `empresa_users`, backfill idempotente, `#[Locked]`, cache segregado e 30/30 testes de isolamento passando |
| Fase 2 — White label e domínios personalizados | Concluída (P0) | `brands`, `domains`, `BrandConfig`, `DomainService` (DNS + TLS), `ResolveDomain`, `EnsureDomainAccess`, menus/branding por host e 8/8 testes passando |
| Fase 3 — Motor genérico de agentes | Concluída (P0 atendimento) | `AgentEngine` sob feature flag dupla, versões imutáveis + rollback, handoff, fallback legado, CLI `agents:manage` e 32/32 testes passando |
| Fase 4 — Canais e integrações | Concluída (P0) | `IntegrationHub`, `ToolExecutor`, `SafeHttp::request()`, JSON Schema, SSRF/redirect/DNS-rebinding, idempotência, aprovação humana e 6/6 testes passando |
| Fase 5 — Workflows, conhecimento e templates | Concluída (P1) | `WorkflowEngine` (checkpoints/espera/handoff/limites), `KnowledgeService` (pré-filtro/retenção), `TemplateCatalog` + `TenantProvisioner`, `CustomFieldService` e 5/5 testes passando |
| Fase 6 — Colaboração multiagente e operação | Concluída (P2) | `AgentDelegationService` (sem ciclos/profundidade/escalada), `AuditLogger` (imutável + PII redigida), `KillSwitchService`, `UsageLedgerService` (idempotente + implantação separada), `ObservabilityService`, painéis RBAC, `operations:manage`, `OPERATIONS_RUNBOOK.md` e 7/7 testes passando |

---

## Relatório — Fase 0 (Auditoria e Baseline)
- **Objetivo**: Mapear a stack real, o fluxo de prospecção, contratos existentes, riscos de tenancy e registrar baseline de testes.
- **Fatos descobertos**: Stack Laravel 12 + Livewire 4 + Anthropic SDK + WuzAPI/Twilio + Cashier Stripe; `Empresa` já isola quase todas as tabelas; `SafeHttp`, `UsageMeter`, `WhatsAppProvider` e `Conversation::requestHuman()` já existem e podem ser reaproveitados. Encontrados 10 componentes Livewire sem `#[Locked]` em `public Empresa $empresa` e chave de cache não segregada em `AIService::sugerirCampanha()`.
- **Arquivos criados**: `docs/evolution/AUDIT.md`, `ARCHITECTURE.md`, `BACKLOG.md`, `DECISIONS.md`, `MIGRATION.md`, `PROGRESS.md`.
- **Testes baseline**: `php -d memory_limit=1G vendor/bin/phpunit` -> 656 testes (624 ok, 28 skipped por `receita-db` desligado, 4 falhas preexistentes: 2 em `AutonomousFlowTest` por acesso HTTP ao catálogo Overture sem rede; 2 em `SimulatorTest` por horário local 08:08 fora da janela 09:00–18:00).

## Relatório — Fase 1 (Compatibilidade e Isolamento Multi-Tenant)
- **Objetivo**: Introduzir `TenantContext` explícito, fundação aditiva de membership/RBAC (`empresa_users`), endurecer isolamento em Livewire, broadcast e cache.
- **Arquivos alterados/criados**:
  - `database/migrations/2026_12_14_000002_create_empresa_users.php`
  - `app/Models/EmpresaUser.php`, `app/Models/User.php`, `app/Models/Empresa.php`
  - `app/Services/Tenancy/TenantContext.php`, `app/Http/Middleware/SetTenantContext.php`
  - `app/Console/Commands/BackfillTenantMemberships.php`
  - `app/Providers/AppServiceProvider.php`, `bootstrap/app.php`, `routes/channels.php`
  - `app/Services/AIService.php` (cache key segregada em `sugerirCampanha`)
  - `app/Jobs/AutoRespondJob.php` (`TenantContext::runAs`)
  - `#[Locked]` adicionado em 10 componentes Livewire (`SalesMaterials`, `LeadsTable`, `OutreachQueue`, `PipelineBoard`, `WhatsAppTemplates`, `DashboardPanel`, `ProspectingMetrics`, `SalesProfile`, `ProspectingWizard`, `ProdutoManager`)
  - `tests/Feature/TenantIsolationTest.php`
- **Funcionalidades preservadas**: Relação 1:1 `User::empresa()`, onboarding, webhooks, catálogo público e todas as telas Livewire existentes.
- **Evidências de testes**:
  - `php -d memory_limit=1G vendor/bin/phpunit tests/Feature/TenantIsolationTest.php tests/Feature/LivewireTenantIsolationTest.php tests/Feature/WhatsAppServiceTenantTest.php` -> **30 tests, 92 assertions — OK**.
  - `migrate` -> `migrate:rollback --step=2` -> `migrate` validado em SQLite isolado — **OK**.

## Relatório — Fase 3 (Motor Genérico de Agentes — P0 Atendimento)
- **Objetivo**: Extrair o atendimento não-prospect para um motor configurável com versões imutáveis, rollback, auditoria por execução, handoff e fallback seguro, protegido por feature flag dupla e sem tocar na prospecção.
- **Arquivos alterados/criados**:
  - `database/migrations/2026_12_14_000001_create_agents.php`
  - `config/agents.php`
  - `app/Models/Agent.php`, `app/Models/AgentVersion.php`, `app/Models/AgentRun.php`
  - `app/Services/Agents/AgentConfig.php`, `app/Services/Agents/AgentService.php`, `app/Services/Agents/AgentEngine.php`
  - `app/Console/Commands/ManageAgents.php`
  - `app/Jobs/AutoRespondJob.php`, `app/Models/Empresa.php`
  - `tests/Feature/AgentEngineTest.php`
- **Funcionalidades preservadas**: Fluxo de prospecção (`ReplyPlaybook` + `AIService::conduzirProspeccao`), envio único por mensagem, bot legado como padrão quando qualquer uma das duas flags estiver desligada.
- **Evidências de testes**:
  - `php -d memory_limit=1G vendor/bin/phpunit tests/Feature/AgentEngineTest.php tests/Feature/AIServiceTest.php` -> **32 tests, 175 assertions — OK**.
  - Suíte completa pós-alterações (`php -d memory_limit=1G vendor/bin/phpunit`): **673 testes, 2369 asserções** (641 passaram, 28 pulados por `receita-db` desligado, 0 regressões; mesmas 4 falhas preexistentes da baseline em `AutonomousFlowTest` e `SimulatorTest`).

## Relatório — Fase 2 (White Label e Domínios Personalizados — P0)
- **Objetivo**: Suportar múltiplas marcas, temas, módulos e domínios verificados no mesmo deploy com falha segura e isolamento estrito entre tenants.
- **Arquivos alterados/criados**:
  - `config/domains.php`, `database/migrations/2026_12_14_000003_create_brands_and_domains.php`
  - `app/Models/Brand.php`, `app/Models/Domain.php`, `app/Models/Empresa.php`
  - `app/Services/WhiteLabel/{BrandConfig,BrandContext,ModuleRegistry,DomainService,PhpDnsLookup,ManualTlsProvisioner,CloudflareTlsProvisioner}.php`
  - `app/Services/WhiteLabel/Contracts/{DnsLookup,TlsProvisioner}.php`
  - `app/Http/Middleware/{ResolveDomain,EnsureDomainAccess}.php`
  - `app/Console/Commands/ManageDomains.php`
  - `app/Providers/AppServiceProvider.php`, `bootstrap/app.php`, `routes/web.php`
  - `resources/views/layouts/{app,guest}.blade.php`, `resources/views/layouts/partials/nav.blade.php`
  - `tests/Feature/WhiteLabelDomainsTest.php`
- **Funcionalidades preservadas**: Com `WHITE_LABEL_ENABLED=false` (padrão), deploy atual mantém marca, rotas, menus e webhooks 100% inalterados.
- **Evidências de testes**:
  - `php -d memory_limit=1G vendor/bin/phpunit tests/Feature/WhiteLabelDomainsTest.php` -> **8 tests, 87 assertions — OK**.
  - `migrate` -> `migrate:rollback --step=3` -> `migrate` em SQLite isolado — **OK**.
  - Suíte completa pós-Fase 2 (`php -d memory_limit=1G vendor/bin/phpunit`): **681 testes, 2456 asserções** (649 passaram, 28 pulados por `receita-db` desligado, **0 regressões**; mesmas 4 falhas preexistentes da baseline).

## Relatório — Fase 4 (Canais e Integrações — P0)
- **Objetivo**: Implementar Integration Hub com credenciais criptografadas e `ToolExecutor` seguro reutilizando `SafeHttp`, integrando ferramentas tipadas ao `AgentEngine` sem alterar os canais WhatsApp existentes.
- **Arquivos alterados/criados**:
  - `database/migrations/2026_12_14_000004_create_integrations_and_tools.php`
  - `app/Models/{Integration,Tool,ToolRun,ApprovalRequest}.php`, `app/Models/{Agent,Empresa}.php`
  - `app/Support/Net/SafeHttp.php` (`request()` com HTTPS, IP pinning, bloqueio SSRF/redirect)
  - `app/Services/Tools/{IntegrationHub,ToolExecutor,ApprovalService,InternalToolHandler,JsonSchemaValidator,LogRedactor}.php`
  - `app/Services/Agents/{AgentConfig,AgentService,AgentEngine}.php`
  - `tests/Feature/ToolExecutorTest.php`
- **Funcionalidades preservadas**: Provedor WuzAPI, Twilio, webhooks, prospecção e agentes sem ferramentas mantêm comportamento 100% idêntico.
- **Evidências de testes**:
  - `php -d memory_limit=1G vendor/bin/phpunit tests/Feature/ToolExecutorTest.php tests/Feature/AgentEngineTest.php` -> **16 tests, 139 assertions — OK**.
  - `migrate` -> `migrate:rollback --step=4` -> `migrate` em SQLite isolado — **OK**.
  - Suíte completa pós-Fase 4 (`php -d memory_limit=1G vendor/bin/phpunit`): **687 testes, 2518 asserções** (655 passaram, 28 pulados por `receita-db` desligado, **0 regressões**; mesmas 4 falhas preexistentes da baseline).

## Relatório — Fase 5 (Workflows, Conhecimento e Templates — P1)
- **Objetivo**: Implementar workflows versionados persistentes, bases de conhecimento isoladas por tenant, campos personalizados tipados e provisionamento por templates clonáveis sem deploy adicional.
- **Arquivos alterados/criados**:
  - `database/migrations/2026_12_14_000005_create_workflows_knowledge_and_templates.php`
  - `app/Models/{Workflow,WorkflowVersion,WorkflowRun,KnowledgeBase,Document,DocumentChunk,SolutionTemplate,CustomFieldDefinition,CustomFieldValue}.php`
  - `app/Services/Workflows/{WorkflowConfig,WorkflowService,WorkflowEngine}.php`
  - `app/Services/Knowledge/KnowledgeService.php`
  - `app/Services/Templates/{CustomFieldService,TemplateCatalog,TenantProvisioner}.php`
  - `app/Services/Agents/{AgentConfig,AgentService,AgentEngine}.php` (suporte a `base_conhecimento_ids` autorizadas)
  - `tests/Feature/WorkflowsKnowledgeTemplatesTest.php`
- **Funcionalidades preservadas**: Prospecção, canais, atendimento legado e agentes sem base de conhecimento mantêm comportamento 100% inalterado.
- **Evidências de testes**:
  - `php -d memory_limit=1G vendor/bin/phpunit tests/Feature/WorkflowsKnowledgeTemplatesTest.php tests/Feature/AgentEngineTest.php` -> **15 tests, 130 assertions — OK**.
  - `migrate` -> `migrate:rollback --step=5` -> `migrate` em SQLite isolado — **OK**.
  - Suíte completa pós-Fase 5 (`php -d memory_limit=1G vendor/bin/phpunit`): **692 testes, 2571 asserções** (660 passaram, 28 pulados por `receita-db` desligado, **0 regressões**; mesmas 4 falhas preexistentes da baseline).

## Relatório — Fase 6 (Colaboração Multiagente e Operação — P2)
- **Objetivo**: Implementar delegação estruturada entre agentes do mesmo tenant com guardrails estritos, auditoria imutável com PII redigida, observabilidade, kill switch global/por tenant, recuperação de fila, metering idempotente (separando implantação de assinatura), painéis segregados por papel (RBAC) e runbook de backup/restauração/incidentes.
- **Arquivos alterados/criados**:
  - `database/migrations/2026_12_14_000006_create_multiagent_and_operations.php`
  - `app/Models/{AgentDelegation,BrandUser,AuditLog,UsageRecord,TenantQuota}.php`
  - `app/Models/{Agent,AgentRun,Brand,Empresa,User}.php`
  - `app/Services/Agents/{AgentConfig,AgentService,AgentDelegationService,AgentEngine}.php`
  - `app/Services/Operations/{AuditLogger,KillSwitchService,UsageLedgerService,ObservabilityService,RoleAccessService}.php`
  - `app/Services/Tools/{LogRedactor,ToolExecutor}.php`, `app/Services/Workflows/WorkflowEngine.php`
  - `app/Http/Controllers/{Admin/OperationsController,BrandPanelController,TenantOperationsController}.php`
  - `resources/views/{admin/operations/index,brand/panel,operations/tenant}.blade.php`, `resources/views/layouts/partials/nav.blade.php`
  - `app/Console/Commands/ManageOperations.php`, `config/agents.php`, `routes/web.php`
  - `docs/evolution/OPERATIONS_RUNBOOK.md`
  - `tests/Feature/MultiAgentAndOperationsTest.php`
- **Funcionalidades preservadas**: Prospecção, canais WhatsApp, Cashier/Stripe, agentes sem delegação, workflows e fluxos legados permanecem 100% intactos por padrão. Nenhuma cobrança externa real foi adicionada.
- **Evidências de testes**:
  - `php -d memory_limit=1G vendor/bin/phpunit tests/Feature/MultiAgentAndOperationsTest.php tests/Feature/AgentEngineTest.php tests/Feature/ToolExecutorTest.php tests/Feature/WorkflowsKnowledgeTemplatesTest.php tests/Feature/WhiteLabelDomainsTest.php tests/Feature/TenantIsolationTest.php` -> **43 tests, 390 assertions — OK**.
  - `migrate` -> `migrate:rollback --step=6` -> `migrate` em SQLite isolado — **OK**.
  - Suíte completa pós-Fase 6 (`php -d memory_limit=1G vendor/bin/phpunit`): **699 testes, 2656 asserções** (669 passaram, 28 pulados por `receita-db` desligado, **0 regressões**; apenas as 2 falhas preexistentes da baseline em `AutonomousFlowTest` por falta de rede no sandbox).

## Relatório — Painel Livewire CRUD (Plataforma IA & Domínios)
- **Objetivo**: Entregar gestão visual Livewire com `#[Locked]`, RBAC e auditoria para agentes, integrações/ferramentas/aprovações, workflows, bases de conhecimento e marcas/domínios white label.
- **Arquivos criados/alterados**:
  - `app/Livewire/Platform/{AgentsManager,IntegrationsManager,WorkflowsManager,KnowledgeManager,DomainsManager}.php`
  - `resources/views/livewire/platform/{agents-manager,integrations-manager,workflows-manager,knowledge-manager,domains-manager}.blade.php`
  - `resources/views/platform/studio.blade.php`, `resources/views/admin/domains/index.blade.php`
  - `routes/web.php` (`/plataforma`, `/admin/dominios`), `resources/views/layouts/partials/nav.blade.php`
  - `tests/Feature/PlatformStudioLivewireTest.php`
- **Evidências de testes**:
  - `php -d memory_limit=1G vendor/bin/phpunit tests/Feature/PlatformStudioLivewireTest.php tests/Feature/MultiAgentAndOperationsTest.php tests/Feature/AgentEngineTest.php tests/Feature/ToolExecutorTest.php tests/Feature/WorkflowsKnowledgeTemplatesTest.php tests/Feature/WhiteLabelDomainsTest.php tests/Feature/TenantIsolationTest.php` -> **47 tests, 411 assertions — OK**.
  - Suíte completa (`php -d memory_limit=1G vendor/bin/phpunit`): **703 testes, 2677 asserções** (673 passaram, 28 pulados por `receita-db` desligado, **0 regressões**; mesmas 2 falhas preexistentes em `AutonomousFlowTest`).

## Relatório — Extensões P1 (Tenant Switcher, Membros RBAC, `domains:refresh` e WhatsApp Cloud API)
- **Objetivo**: Fechar os itens P1 pendentes do backlog: troca segura de tenant ativo na sessão + gestão de membros/RBAC, monitoramento periódico de drift DNS/TLS e adaptador independente para WhatsApp Cloud API oficial.
- **Arquivos criados/alterados**:
  - `app/Http/Controllers/TenantSwitchController.php`, `app/Http/Middleware/SetTenantContext.php`, `app/Models/User.php` (`accessibleEmpresas()`)
  - `app/Livewire/Platform/MembersManager.php`, `resources/views/livewire/platform/members-manager.blade.php`, `resources/views/platform/studio.blade.php`, `resources/views/layouts/partials/nav.blade.php`
  - `app/Console/Commands/RefreshDomains.php`, `routes/console.php` (`domains:refresh` horário)
  - `app/Services/WhatsApp/WhatsAppCloudProvider.php`, `app/Models/WhatsAppChannel.php` (`PROVIDER_CLOUD`), `config/services.php`
  - `routes/web.php`, `tests/Feature/P1PlatformExtensionsTest.php`
- **Funcionalidades preservadas**: `WuzapiProvider` permanece como provedor padrão sem migração automática de números; usuários single-tenant não têm alteração visual na sidebar; domínios vinculados a tenant continuam bloqueando troca para outra empresa.
- **Evidências de testes**:
  - `php -d memory_limit=1G vendor/bin/phpunit tests/Feature/P1PlatformExtensionsTest.php tests/Feature/PlatformStudioLivewireTest.php tests/Feature/MultiAgentAndOperationsTest.php tests/Feature/AgentEngineTest.php tests/Feature/ToolExecutorTest.php tests/Feature/WorkflowsKnowledgeTemplatesTest.php tests/Feature/WhiteLabelDomainsTest.php tests/Feature/TenantIsolationTest.php` -> **51 tests, 451 assertions — OK**.
  - `npm run build` (Vite) -> **OK** (1.25s).
  - Suíte completa (`php -d memory_limit=1G vendor/bin/phpunit`): **707 testes, 2717 asserções** (677 passaram, 28 pulados por `receita-db` desligado, **0 regressões**; mesmas 2 falhas preexistentes em `AutonomousFlowTest`).

## Relatório — Fechamento Técnico (Cloud API E2E, Adaptador de Prospecção, Agendamentos e Templates/Campos UI)
- **Objetivo**: Concluir os itens técnicos P1 restantes do backlog e fechar o ciclo operacional sem alterar o comportamento legado padrão: conectar WhatsApp Cloud API de ponta a ponta, entregar adaptador opcional de prospecção sob feature flag dedicada, agendar retomada de workflows e expurgo de conhecimento, e disponibilizar gestão Livewire de Templates & Campos Personalizados no `/plataforma`.
- **Arquivos criados/alterados**:
  - `app/Models/WhatsAppChannel.php`, `app/Services/WhatsAppService.php`, `app/Http/Controllers/WebhookController.php`, `routes/web.php` (WhatsApp Cloud API E2E: envio por provedor do canal + `GET/POST /webhook/whatsapp-cloud` com verificação Meta, HMAC `X-Hub-Signature-256`, deduplicação e isolamento de tenant em status)
  - `database/migrations/2026_12_14_000007_add_agent_prospecting_flag.php`, `config/agents.php`, `app/Models/{Agent,AgentRun,Empresa}.php`, `app/Services/Agents/ProspectingAgentAdapter.php`, `app/Jobs/AutoRespondJob.php`, `app/Console/Commands/ManageAgents.php`, `app/Livewire/Platform/AgentsManager.php`, `resources/views/livewire/platform/agents-manager.blade.php`
  - `app/Models/WorkflowRun.php` (relação `empresa()` corrigida), `app/Services/Workflows/WorkflowEngine.php` (`TenantContext::runAs`), `app/Console/Commands/{ResumeDueWorkflows,PurgeExpiredKnowledge}.php`, `routes/console.php`
  - `app/Services/Templates/TenantProvisioner.php` (`applyToExistingTenant()` não destrutivo + guarda contra violação de `empresas.user_id` único), `app/Livewire/Platform/TemplatesAndFieldsManager.php`, `resources/views/livewire/platform/templates-and-fields-manager.blade.php`, `resources/views/platform/studio.blade.php`
  - `tests/Feature/EvolutionCompletionTest.php`
  - `docs/evolution/{BACKLOG,MIGRATION,DECISIONS,PROGRESS}.md`
- **Funcionalidades preservadas**: Prospecção legada 100% ativa por padrão (`AGENT_PROSPECTING_ENABLED=false` e `empresas.agent_prospecting_ativo=false`), WuzAPI permanece como provedor padrão sem migração de números, templates nunca sobrescrevem customizações existentes em produção.
- **Evidências de testes**:
  - `php -d memory_limit=1G vendor/bin/phpunit tests/Feature/EvolutionCompletionTest.php tests/Feature/P1PlatformExtensionsTest.php tests/Feature/PlatformStudioLivewireTest.php tests/Feature/MultiAgentAndOperationsTest.php tests/Feature/AgentEngineTest.php tests/Feature/ToolExecutorTest.php tests/Feature/WorkflowsKnowledgeTemplatesTest.php tests/Feature/WhiteLabelDomainsTest.php tests/Feature/TenantIsolationTest.php` -> **56 tests, 508 assertions — OK**.
  - `migrate` -> `migrate:rollback --step=7` -> `migrate` em SQLite isolado — **OK**.
  - Homologação isolada em cópia a quente de `database/database.sqlite` (`/tmp/pilot-homolog.sqlite`): `backup-sqlite.php` + `operations:manage backup-verify` (`PRAGMA integrity_check = ok`, 45 tabelas) + `migrate --force` (7/7 migrations aditivas OK) + `tenancy:backfill-memberships --dry-run` e execução real (`Empresas: 1 | Criados: 1 | Já existentes: 0 | Bloqueados: 0`) + `operations:manage status` — **OK**.
  - `npm run build` (Vite) -> **OK** (1.16s).
  - Suíte completa (`php -d memory_limit=1G vendor/bin/phpunit`): **712 testes, 2774 asserções** (682 passaram, 28 pulados por `receita-db` desligado, **0 regressões**; mesmas 2 falhas preexistentes em `AutonomousFlowTest` por falta de rede no sandbox).

## Relatório — Ativação do Piloto Local e Higiene Operacional (14/12/2026)
- **Objetivo**: Executar a sequência segura de migração local (`docs/evolution/MIGRATION.md`), classificar falhas históricas de fila, ativar o piloto local do `AgentEngine` e sincronizar a documentação de arquitetura.
- **Ações executadas**:
  - Backup SQLite local verificado em `/tmp/backup-evolution-20261214.sqlite` (`PRAGMA integrity_check = ok`, 70 tabelas).
  - Backfill de memberships executado em `database/database.sqlite` (`php artisan tenancy:backfill-memberships --chunk=200` → `Empresas: 1 | Criados: 1 | Já existentes: 0 | Bloqueados: 0`; validado `empresas=1`, `owners=1`).
  - Piloto local do `AgentEngine` ativado na `empresa_id=2`: `Agente #1 (atendimento)` criado a partir da persona legada, versão `1` publicada, `empresas.agent_engine_ativo=true` e `AGENT_ENGINE_ENABLED=true` no `.env` local (`AGENT_PROSPECTING_ENABLED=false` e `WHITE_LABEL_ENABLED=false` mantidos no padrão para preservar a prospecção e evitar bloqueio de túneis ngrok locais).
  - Triagem dos `15` registros em `failed_jobs` (`#5` a `#19`): todos são `App\Jobs\SendWhatsAppMessageJob` históricos de 29/04 a 05/05/2026 (`WhatsApp API returned failure`); **não foram reenfileirados** para evitar disparos indevidos de mensagens antigas.
  - Diagrama e tabela de módulos atualizados em `docs/evolution/ARCHITECTURE.md`.

## Relatório — Validação E2E Playwright e Fechamento Final (14/12/2026)
- **Objetivo**: Validar no navegador real (Playwright + Chromium) todas as telas novas, corrigir achados e fechar os últimos acabamentos técnicos do plano (lock por conversa, tokens reais de tema white label e console completo de `/admin/operacoes` + quotas/implantação sem cobrança externa).
- **Achados E2E corrigidos (`8197350`)**:
  - `app/Livewire/Platform/IntegrationsManager.php` e `resources/views/livewire/platform/integrations-manager.blade.php`: corrigida constante inexistente `Integration::AUTH_HEADER` → `Integration::AUTH_API_KEY` (`api_key`) + campo de header customizado.
  - `resources/views/livewire/dashboard/dashboard-panel.blade.php`: oculto `<livewire:dashboard.prospecting-metrics>` quando o módulo `prospeccao` não está habilitado no `BrandContext`.
- **Acabamentos finais entregues**:
  - **Concorrência por conversa**: lock segregado por tenant em `app/Jobs/AutoRespondJob.php` (`Cache::lock($tenants->cacheKey("auto_respond:conv:{$id}"))`) com TTL e espera configuráveis em `config/agents.php`.
  - **White label visual completo**: aplicação de `--brand-primary`, `--brand-bg`, `data-theme="light"` e links escapados de suporte/termos em `resources/views/layouts/guest.blade.php`, `resources/views/layouts/app.blade.php` e `resources/views/components/primary-button.blade.php`.
  - **Console operacional `/admin/operacoes` e `/operacoes`**: formulários de kill switch global/por tenant, recuperação de fila (`dry-run` + controlado) e gestão auditada de franquias/implantação (`POST /admin/operacoes/quotas` em `Admin\OperationsController::updateQuota`, sem cobrança externa real), com exibição de limites e alertas em `/operacoes`.
- **Evidências de testes**:
  - **Playwright E2E** (ambiente isolado `127.0.0.1:8099` + `marca-b.localhost:8099`): **34/34 asserções OK**, `0` page errors, `0` HTTP 5xx, `0` overflow horizontal em `1440px`, `768px` e `390px`.
  - **Suíte da plataforma + regressão core**: `106 tests, 679 assertions — OK`.
  - **Vite build**: `npm run build` — **OK** (`939ms`).
  - **Suíte completa do repositório**: **717 testes, 2800 asserções** (`687` passaram, `28` pulados por `receita-db` desligado, **0 regressões**; mesmas 2 falhas preexistentes da baseline em `AutonomousFlowTest` por falta de rede no sandbox).

## Riscos, Pendências e Próximo Passo
- **Riscos**: Baixo; todas as entregas P0, P1 e P2 estão 100% concluídas, aditivas, isoladas por feature flag e reversíveis (`agents:manage desativar 2` ou `AGENT_ENGINE_ENABLED=false`).
- **Pendência única fora do escopo técnico (sob aprovação comercial explícita)**:
  1. Integração de cobrança automática real (excedentes/implantação) com gateway de pagamento (proibida sem aprovação explícita).
- **Próximo passo recomendado**: Monitorar as primeiras execuções do piloto local (`operations:manage status --empresa=2` e `/operacoes`) e, quando aprovado comercialmente, avançar para homologação em ambiente de staging/produção conforme `docs/evolution/MIGRATION.md` e `docs/evolution/OPERATIONS_RUNBOOK.md`.
