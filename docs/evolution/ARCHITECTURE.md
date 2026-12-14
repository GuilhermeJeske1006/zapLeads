# Arquitetura-Alvo Adaptada à Stack Real

## 1. Princípios

- **Monólito modular em Laravel 12 + Livewire 4**: manter um único código-base e deploy compartilhado, separando módulos por contratos e namespaces sob `app/Services/`, `app/Models/` e `app/Http/Middleware/`.
- **Reutilização antes de duplicação**:
  - `Empresa` permanece como entidade de tenant (sem criar tabela `tenants` paralela).
  - `WhatsAppProvider` + `WhatsAppService` + `InboundMessageService` permanecem como Channel Gateway.
  - `AIService` + `UsageMeter` permanecem como AI Gateway e medidor de custos.
  - `SafeHttp` + `Throttle` permanecem como camada de egress controlado.
  - `Prospecting` (`ProspectingService`, `OutreachService`, `ReplyPlaybook`, `AutopilotService`) permanece módulo de negócio de primeira classe.

## 2. Diagrama de Fluxo Adaptado

```mermaid
flowchart TD
  D["HTTP / Livewire (ResolveDomain + EnsureDomainAccess)"] --> M["Auth + SetTenantContext + TenantSwitchController"]
  W["WuzAPI / Twilio / WhatsApp Cloud Webhooks"] --> G["WebhookController + InboundMessageService"]
  G --> J["ProcessInboundMessageJob -> AutoRespondJob"]
  J --> TC["TenantContext::runAs(empresa)"]
  TC --> R{"ReplyPlaybook::for()?"}
  R -- "Sim (Prospect)" --> PA{"ProspectingAgentAdapter (flag dupla)?"}
  PA -- "Desligada / fallback" --> LP["Fluxo Legado de Prospecção (AIService::conduzirProspeccao)"]
  PA -- "Ativo + versão publicada" --> K1["KnowledgeService + AIService::conduzirProspeccao"]
  R -- "Não (Atendimento)" --> WF{"WorkflowEngine (AGENT_WORKFLOWS_ENABLED)?"}
  WF -- "Handoff" --> H["Pausa bot (waiting_human)"]
  WF -- "Segue / desligado" --> AE["AgentEngine (feature flag dupla)"]
  AE -- "Flag desligada / sem versão / falha / kill switch" --> LA["Bot Legado (AIService::gerarMensagem)"]
  AE -- "Ativo + versão publicada" --> AI["AIService::structured + ToolExecutor + KnowledgeService + AgentDelegationService"]
  AI --> AR["AgentRun + UsageRecord + AuditLog"]
  LP --> OUT["AutoRespondJob -> WhatsAppService::providerFor() -> Wuzapi / Cloud / Twilio"]
  K1 --> OUT
  AE --> OUT
  LA --> OUT
```

## 3. Módulos Lógicos e Mapeamento no Repositório

| Módulo lógico | Situação atual / destino no código |
|---|---|
| **Tenancy & Identity** | `Empresa`, `User`, `EmpresaUser` (`empresa_users`), `App\Services\Tenancy\TenantContext`, `App\Http\Middleware\SetTenantContext`, `TenantSwitchController`, `MembersManager`, `tenancy:backfill-memberships` |
| **Agents (Fase 3 + P1)** | `App\Models\Agent`, `AgentVersion`, `AgentRun`; `App\Services\Agents\{AgentConfig, AgentService, AgentEngine (reply + simulate shadow mode), ProspectingAgentAdapter}`; `AgentsManager`; `config/agents.php`; `agents:manage` |
| **AI & Usage** | `App\Services\AIService`, `App\Services\Costs\UsageMeter`, `DailyBudget`, `ApiUsage`, `UsageLedgerService` (`usage_records`, `tenant_quotas`) |
| **Channels (Fase 4 + P1)** | `WhatsAppChannel`, `WhatsAppProvider`, `WuzapiProvider`, `WhatsAppCloudProvider` (`whatsapp_cloud`), `WhatsAppService::providerFor()`, `WebhookController` (`/webhook/whatsapp-cloud` com verificação Meta + HMAC), `InboundMessageService` |
| **Prospecting & Scheduling** | `App\Services\Prospecting\*`, `App\Services\Enrichment\*`, `App\Services\Agenda\*`, `App\Services\Autopilot\*` |
| **Branding & Domains (Fase 2 + P1)** | `App\Models\Brand`, `Domain`; `App\Services\WhiteLabel\{BrandConfig, BrandContext, ModuleRegistry, DomainService, PhpDnsLookup, ManualTlsProvisioner, CloudflareTlsProvisioner}`; `ResolveDomain` + `EnsureDomainAccess`; `GET /brand-config`; `DomainsManager` (`/admin/dominios`); `domains:manage`; `domains:refresh` (agendado) |
| **Integrations & Tools (Fase 4)** | `App\Models\{Integration, Tool, ToolRun, ApprovalRequest}`; `App\Services\Tools\{IntegrationHub, ToolExecutor (execute + executeApproved + reconcileAmbiguous), ApprovalService, InternalToolHandler, JsonSchemaValidator, LogRedactor}`; `SafeHttp::request()`; `IntegrationsManager`; loop limitado em `AgentEngine` |
| **Workflows, Knowledge & Templates (Fase 5 + P1)** | `App\Models\{Workflow, WorkflowVersion, WorkflowRun, KnowledgeBase, Document, DocumentChunk, SolutionTemplate, CustomFieldDefinition, CustomFieldValue}`; `App\Services\Workflows\{WorkflowConfig, WorkflowService, WorkflowEngine (dispatchForMessage opt-in + resumeDueRuns)}`; `App\Services\Knowledge\KnowledgeService`; `App\Services\Templates\{CustomFieldService, TemplateCatalog, TenantProvisioner}`; `WorkflowsManager` (disparo manual + aprovação), `KnowledgeManager` (upload seguro `.txt/.md/.csv/.json`), `TemplatesAndFieldsManager`; `workflows:resume-due` e `knowledge:purge-expired` (agendados) |
| **Multi-Agent & Operations (Fase 6)** | `App\Models\{AgentDelegation, BrandUser, AuditLog, UsageRecord, TenantQuota}`; `App\Services\Agents\AgentDelegationService`; `App\Services\Operations\{AuditLogger, KillSwitchService, UsageLedgerService, ObservabilityService, RoleAccessService}`; `Admin\OperationsController`, `BrandPanelController`, `TenantOperationsController`; `operations:manage`; `OPERATIONS_RUNBOOK.md` |

## 4. Cardinalidade das Entidades Introduzidas

- `Brand` 1:N `Domain` e `Brand` 1:N `Empresa` (opcional; uma marca pode atender vários produtos/domínios e várias empresas).
- `Domain` N:1 `Empresa` (opcional; quando vinculado a uma empresa, exige membership explícito do usuário autenticado nessa empresa).
- `Empresa` 1:N `EmpresaUser` N:1 `User` (chave única `(empresa_id, user_id)`). Preserva `empresas.user_id` (1:1 legado) durante toda a transição.
- `Empresa` 1:N `Agent` (um tenant pode possuir múltiplos agentes, começando por `tipo = atendimento`).
- `Agent` 1:N `AgentVersion` (chave única `(agent_id, versao)`, repete `empresa_id` para verificação isolada por tenant; `published_version_id` aponta para a versão ativa).
- `Agent` / `AgentVersion` 1:N `AgentRun` (chave única `correlation_id`, registra `empresa_id`, `conversation_id`, `message_id`, `status`, `handoff`, `erro`, `latencia_ms`).
- `Empresa` 1:N `Integration` 1:N `Tool` N:M `Agent` (via `agent_tools` com `empresa_id`).
- `Tool` 1:N `ToolRun` (unicidade `(empresa_id, idempotency_key)` para escritas) e 1:1 opcional `ApprovalRequest` vinculada a `payload_hash` e `expires_at`.
- `Empresa` 1:N `Workflow` 1:N `WorkflowVersion` (imutável após publicação) 1:N `WorkflowRun` (checkpoints, espera e cancelamento).
- `Empresa` 1:N `KnowledgeBase` 1:N `Document` 1:N `DocumentChunk` (filtro pré-recuperação obrigatório por `empresa_id` + `knowledge_base_id`).
- `Empresa` 1:N `CustomFieldDefinition` / `CustomFieldValue` (campos tipados sem migrations por cliente); `SolutionTemplate` global clonável.
- `AgentRun` 1:N `AgentDelegation` (liga `parent_run_id`, `child_run_id`, `supervisor_agent_id`, `delegate_agent_id` e `correlation_id` raiz dentro da mesma `Empresa`).
- `Brand` 1:N `BrandUser` N:1 `User` (chave única `(brand_id, user_id)`, limita admin de marca apenas às empresas daquela marca).
- `Empresa` 1:1 `TenantQuota` (franquias mensais, implantação separada de assinatura e kill switch por tenant), 1:N `UsageRecord` (chave única `(empresa_id, idempotency_key)`) e 1:N `AuditLog` (imutável e com PII redigida).
