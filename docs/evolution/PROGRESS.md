# Progresso e Relatórios por Fase

## Plano de evolução da agência v2

Branch `evolucao/zapleads-agencia-v2`, a partir da referência auditada `2f1df965f1b438f37b840fb4a3521942a814dca5`. A suíte da referência passou com 897 testes e 4.515 asserções, e `npm run build` concluiu. Executamos o PHPUnit com `php -d memory_limit=1G vendor/bin/phpunit` porque a configuração local de 128 MiB esgotou memória.

Na referência, os controles de pausa, a publicação versionada e o piloto de atendimento já existiam. Os testes e a leitura dos pontos de entrada confirmaram que o fallback de prospecção após bloqueio, as reservas de cota e escrita feitas tarde demais, o acoplamento de geração e envio, e o escopo incompleto da pausa continuavam vigentes. A eficácia em produção e a escrita verificável no calendário ficaram inconclusivas sem homologação. A sequência abaixo registra a situação após as mudanças.

- **P0.1 concluído em sandbox.** A prospecção distingue configuração desligada, bloqueio e erro de execução. Bloqueio, falta de cota ou erro no adaptador habilitado encerram a execução. A reserva anterior à chamada paga usa lock da empresa e conserva reservas incertas. Passaram 51 testes focados e 898 testes na suíte completa, com 4.520 asserções. Em PostgreSQL, 20 disputas admitiram um único worker cada, sendo dez no limite de execuções e dez no limite financeiro.
- **P0.2 concluído em sandbox.** A resposta gravada serve como outbox. Geração e entrega têm estados próprios, e o worker revalida canal, pausa, opt-out e a mensagem de origem antes do envio. Uma entrega ambígua abre incidente e fica retida para reconciliação. Passaram 119 testes focados e 899 na suíte completa, com 4.524 asserções. Em PostgreSQL e Redis, dez disputas entre dois workers produziram uma chamada simulada cada. Um worker interrompido depois da chamada gerou incidente sem repetir o envio.
- **P0.3 concluído em sandbox.** O `ToolRun` é reservado antes da escrita e reaproveitado na aprovação. O workflow reserva o início por mensagem e a retomada por checkpoint. Os resultados externos incertos ficam retidos para reconciliação. Passaram 899 testes e 4.525 asserções. Em PostgreSQL e Redis, vinte disputas de escrita e aprovação tiveram um efeito simulado cada. Um timeout após o efeito reteve a repetição. Dez disputas de início e dez de retomada de workflow produziram uma execução por entrada.
- **P0.4 concluído em sandbox.** O gate de release é reavaliado na execução. A liberação disponível cobre atendimento no canal e na versão aprovados. O piloto exige contato de teste e entrada posterior ao início. Campanhas, prospecção autônoma, triggers e escritas de ferramentas em empresas com projeto ficam bloqueados até existir aprovação desses escopos. Empresas sem projeto mantêm o fluxo legado com pausa e kill switches. O reset bloqueou uma resposta que já estava enfileirada. Passaram 133 testes focados e 899 na suíte completa, com 4.531 asserções.
- **P0.5 parcial.** A reserva local revalida lead, vendedor, configuração e sobreposição sob lock da empresa. Uma falha na atualização do iCal impede a reserva mesmo com cache anterior. Vinte disputas em PostgreSQL com intervalos sobrepostos e disponibilidade inicial simulada produziram uma única reserva cada. Ainda faltam `BookingIntent` com aceite explícito, integração OAuth e escrita idempotente com leitura do evento externo. O calendário utilizado pelo responsável e a conta de teste não estavam disponíveis. A jornada Alex e as fases P1 e P2 ficam pendentes pelo critério crítico do plano.

Os cenários externos usaram dados sintéticos e provedores simulados. A execução não enviou mensagens a terceiros, conectou contas reais, ativou automações reais ou fez cobranças. Os fakes exercitam a reação a falhas. A verificação de evento real continua pendente.

A suíte final passou com 900 testes e 4.535 asserções. O build de frontend e `git diff --check` também passaram.

### Arquivos e controles

`git diff 2f1df96..HEAD` mostra o diff da execução. `git diff --name-status 2f1df96..HEAD` lista os arquivos. Os principais pontos de entrada são `AutoRespondJob`, `DeliverAutomatedReplyJob`, `OutboundMessagePolicy`, `ProjectDeployment`, `AgentEngine`, `ToolExecutor`, `WorkflowEngine` e `MeetingService`.

`AGENT_ENGINE_ENABLED` e `empresas.agent_engine_ativo` habilitam conjuntamente o motor de atendimento. `AGENT_PROSPECTING_ENABLED` e `empresas.agent_prospecting_ativo` controlam o adaptador de prospecção. `AGENT_WORKFLOWS_ENABLED` controla o disparo de workflows a partir da conversa. As flags globais continuam desligadas por padrão. A flag de motor não substitui a autorização do projeto e do canal.

`operations:manage kill-switch-ativar --scope=all` interrompe os fluxos automáticos em emergência. Os escopos `agent_engine`, `prospecting`, `tools` e `workflows` permitem bloqueios direcionados. A pausa por empresa segue disponível. O escopo `prospecting` bloqueia os envios automatizados além do atendimento, incluindo os lembretes e retornos que passam pelo mesmo controle.

### Migração, deploy e rollback

- `2026_12_18_000007_add_whatsapp_channel_agent_routing.php` já existia. A aplicação em PostgreSQL limpo falhava tentando remover um índice legado ausente. A remoção agora verifica a existência do índice.
- `2026_12_18_000008_add_automation_reply_state_to_messages.php` adiciona o estado da entrega automática. `2026_12_18_000009_add_source_message_to_workflow_runs.php` adiciona a referência opcional à mensagem de origem e sua restrição de unicidade por workflow.
- As três migrações passaram por aplicação, rollback e reaplicação em PostgreSQL isolado. Um `pg_dump` do sandbox foi restaurado em um segundo banco, com 96 migrações registradas no ponto da cópia.
- Em homologação, faça backup do banco, aplique `php artisan migrate --force`, reinicie workers com `php artisan queue:restart` e confira o scheduler com `php artisan schedule:list`. O scheduler recupera entregas automáticas e escritas de ferramentas interrompidas. Mantenha as flags desativadas para iniciar e habilite somente o tenant e o canal de teste necessários após revisar o release.
- Para voltar o código, pause as operações afetadas. Reconcilie entregas e escritas em andamento e confirme que não há jobs `DeliverAutomatedReplyJob` pendentes antes de remover os workers que os conhecem. Preserve as colunas aditivas durante o rollback do código. Remover essas colunas perde o estado de reconciliação. A reversão de `000007` restaura unicidade entre canais e pode colidir com históricos que hoje coexistem. Verifique os dados e use o backup homologado se for preciso reverter o esquema.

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

## Relatório — Fechamento Operacional de Runtime (Shadow Mode, Workflows no Atendimento, Pós-Aprovação/Reconciliação e Upload KB — 14/12/2026)
- **Objetivo**: Fechar os últimos elos operacionais de runtime e UI do plano de evolução (dispensando cobrança automática externa por decisão do responsável), mantendo 100% do comportamento legado por padrão.
- **Arquivos alterados/criados**:
  - `app/Services/Agents/AgentEngine.php`, `app/Livewire/Platform/AgentsManager.php`, `resources/views/livewire/platform/agents-manager.blade.php` (Simulador Shadow Mode via `AgentEngine::simulate()` para testar rascunhos/versões publicadas sem persistir conversas/runs, sem enviar WhatsApp e sem executar ferramentas ou delegações)
  - `config/agents.php`, `.env.example`, `app/Services/Workflows/WorkflowEngine.php`, `app/Jobs/AutoRespondJob.php`, `app/Livewire/Platform/WorkflowsManager.php`, `resources/views/livewire/platform/workflows-manager.blade.php` (disparo opt-in de workflows `message.received` no atendimento sob `AGENT_WORKFLOWS_ENABLED=false` por padrão + disparo manual autorizado e aprovação humana de runs em `waiting_approval`)
  - `app/Services/Tools/ToolExecutor.php`, `app/Livewire/Platform/IntegrationsManager.php`, `resources/views/livewire/platform/integrations-manager.blade.php` (`executeApproved()` com revalidação de tenant/TTL/SHA-256 + `reconcileAmbiguous()` auditado preservando ou liberando `idempotency_key` + campos completos de ferramentas HTTP no formulário)
  - `app/Livewire/Platform/KnowledgeManager.php`, `resources/views/livewire/platform/knowledge-manager.blade.php` (upload seguro de arquivos `.txt`, `.md`, `.csv`, `.json` até 512 KB com validação UTF-8 e bloqueio de binários/extensões não permitidas)
  - `tests/Feature/PlatformRuntimeCompletionTest.php`
  - `docs/evolution/{ARCHITECTURE,BACKLOG,DECISIONS,PROGRESS}.md`
- **Funcionalidades preservadas**: Prospecção 100% intocada; `AGENT_WORKFLOWS_ENABLED=false` por padrão mantém atendimento legado idêntico; cobrança automática externa mantida fora de escopo conforme orientação.
- **Evidências de testes**:
  - `php -d memory_limit=1G vendor/bin/phpunit tests/Feature/PlatformRuntimeCompletionTest.php` -> **5 tests, 54 assertions — OK**.
  - Suíte completa da plataforma + regressão core -> **111 tests, 733 assertions — OK**.
  - `npm run build` (Vite) -> **OK** (`1.60s`).
  - Suíte completa do repositório (`php -d memory_limit=1G vendor/bin/phpunit`): **722 testes, 2854 asserções** (`692` passaram, `28` pulados por `receita-db` desligado, **0 regressões**; mesmas 2 falhas preexistentes da baseline em `AutonomousFlowTest` por falta de rede no sandbox).

## Relatório — Auditoria e Correção Completa de Fluxos, Telas e UI/UX (14/12/2026)
- **Objetivo**: Percorrer todas as 26 rotas com Playwright + Web Design Reviewer + UI/UX Design Review (WCAG 2.1/2.2), remover telas/componentes obsoletos, corrigir quebras de layout/acessibilidade e fechar os últimos elos de UX nos fluxos reais.
- **Telas removidas / consolidadas / ocultadas**:
  - Removidos componentes órfãos sem uso na UI: `WhatsAppTemplates`, `WhatsAppSenderWizard` e `tests/Feature/WhatsAppTemplatesTest.php`.
  - Removido card obsoleto "Produtos foram movidos" de `resources/views/empresa/edit.blade.php` e copy desatualizada de "realidade aumentada" em `lang/{pt_BR,es}/messages.php`.
  - Ocultadas telas de cobrança (`/assinatura` e `/admin/assinaturas`) do menu atrás da flag `BILLING_UI_ENABLED=false` (padrão em `config/services.php` / `.env.example`, mantendo rotas compatíveis).
  - Consolidada tela de Operações do tenant em `/plataforma?tab=operacoes` (via partial `resources/views/operations/partials/tenant-overview.blade.php`, eliminando duplicação de nome na sidebar e mantendo `/operacoes` compatível).
- **Correções P0/P1 e melhorias aplicadas**:
  - **Chat (`/chat`)**: corrigido colapso vertical no desktop (`h-[calc(100vh-7.5rem)]`, altura real validada em `680px`) e quebra crítica no mobile (`master-detail` responsivo + botão Voltar + `TenantContext` em `ChatPanel`).
  - **Echo em rotas públicas**: `resources/js/bootstrap.js` só inicializa WebSocket Reverb quando `meta[name="app-authenticated"]` está presente (`0` erros de console em `/login` e `/onboarding/conta`).
  - **Layout e performance**: removido `@stack('scripts')` duplicado em `dashboard/index.blade.php`; Leaflet carregado sob demanda apenas em Dashboard, Leads e Prospecção; completado tema claro (`html[data-theme="light"]`); compactada sidebar com contraste WCAG `text-gray-400`.
  - **Acessibilidade e prevenção de erros**: `68 → 0` inputs sem `<label>` programático, `h1` presente em desktop/mobile, confirmações (`wire:confirm`/`confirm`) em todas as ações destrutivas (Kill Switch, Pausar, Excluir, Desativar domínio), estados `wire:loading` e tradução de badges técnicos para PT-BR.
  - **Aviso de conflito**: banner explícito em `/empresa` quando `agent_engine_ativo=true` direcionando para `/plataforma?tab=agentes`.
- **Elos funcionais adicionados**:
  - Links diretos para o Painel da Marca (`/marca/{brand}/painel`) na sidebar (para `BrandUser`), em `/admin/operacoes` e em `/admin/dominios`.
  - Campos Personalizados tipados exibidos e editáveis no Dossiê do Lead (`LeadDossier`) e no Chat (`ChatPanel`).
  - Histórico recente de execuções (`AgentRun`) na aba Agentes (`AgentsManager`).
  - CRUD completo na Plataforma: edição de marcas + vínculo marca→empresa (`DomainsManager`), pausar integração/ferramenta + desvincular agente-ferramenta (`IntegrationsManager`), presets clicáveis + pausar workflow (`WorkflowsManager`), excluir base + expurgar expirados (`KnowledgeManager`) e cadastro/remoção de canal oficial **WhatsApp Cloud API (Meta)** na UI de `/empresa#whatsapp` (`WhatsAppChannels`).
- **Evidências de testes e revalidação**:
  - `npm run build` (Vite) -> **OK** (`2.00s`).
  - Suíte completa do repositório (`php -d memory_limit=1G vendor/bin/phpunit`): **716 testes, 2856 asserções** (`686` passaram, `28` pulados por `receita-db` desligado, **0 regressões**; mesmas 2 falhas preexistentes da baseline em `AutonomousFlowTest`).
  - Revalidação Playwright pós-correção em ambiente isolado: `0` erros 5xx/JS, `0` erros de console em rotas públicas, `0` overflow horizontal (desktop e mobile), `0` inputs sem `<label>`, `0` ações destrutivas sem confirmação, `/chat` em `680px` no desktop e responsivo no mobile.

## Relatório — Homologação Completa da Veddi (`empresa_id = 2` — 14/12/2026)
- **Objetivo**: Provisionar e homologar a **Veddi** como primeiro tenant real na plataforma (sem fork e sem regras de cliente no núcleo), validando marca, domínio de homologação, base de conhecimento verificada, campos personalizados, agentes supervisor/especialista, workflows determinísticos, rollback, kill switch e interface real no Playwright.
- **Provisionamento executado na `Empresa #2`** (backup prévio verificado em `/tmp/backup-pre-homolog-veddi-20261214.sqlite`):
  - `Brand #1 (veddi)` + `BrandUser` admin + `Domain #1 (veddi.localhost, pending)`.
  - `KnowledgeBase #1` (*Veddi — Comercial & Pós-Venda*, 39 chunks de `veddi.json`, `pos-venda-veddi/SKILL.md` e `ROTEIRO_POS_VENDA_VEDDI.md`).
  - `Agent #1` (*Atendimento Veddi*, v2 publicada, v1 preservada para rollback) + `Agent #2` (*Especialista Pós-Venda Veddi*, v1 publicada) + ferramentas internas `search_contacts` e `handoff`.
  - `Workflow #1` (*Triagem Crítica Veddi*, `message.received` v1) + `Workflow #2` (*Acompanhamento Pós-Venda Veddi*, `manual` v1) + `5` campos personalizados tipados.
  - `empresas.agent_prospecting_ativo` ajustado para `false` (prospecção legada 100% preservada).
- **Evidências**:
  - Bateria funcional em cópia isolada do banco real: **12/12 cenários aprovados** (KB preços/Keeta/cancelamento, isolamento cross-tenant KB/Shadow, Shadow Mode v2, workflows de crise/cancelamento/pós-venda, rollback v2→v1→v2 e kill switch).
  - Playwright E2E na cópia isolada da Veddi: **7/7 telas** (`200 OK`, `0` erros, `0` overflow) + busca interativa na KB aprovada.
  - Relatório completo e pendências reais de go-live (`operacao_pausada_at`, canais WhatsApp desconectados e confirmações comerciais) documentados em `docs/evolution/HOMOLOGACAO_VEDDI.md`.

## Riscos, Pendências e Próximo Passo
- **Riscos**: Baixo; todas as entregas são aditivas, isoladas por feature flag (`AGENT_ENGINE_ENABLED`, `AGENT_PROSPECTING_ENABLED`, `AGENT_WORKFLOWS_ENABLED`, `WHITE_LABEL_ENABLED`) e reversíveis sem downtime.
- **Pendências técnicas**: Nenhuma — todo o escopo técnico de `docs/PLANO_EVOLUCAO_BOT.md` está concluído (cobrança automática externa explicitamente dispensada).
- **Próximo passo recomendado**: Validar o piloto local no navegador (`/plataforma` usando Shadow Mode no Agente #1) ou avançar para homologação em staging seguindo `docs/evolution/MIGRATION.md` e `docs/evolution/OPERATIONS_RUNBOOK.md`.
