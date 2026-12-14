# Backlog Incremental por Fase

## Fase 0 — Auditoria e Baseline (Concluída)
- [x] Auditar stack, rotas, migrations, models, Livewire, jobs, webhooks e testes.
- [x] Executar baseline isolado e registrar falhas preexistentes separadamente.
- [x] Produzir matriz de funcionalidades e documentação inicial em `docs/evolution/`.

## Fase 1 — Compatibilidade e Isolamento Multi-Tenant (Concluída — base P0)
- [x] Implementar `TenantContext` explícito com `runAs()`, limpeza automática em requests/jobs, `cacheKey()` e `storagePath()` segregados.
- [x] Adicionar middleware `SetTenantContext` (derivado apenas do usuário autenticado, ignorando parâmetros de cliente).
- [x] Criar tabela aditiva `empresa_users` (roles `owner`, `admin`, `operator`) mantendo `empresas.user_id` intacto.
- [x] Criar comando de backfill idempotente em lotes `tenancy:backfill-memberships` com `--dry-run` e bloqueio de órfãos.
- [x] Blindar `#[Locked]` em `public Empresa $empresa` nos 10 componentes Livewire restantes.
- [x] Segregar chave de cache de `AIService::sugerirCampanha()` por tenant.
- [x] Atualizar autorização de canais privados em `routes/channels.php` para usar `User::belongsToEmpresa()`.
- [x] Cobrir isolamento com `tests/Feature/TenantIsolationTest.php`.
- [x] Troca explícita de tenant ativo na sessão (`POST /tenant/switch`, `SetTenantContext` com revalidação de membership) + painel Livewire de gestão de membros/RBAC (`MembersManager` em `/plataforma?tab=membros`).
- [x] Auditoria formal de acessos privilegiados e ações administrativas via `AuditLogger` (`audit_logs` imutável com PII redigida).

## Fase 2 — White Label e Domínios Personalizados (Concluída — P0)
- [x] Modelagem aditiva de `brands`, `domains` e colunas opcionais `empresas.brand_id` / `empresas.modulos_habilitados`.
- [x] Configuração central validada em `BrandConfig` (nome, logo, favicon, cores hex, tema, textos de login, suporte, termos e módulos; bloqueia HTML/JS, URLs inseguras e path traversal).
- [x] Fluxo de verificação de domínio em `DomainService` (token aleatório TXT + CNAME, estados `pending`, `verified`, `provisioning`, `active`, `failed`, `disabled`, prevenção de takeover via rotação de token e revogação).
- [x] Adaptadores TLS (`TlsProvisioner`, `ManualTlsProvisioner` que nunca simula TLS ativo, e `CloudflareTlsProvisioner`).
- [x] Middlewares `ResolveDomain` (allowlist + 404 seguro para host desconhecido/não verificado, bypass em webhooks) e `EnsureDomainAccess` (membership obrigatório por empresa, admin obrigatório em domínio `admin`, bloqueio de módulos no backend).
- [x] Endpoint público mínimo `GET /brand-config`, tokens CSS e menus filtrados por módulos em `app.blade.php`, `guest.blade.php` e `layouts/partials/nav.blade.php`.
- [x] Comando operacional `php artisan domains:manage` e testes em `tests/Feature/WhiteLabelDomainsTest.php`.
- [x] Agendamento automático periódico (`domains:refresh` em `routes/console.php`, horário sob `WHITE_LABEL_ENABLED`) para renovação/drift DNS e tela Livewire `DomainsManager` em `/admin/dominios`.

## Fase 3 — Motor Genérico de Agentes (Concluída — P0 atendimento)
- [x] Criar tabelas aditivas `agents`, `agent_versions`, `agent_runs` e flag `empresas.agent_engine_ativo`.
- [x] Implementar kill switch global `config/agents.php` (`AGENT_ENGINE_ENABLED`, padrão `false`).
- [x] Implementar `AgentConfig` (validação estrita, sem segredos, bloqueio de ferramentas não registradas).
- [x] Implementar `AgentService` (criação a partir do legado, rascunhos, publicação imutável e rollback).
- [x] Implementar `AgentEngine` com fallback seguro para legado e handoff via `Conversation::requestHuman()`.
- [x] Integrar em `AutoRespondJob` somente no ramo não-prospect (prospecção 100% preservada).
- [x] Comando operacional `php artisan agents:manage`.
- [x] Suíte de testes `tests/Feature/AgentEngineTest.php`.
- [x] Tela Livewire `AgentsManager` de configuração/publicação/rollback de agentes em `/plataforma`.
- [x] Adaptador opcional para roteamento de prospecção controlado por feature flag dedicada (`ProspectingAgentAdapter`, `AGENT_PROSPECTING_ENABLED` + `empresas.agent_prospecting_ativo`, ambos `false` por padrão, com fallback automático para `AIService::conduzirProspeccao()`).

## Fase 4 — Canais e Integrações (Concluída — P0)
- [x] Preservar `WhatsAppProvider` (WuzAPI) e `WhatsAppService` (Twilio) sem migração automática de números.
- [x] Criar tabelas aditivas `integrations`, `tools`, `agent_tools`, `tool_runs`, `approval_requests`.
- [x] Estender `SafeHttp::request()` com egress controlado para APIs (HTTPS obrigatório, IP fixado via `CURLOPT_RESOLVE`, bloqueio SSRF/metadata/DNS rebinding e bloqueio de redirects).
- [x] Implementar `IntegrationHub` (credenciais criptografadas ocultas na serialização, `testConnection()`, registro tipado de ferramentas e vínculo agente-ferramenta validado no mesmo tenant).
- [x] Implementar `ToolExecutor` + `JsonSchemaValidator` + `LogRedactor` + `ApprovalService` + `InternalToolHandler` (`search_contacts`, `create_lead`, `handoff`) com idempotência em escritas, tratamento de falha ambígua e aprovação humana vinculada ao hash exato do payload + TTL.
- [x] Integrar loop limitado de chamadas de ferramentas no `AgentEngine` (`max_steps`, `max_tool_calls`).
- [x] Cobrir tudo em `tests/Feature/ToolExecutorTest.php`.
- [x] Adaptador independente para WhatsApp Cloud API oficial conectado ponta a ponta (`WhatsAppCloudProvider`, `WhatsAppChannel::PROVIDER_CLOUD`, roteamento em `WhatsAppService::providerFor()`, webhook `GET/POST /webhook/whatsapp-cloud` com verificação Meta + HMAC `X-Hub-Signature-256` + deduplicação + isolamento de tenant, sem migrar números WuzAPI/Twilio) e tela Livewire `IntegrationsManager` em `/plataforma?tab=integracoes`.

## Fase 5 — Workflows, Conhecimento e Templates (Concluída — P1)
- [x] Workflows versionados (`workflows`, `workflow_versions` imutáveis, `workflow_runs`) com condição determinística, ação, decisão estruturada por IA, espera com `resume_at`, aprovação, handoff, término, cancelamento e limites de loops/duração (`WorkflowConfig`, `WorkflowService`, `WorkflowEngine`).
- [x] Conhecimento por tenant (`knowledge_bases`, `documents`, `document_chunks`, `KnowledgeService`) com chunking, referências de origem, filtro de autorização pré-recuperação, contexto marcado como `<conhecimento_nao_confiavel>`, reindexação, exclusão e retenção (`purgeExpired`).
- [x] Integração de `base_conhecimento_ids` autorizadas em `AgentConfig`, `AgentService` e `AgentEngine`.
- [x] Templates clonáveis (`prospeccao`, `atendimento`, `qualificacao_imobiliaria`, `comercial_integrado`) em `TemplateCatalog` + `TenantProvisioner` sem sobrescrever customizações em produção.
- [x] Campos personalizados tipados por tenant (`CustomFieldService`, `custom_field_definitions`, `custom_field_values`) evitando migrations por cliente.
- [x] Cobertura completa em `tests/Feature/WorkflowsKnowledgeTemplatesTest.php`.
- [x] Comandos agendados `workflows:resume-due` (a cada minuto em `TenantContext`) e `knowledge:purge-expired` (diário às 04:40) em `routes/console.php`, + aba Livewire `TemplatesAndFieldsManager` (`/plataforma?tab=templates`) para aplicar templates sem sobrescrever customizações, provisionar empresas e gerenciar campos personalizados.

## Fase 6 — Colaboração Multiagente e Operação (Concluída — P2)
- [x] Delegação estruturada entre agentes do mesmo tenant (`AgentDelegationService`, `agent_delegations`, `delegados_permitidos`) com prevenção de ciclos, limite de profundidade/passos/tempo/quota, resposta ao canal exclusiva do supervisor e bloqueio de escalada de privilégios (`ferramentas_supervisor ∩ ferramentas_especialista`).
- [x] Auditoria imutável (`audit_logs`, `AuditLogger`) com redação de segredos e PII (`LogRedactor::redactPii()`).
- [x] Observabilidade, kill switch global/por tenant e recuperação de fila (`ObservabilityService`, `KillSwitchService`, `operations:manage`).
- [x] Metering de uso idempotente e franquias (`UsageLedgerService`, `usage_records`, `tenant_quotas`) com implantação separada da assinatura e sem cobrança externa automática.
- [x] Painéis segregados por papel com RBAC (`RoleAccessService`, `BrandUser`, `/admin/operacoes`, `/marca/{brand}/painel`, `/operacoes`).
- [x] Runbook de backup, teste de restauração (`operations:manage backup-verify`) e incidentes em `docs/evolution/OPERATIONS_RUNBOOK.md`.
- [x] Cobertura completa em `tests/Feature/MultiAgentAndOperationsTest.php`.
- [x] Telas Livewire CRUD com `#[Locked]` e RBAC (`/plataforma` para agentes, integrações/ferramentas/aprovações, workflows e conhecimento; `/admin/dominios` para superadmin de marcas/domínios) cobertas em `tests/Feature/PlatformStudioLivewireTest.php`.
- [x] Fechamento operacional de runtime: simulador Shadow Mode de agentes (`AgentEngine::simulate()` + UI em `AgentsManager`), disparo opt-in de workflows no `AutoRespondJob` (`AGENT_WORKFLOWS_ENABLED`, padrão `false`) + execução manual e aprovação humana em `WorkflowsManager`, execução pós-aprovação e reconciliação de falhas ambíguas (`ToolExecutor::executeApproved()` / `reconcileAmbiguous()` + UI HTTP completa em `IntegrationsManager`) e upload seguro de documentos (`.txt`, `.md`, `.csv`, `.json`) em `KnowledgeManager` (`tests/Feature/PlatformRuntimeCompletionTest.php`).
- [~] (Dispensado pelo responsável) Integração de cobrança automática de excedentes/implantação com gateway real.
