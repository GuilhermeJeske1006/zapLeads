# Registro de Decisões Arquiteturais (ADRs)

## ADR-001: Reutilizar `Empresa` como entidade de tenant
- **Contexto**: O repositório já utiliza `Empresa` e `empresa_id` em quase 30 tabelas, serviços, Livewire e broadcast channels.
- **Decisão**: Manter `Empresa` como fronteira de tenant em vez de introduzir uma tabela paralela `tenants`.
- **Alternativa descartada**: Criar `tenants` e duplicar chaves estrangeiras em todas as tabelas existentes.
- **Consequência**: Evolução 100% compatível com o legado; termos "tenant" e "empresa" são equivalentes nesta base.

## ADR-002: Membership aditivo via `empresa_users` preservando `empresas.user_id`
- **Contexto**: O sistema atual opera em 1:1 (`User::empresa()` via `empresas.user_id`). Evoluções futuras exigem múltiplos operadores e RBAC por tenant.
- **Decisão**: Criar `empresa_users` (`empresa_id`, `user_id`, `role`) de forma aditiva com backfill idempotente (`tenancy:backfill-memberships`), mantendo `empresas.user_id` e `User::empresa()` intactos.
- **Consequência**: Zero quebra nos fluxos existentes; novos pontos de autorização passam a usar `User::belongsToEmpresa()` e `User::roleIn()`.

## ADR-003: `TenantContext` explícito limpo por request e por job
- **Contexto**: Workers de fila e requisições HTTP compartilham processo; qualquer estado residual pode vazar entre tenants.
- **Decisão**: Registrar `App\Services\Tenancy\TenantContext` como `scoped` no container, popular em `SetTenantContext` apenas pelo usuário autenticado (nunca por headers/query do cliente), limpar no `finally` do middleware e nos hooks `Queue::before`, `Queue::after` e `Queue::failing`. Jobs executam dentro de `TenantContext::runAs($empresa, ...)`.
- **Consequência**: Isolamento previsível de contexto, cache e paths de storage, sem interferir em rotas públicas como `/loja/{slug}` ou webhooks (que resolvem tenant pelo canal autenticado).

## ADR-004: Feature flag dupla para `AgentEngine` e isolamento do fluxo de prospecção
- **Contexto**: A prospecção ativa já possui playbook, agenda, callbacks, materiais e testes extensivos. Qualquer regressão impacta operação comercial real.
- **Decisão**:
  1. Exigir duas chaves para ativar o `AgentEngine`: `AGENT_ENGINE_ENABLED=true` (kill switch global em `config/agents.php`) **e** `empresas.agent_engine_ativo=true` (por tenant). Ambas desligadas por padrão.
  2. Aplicar o `AgentEngine` inicialmente apenas no ramo de atendimento (conversas onde `ReplyPlaybook::for()` é `null`), mantendo a prospecção 100% no fluxo legado.
  3. Manter o envio físico exclusivamente no `AutoRespondJob` (o `AgentEngine` retorna apenas texto/handoff) para impedir envios duplicados mesmo em fallback.
- **Alternativa descartada**: Substituir `AIService::conduzirProspeccao()` diretamente na primeira entrega.
- **Consequência**: Rollout seguro por empresa piloto e rollback instantâneo sem perda de mensagens.

## ADR-005: Versões imutáveis de agentes
- **Contexto**: Alterar instruções diretamente em produção impede rastrear qual prompt gerou uma resposta ou reverter rapidamente.
- **Decisão**: Bloquear alterações em `AgentVersion` após publicação (`status !== 'draft'`) no hook `updating` do model. Toda edição gera rascunho; `publish()` arquiva a versão anterior; `rollback()` republica versão anterior; cada `AgentRun` grava `agent_version_id` e `correlation_id`.
- **Consequência**: Auditoria exata por execução e reversibilidade imediata.

## ADR-006: Resolução de domínios com falha segura e TLS nunca simulado
- **Contexto**: Domínios white label precisam isolar marcas/tenants sem abrir vulnerabilidades de host-header spoofing, XSS ou domain takeover.
- **Decisão**:
  1. `ResolveDomain` rejeita com `404` qualquer domínio cadastrado que não esteja simultaneamente com `status = active`, `dns_verified_at != null` e `tls_status = active`, além de rejeitar hosts desconhecidos quando `WHITE_LABEL_ENABLED=true`.
  2. `ManualTlsProvisioner` (padrão) nunca retorna `active`; ativação exige confirmação real de um `TlsProvisioner` (ex.: `CloudflareTlsProvisioner`).
  3. Perder TXT DNS em domínio ativo dispara `disable()`, revoga TLS no provedor e rotaciona `verification_token` para impedir takeover.
  4. `EnsureDomainAccess` valida membership do usuário autenticado e interseção de módulos no backend; hostname nunca concede acesso sozinho.
  5. Webhooks (`/webhook/*`) e healthchecks ignoram o filtro de domínio e continuam resolvendo tenant exclusivamente pelo canal autenticado.
- **Consequência**: Isolamento estrito entre domínios no mesmo deploy, com compatibilidade total em deploys existentes (`WHITE_LABEL_ENABLED=false` por padrão).

## ADR-007: Reutilização de `SafeHttp` para egress de integrações e bloqueio estrito de redirects
- **Contexto**: Ferramentas HTTP executadas por agentes apresentam alto risco de SSRF, acesso a endpoints de metadata cloud (`169.254.169.254`), DNS rebinding e vazamento de credenciais via redirects.
- **Decisão**:
  1. Adicionar `SafeHttp::request()` reutilizando o `DnsResolver` e a fixação de IP (`CURLOPT_RESOLVE`) já existentes, exigindo `https://` e recusando qualquer redirect (`3xx` -> `redirect_blocked`).
  2. Base URLs só podem ser cadastradas pelo administrador em `Integration`; a IA nunca fornece URLs, credenciais ou SQL, apenas parâmetros validados por `JsonSchemaValidator` (`additionalProperties: false`).
  3. Escritas exigem `idempotency_key` única por empresa; falhas de rede em escrita marcam `status = ambiguous` e bloqueiam repetição cega até reconciliação.
  4. Ações `write_critical` (ou `requires_approval = true`) criam `ApprovalRequest` vinculada ao SHA-256 canônico do payload com validade de 30 minutos e revalidação antes da execução.
- **Consequência**: Defesa em profundidade no `ToolExecutor` sem duplicar camada HTTP segura.

## ADR-008: Conhecimento lexical pré-filtrado sem banco vetorial prematuro e templates clonáveis
- **Contexto**: A stack atual roda SQLite/PostgreSQL sem extensão vetorial garantida e precisa de isolamento rigoroso de documentos entre tenants.
- **Decisão**:
  1. Indexar chunks normalizados em `document_chunks` com filtro SQL obrigatório `WHERE empresa_id = ? AND knowledge_base_id IN (...)` antes de qualquer ranqueamento, tratando todo trecho recuperado como dado não confiável (`<conhecimento_nao_confiavel>`).
  2. Avaliar embeddings/banco vetorial apenas quando volume/recall comprovar necessidade.
  3. Clonar templates (`SolutionTemplate` -> `TenantProvisioner`) para entidades independentes do tenant, garantindo que atualizações de template nunca sobrescrevam personalizações em produção.
  4. Usar `custom_field_definitions` / `custom_field_values` tipados em vez de migrations por cliente.
- **Consequência**: Zero dependência externa adicional, isolamento garantido por banco e onboarding multi-segmento sem fork ou deploy.

## ADR-009: Delegação multiagente estruturada sem ciclos nem escalada de privilégios
- **Contexto**: Permitir colaboração entre agentes especializados sem abrir ciclos infinitos, vazamento cross-tenant, respostas duplicadas no canal ou escalada de permissões.
- **Decisão**:
  1. Apenas o agente raiz responsável produz a resposta final ao canal e aciona handoff; especialistas retornam exclusivamente payload JSON estruturado (`resumo`, `dados`, `precisa_humano`, `confianca`).
  2. `AgentDelegationService` exige autorização explícita em `delegados_permitidos`, pertencimento à mesma `Empresa`, cadeia de visitados (bloqueia `A->A` e `A->B->A`), teto de profundidade (`min(config, limite do supervisor)`), timeout compartilhado e verificação de quota/kill switch.
  3. Ferramentas efetivas do especialista são a interseção `ferramentas_supervisor ∩ ferramentas_especialista`, impedindo que um supervisor sem permissão para uma ferramenta a execute indiretamente via delegação.
- **Consequência**: Delegação auditável, previsível e segura sob `root_correlation_id` compartilhado.

## ADR-010: Observabilidade com PII redigida, auditoria imutável, kill switch e ledger idempotente
- **Contexto**: Operação multi-tenant white label exige resposta rápida a incidentes, trilha de auditoria íntegra, RBAC claro por papel e contabilização confiável separando implantação de assinatura.
- **Decisão**:
  1. `AuditLog` bloqueia `updating` e `deleting` no model e sempre persiste contexto filtrado por `LogRedactor::redactPii()` (segredos + e-mail, telefone, CPF e CNPJ).
  2. `KillSwitchService` suporta contenção imediata global (por escopo) e por tenant (`tenant_quotas.kill_switch_active`), checada em `AgentEngine`, `AgentDelegationService`, `ToolExecutor` e `WorkflowEngine`.
  3. `UsageLedgerService` usa chave única `(empresa_id, idempotency_key)` e separa `billing_type = implantation` de `subscription`/`overage` sem acionar cobranças externas reais.
  4. Painéis segregados por papel via `RoleAccessService`: superadmin (`/admin/operacoes`), admin de marca (`/marca/{brand}/painel` restrito à marca) e tenant/operador (`/operacoes`, com kill switch bloqueado para `operator`).
- **Consequência**: Operação controlada, auditável e pronta para homologação sem alterações incompatíveis no faturamento Cashier/Stripe existente.

## ADR-011: Roteamento opt-in de prospecção e WhatsApp Cloud API sem migração forçada
- **Contexto**: Concluir os itens P1 pendentes (adaptador de prospecção versionado, Cloud API ponta a ponta, agendamento de workflows/conhecimento e gestão de templates/campos) preservando 100% do fluxo comercial atual.
- **Decisão**:
  1. `ProspectingAgentAdapter` exige dupla flag dedicada (`AGENT_PROSPECTING_ENABLED=true` e `empresas.agent_prospecting_ativo=true`) além de agente `tipo = prospeccao` publicado; envolve `AIService::conduzirProspeccao()` preservando contrato de retorno, registro em `AgentRun`/`UsageRecord`, injeção opcional de conhecimento pré-filtrado (`<conhecimento_nao_confiavel>`) e fallback automático ao legado em qualquer falha, quota ou kill switch.
  2. `WhatsAppService::providerFor()` seleciona `WhatsAppCloudProvider` apenas para canais `provider = whatsapp_cloud`, mantendo `WuzapiProvider` intacto para os demais; `/webhook/whatsapp-cloud` autentica via `X-Hub-Signature-256`, deduplica mensagens e isola updates de status pelo `empresa_id` do `phone_number_id`.
  3. `workflows:resume-due` (minuto a minuto, dentro de `TenantContext`) e `knowledge:purge-expired` (diário) operacionalizam automaticamente checkpoints de espera e retenção.
  4. `TenantProvisioner::applyToExistingTenant()` clona apenas campos/agentes/workflows inexistentes (rascunhos), preservando customizações ativas em produção.
- **Consequência**: Zero impacto na operação legada por padrão e fechamento completo de todas as entregas técnicas P0–P2 do plano.

## ADR-012: Shadow Mode sem efeitos externos, workflows opt-in no atendimento e reconciliação explícita de escritas ambíguas
- **Contexto**: Antes de ativar um agente ou workflow em produção, operadores precisam testar rascunhos sem efeitos externos; workflows `message.received` precisavam ser conectáveis ao `AutoRespondJob` sem afetar a prospecção; aprovações críticas e falhas ambíguas precisavam fechar seu ciclo operacional no painel.
- **Decisão**:
  1. `AgentEngine::simulate()` executa rascunho ou versão publicada sobre conversa efêmera em memória, recupera conhecimento pré-filtrado real, mas nunca cria `AgentRun`/`ToolRun`/`Lead`, nunca envia WhatsApp e nunca executa ferramentas ou delegações (apenas exibe a intenção no resultado shadow).
  2. `WorkflowEngine::dispatchForMessage()` é protegido por `AGENT_WORKFLOWS_ENABLED=false` (padrão) e roda somente no ramo não-prospect do `AutoRespondJob`, retomando runs `waiting`, deduplicando runs abertas e interrompendo a resposta do bot caso o workflow acione `handoff`.
  3. `ToolExecutor::executeApproved()` revalida tenant, status, TTL e hash SHA-256 do payload antes de executar com chave `approval:{id}`; `ToolExecutor::reconcileAmbiguous()` mantém `idempotency_key` quando reconciliado como `succeeded` (impede duplicação) e libera `idempotency_key` apenas quando reconciliado como `failed` (com trilha imutável em `audit_logs`).
  4. Cobrança automática externa foi dispensada pelo responsável; o metering idempotente em `usage_records` e franquias em `tenant_quotas` permanece puramente operacional/consultivo.
- **Consequência**: Ciclo completo de homologação, aprovação, reconciliação e operação multi-tenant fechado com 100% de compatibilidade legada e zero risco de efeitos colaterais em testes.
