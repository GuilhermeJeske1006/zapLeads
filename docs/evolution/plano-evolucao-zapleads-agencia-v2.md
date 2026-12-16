# ZapLeads — Auditoria incremental e plano de evolução para agência de IA

**Data:** 16/12/2026  
**Repositório:** https://github.com/GuilhermeJeske1006/zapLeads  
**Referência auditada:** `main` — [2f1df965f1b438f37b840fb4a3521942a814dca5](https://github.com/GuilhermeJeske1006/zapLeads/commit/2f1df965f1b438f37b840fb4a3521942a814dca5)  
**Referência anterior:** `b6850bc685ea7dd9d3024641fb7f733973ae4d39` — [comparação de commits](https://github.com/GuilhermeJeske1006/zapLeads/compare/b6850bc685ea7dd9d3024641fb7f733973ae4d39...2f1df965f1b438f37b840fb4a3521942a814dca5).  
**Escopo:** leitura estática de arquivos do repositório, comparação de 13 commits, testes existentes e documentação. Não houve execução local da suíte, acesso a produção, alterações no repositório, envio de mensagens, ativação de campanhas nem agendamento real. Os riscos abaixo precisam de reprodução em ambiente de teste antes de mudanças.

## 1. Direção do produto

O objetivo não é vender apenas um chatbot. É vender **projetos personalizados de agentes e integração de processos**, com implantação e mensalidade, utilizando uma plataforma compartilhada, isolada por empresa, personalizável por marca e domínio.

A estrutura existente é suficiente como base. Manter Laravel 12, Livewire, Eloquent, filas, scheduler, Reverb, serviços de IA e provedores de WhatsApp já suportados. Não criar microsserviços, reescrever em outra linguagem, duplicar banco por cliente ou desenvolver um sistema independente para cada contrato sem necessidade comprovada.

Prioridade: transformar o próprio ZapLeads no primeiro produto da agência, criando o vendedor comercial Alex, operando até uma reunião efetivamente marcada; depois replicar a mesma metodologia para cada cliente. Não pressupor nome da agência definido.

### O que melhorou desde a última auditoria

| Área | Constatação atual |
| --- | --- |
| Roteamento | AgentRouter retorna o agente cuja atribuição venceu a disputa. Canal pode ter agente próprio; conversas possuem escopo de canal. |
| Atendimento | AgentEngine bloqueia quando encontra quota/kill switch; resposta de atendimento tem vínculo de origem e firstOrCreate. |
| Briefing | Limite explícito de 50 mil caracteres para empresa; saída de 12.288 tokens, prévia assíncrona, revisão por IA, geração de empresa inativa, agentes e workflows em rascunho. |
| Configuração | Perfil comercial, agenda, provas sociais referenciadas, materiais, documentos, campos, até quatro agentes adicionais e quatro workflows. |
| Entrega | AgencyProject com etapas draft → review → tested → ready → pilot → active, checklist, teste de versão, contato/canal de piloto. |
| Replicação | ProjectManifest v1 exporta/importa agentes de atendimento, workflows e campos, sem credenciais e sem sobrescrever itens existentes. |
| Estúdio | CRUD técnico, edição com IA e revisão, exclusões protegidas, desativação de empresas. |
| Integrações | ToolPresets para CRM, estoque, orçamento, agenda e encaminhamento; diagnóstico de workflows; segurança de egress e trilha de ferramenta ambígua. |
| Operação | Supervisor do piloto, retries seletivos, disponibilidade da agenda, notificações ao dono e métricas de projeto. |

O relatório versionado `docs/evolution/EXECUCAO_PLANO_AGENCIA.md` registra 877 testes aprovados, 4.172 asserções, build e migrações em SQLite descartável, em uma rodada anterior de desenvolvimento. **Não é resultado de uma execução deste commit por esta auditoria.** O mesmo documento informa que a homologação com serviços reais ainda depende do ambiente do cliente.

## 2. Achados técnicos priorizados

### P0.1 — Fechar o caminho de fallback da prospecção

**Evidência:** `app/Services/Agents/ProspectingAgentAdapter.php:36–65, 125–141`. Se enabledFor retorna falso (inclusive por kill switch), se falta versão, se a quota nega, ou se há exceção, o adaptador chama AIService::conduzirProspeccao. O AgentEngine de atendimento já diferencia bloqueio de fallback, mas o adaptador ainda não segue a mesma semântica. A negação do ledger não deve se converter em uso legado da IA. Outros controles podem impedir parte do fluxo; reproduzir caminho completo em teste.

**Proposta:** serviço comum de decisão de execução: allowed, legacy_allowed, hard_blocked, paused, retryable. Aplicar antes de chamadas de IA e de mutação/saída; handoff sem nova chamada paga quando hard_blocked. Fallback apenas por feature flag explícita ou falha recuperável autorizada, nunca se agente de canal obrigatório estiver inativo. Propagar BudgetExceeded; auditar razão/custo, não contar bloqueio como sucesso. Aplicar reserva atômica mensal, além da reserva diária que hoje se vincula ao piloto em DailyBudget. Não manter duas fontes de quota conflitantes.

**Aceite:** quota, pausa e kill switch bloqueiam tanto atendimento quanto prospecção (inclusive fallback); zero chamadas pagas após bloqueio; teste concorrente no limite restante.

### P0.2 — Uma resposta/effect por evento para TODOS os agentes

**Evidência:** `app/Jobs/AutoRespondJob.php:77–85, 121–135, 153–166, 309–341`. A deduplicação nova usa reply_to_message_id para atendimento; quando ReplyPlaybook existe, replyTo é null. Há retorno simples se lock da conversa não for obtido, e esgotar deferrals de lead só registra warning; Sleep mantém worker ocupado. Uma queda após gravar mensagem sending pode deixá-la pendente. O novo roteamento por canal também desativa o playbook de prospecção se channel->agent_id existir (linhas 158–161).

**Proposta:** manter comportamento comercial existente com uma identidade de evento recebido estável (empresa/canal/id de mensagem). Usar resposta única por lote de mensagens, independentemente de atendimento/prospecção, e uma fila de resposta por conversa/lead com reprocessamento limitado, estado e incidente. Persistir intenção/outbox antes de efeitos externos; dispatcher separado; idempotência do provedor quando suportada; se retorno incerto, reconciliar recibo ou encaminhar à revisão, nunca reenvio cego. Remover espera síncrona de digitação do worker, usando delay agendado quando o canal permitir; não simular presença humana. Atribuir finalidade ao canal (entrada, comercial, suporte) e decisão explícita entre playbook prospectivo e agente de atendimento, sem trocar fluxo involuntariamente. Opt-out e handoff revalidados antes de qualquer envio.

**Aceite:** mesmo webhook/job repetido não gera nova cobrança/efeito indevido; rajada gera uma resposta final; jobs concorrentes não perdem a última mensagem; queda antes/depois do envio tem estado recuperável; canal comercial mantém qualificação e agendamento.

### P0.3 — Proteção de ferramentas com escrita e workflows

**Evidência:** `app/Services/Tools/ToolExecutor.php:90–159, 307–362`: consulta por idempotency_key, executa handler/API e só então cria ToolRun. Mesmo com chave enviada ao parceiro e proteção contra resultado ambíguo registrado, duas execuções podem fazer o efeito antes da persistência. `AgentEngine.php:597–604` usa chave por correlationId (novo a cada run). `WorkflowEngine.php:61–151` carrega workflows de mensagem ativos e retoma esperas sem identidade de evento nessa assinatura; avaliar corrida com scheduler/resume por aprovação.

**Proposta:** reservar/chamar CAS em tabela existente ou registro de operação antes da chamada (pending/running/succeeded/failed/ambiguous), com chave de negócio estável e hash de payload; relógio/lease de execução; não manter transação aberta durante HTTP. Chaves diferentes para operações realmente distintas. Proteger execução de aprovação e retomada de fluxo com claim único. Quando ERP não oferece idempotência, exigir consulta/reconciliação e jamais repetir gravação incerta. Expandir testes concorrentes Postgres/Redis e simular timeout pós-commit no ERP.

**Aceite:** duplicação concorrente de tool write e de aprovação gera uma chamada externa; replay recupera resultado; timeout pós-efeito não causa novo efeito antes de reconciliação.

### P0.4 — Um portão de implantação e operação para todos os caminhos

**Evidência:** `app/Services/Agency/ProjectDeployment.php:76–120` controla reply de piloto, mas reset desliga apenas bot e engine. `app/Services/Autopilot/OperationControl.php:14–60` ativa piloto, agenda e envio automático sem consultar explicitamente AgencyProject. `AutopilotService.php:81–126` verifica flags próprias e pausa. Verificar se outros pontos de entrada já impedem esses caminhos. Não considerar uma liberação de atendimento equivalente a aprovação de campanhas/triggers/tools.

**Proposta:** centralizar autorização operacional por tenant, finalidade, canal, versão, ambiente e status/release. Reutilizar KillSwitchService e OperationControl; validar em jobs de envio, autopilot, tool writes e workflow triggers/retomadas. Em draft/review/tested/ready apenas sandbox; piloto limitado a contatos e canais explicitamente autorizados; ativo somente para escopos aprovados. Voltar à revisão pausa o que foi afetado, impede jobs antigos de executar e preserva histórico. Empresas antigas sem AgencyProject continuam no caminho legado documentado, com controles de segurança e migração opcional. Distinguir pausa de novas prospecções, pausa de atendimento, pausa de escrita e emergência global.

**Aceite:** Job enfileirado antes da pausa não envia nem muta; ativação pelo painel antigo/CLI não contorna projeto em rascunho; piloto não alcança terceiros; fluxo legado segue estável.

### P0.5 — Agenda real e agendamento confirmado

**Evidência:** `app/Services/Agenda/SellerCalendar.php:40–74` lê busy times por iCal e retorna lista vazia se não há URL; em falhas pode usar cache anterior. `MeetingService.php:36–104, 173–190` persiste reunião com slot_key, envia convite por e-mail ao vendedor e notifica dono. O serviço atual não oferece escrita OAuth direta e verificação de evento no Google/Microsoft Calendar. A chave de slot exato não é prova de ausência de sobreposição de intervalos em todos os cenários. `ToolPresets.php:16–18` marca agendar_reuniao como write critical; teste confirma aprovação humana, o que conflita com o fluxo hands-free do projeto quando o lead já consentiu. `AutoRespondJob.php:233–259` também possui caminho legado de reunião decidida pela resposta estruturada.

**Proposta:** interface CalendarProvider para calendário interno/iCal leitura/Google ou Microsoft com OAuth; começar pelo calendário usado pelo Guilherme, quando conectado. Não oferecer slots se o calendário externo obrigatório estiver desconectado, com erro ou stale além da tolerância. Contrato comum BookingIntent com source_message_id, lead, oferta de slots, fuso, escolha inequívoca do prospect, duração, buffer, vendedor e versão aprovada. Confirmação explícita pelo contato permite somente essa escrita limitada (não desclassificar genericamente ferramentas críticas nem remover aprovações de ERP/pagamento). Revalidar opt-out, disponibilidade e sobreposição sob lock do recurso/seller; reserva local, criação idempotente no calendário externo, confirmação do ID do evento, persistência, notificação e CRM; estados reserved/pending_external/confirmed/failed/ambiguous, com reconciliação/compensação. Reagendar/cancelar no mesmo contrato.

**Aceite:** dois leads concorrentes não reservam slots sobrepostos; ambiguidade do contato não agenda; indisponibilidade externa não é anunciada como confirmação; agenda do dono conectada e eventos realmente criados na conta de teste; confirmação e resumo entregues somente após sucesso.

### P1.1 — Briefing vira plano operacional, não apenas prompt

**Evidência:** `AiAutoSetupService.php:139–255, 408–473, 535–607, 762–768, 933–940`; o briefing de empresa longo foi corrigido, mas instruções salvas ainda limitadas a 4 mil caracteres e briefing de agente individual é cortado em 4 mil. `BriefingProjectPlan.php` suporta até 4 agentes adicionais, 4 workflows de até 10 passos, 3 gatilhos e apenas 3 ferramentas internas permitidas na geração, sem passos tool nessa fase. Sugestões e cenários ficam como notas. Campos de configuração da campanha e autonomia não são compilados de forma completa no plano, embora autopilot já exista.

**Proposta:** evoluir classes atuais, evitar um segundo wizard. Criar representação versionada de BriefingPlan no servidor com campos estruturados por domínio: empresa/ICP, oferta, persona, agentes/canais, sources/eligibility, prospecting policy, orçamento, horários/agenda, follow-ups, módulos, workflows, tools e integrações, RBAC, DNS, dados a confirmar, métricas e testes. Guardar texto original criptografado sob retenção definida, requisitos mapeados para configurações e status (atendido/pendente/incompatível). Extrair por blocos se necessário; nunca descartar requisito silenciosamente. Os prompts carregam apenas contexto relevante; controles críticos são código/policy, não instrução textual. Para cada integração indicada, pré-configurar binding em rascunho com capabilities e checklist; exigir credencial fornecida pelo responsável e endpoint verdadeiro, teste de contrato e escopo. Não inventar dados, preços ou horários. O agente Alex pode usar nome e tom consultivo, sem se passar por humano; se perguntado, responder que é assistente virtual da agência.

### P1.2 — Prévia durável, revisão e confirmação idempotentes

**Evidência:** `app/Jobs/GenerateTenantBriefingPreview.php:18–61`; cache de solicitação expira em 3 min, processamento em 4 min, resultado em 15 min e job tem tries=1. `app/Livewire/Admin/CreateTenantWizard.php:247–335` confirma a partir da prévia Livewire; não há identificador de provisionamento idempotente nessa chamada. O fluxo retorna prévia quando possível, mas não há histórico durável de versões da proposta nessa estrutura.

**Proposta:** persistir solicitações/revisões com UUID, autor/tenant quando disponível, hash, status, progresso de etapas, tentativa, falha, plano validado, expires_at e project_id; fila dedicada briefing com timeout/backoff. Reabrir e retomar prévia em outra sessão; custo associado a solicitação, cancelamento cooperativo. Confirmação repetida usa o mesmo resultado via identificador único. Revisão apresenta diff antes/depois, cobertura de requisitos e validação final. Geração sem nome oficial da agência aceita nome interno provisório claramente marcado, sem publicação pública; contato/e-mail não confirmado deve ter pendência, não convite fictício. Manter os limites de segurança; apenas ampliar quando necessário.

**Aceite:** reload/expiração de cache/worker reiniciado não apagam briefing salvo; confirmar duas vezes cria uma única empresa; requisitos pendentes não desaparecem ao revisar; campos alternados não mudam sem diff e validação. Incluir fixture com o briefing comercial completo, com requisito sentinela no final.

### P1.3 — Homologação de projeto completo, não uma resposta isolada

**Evidência:** `ProjectDeployment.php:123–160, 244–255` guarda hash de config de uma AgentVersion de atendimento e exige exatamente 1 atendimento ativo publicado. `ProjectManager.php:69–123` aprova após uma simulação com substring/handoff. Isso limita projetos com vários canais/agentes de atendimento e não cobre mudanças em especialistas, workflows, docs, tools, políticas e integrações. A prévia já suporta vários agentes especializados; a prova de implantação precisa acompanhá-los.

**Proposta:** manifest de release imutável com mapeamentos canal→agente→versão, especialistas, fluxos, bases revisadas (hash de conteúdo), tools e contratos de integração, política de prospecting e agenda (sem incluir segredo), requisitos e testes. Persistir resultados server-side e atrelar aprovação à release. Simulação abrangente por cenário, conversa multi-turn, tool mocks, handoff, recusa, falta de conhecimento, opt-out e erros. Retestar dependências quando modificadas; publicação por canal/escopo e rollback para release anterior. Um projeto por empresa pode bastar no início (agency_projects.empresa_id é unique); adicionar muitas releases/perfis ao mesmo projeto antes de considerar múltiplos contratos/projetos por tenant.

**Aceite:** dois canais com agentes distintos passam por piloto próprio; modificar especialista/fluxo/tool/base invalida teste pertinente; só release validada pode ativar; respostas e runs registram versão; rollback preserva histórico.

### P1.4 — Replicação de soluções realmente completas

**Evidência:** `ProjectManifest.php:29–55, 87–155` exporta somente agentes de atendimento, usa allowlist que exclui vínculos de delegados/ferramentas/conhecimento, remove IDs em workflows; `TenantProvisioner.php:406–435` cria agente sem tipo explícito. Manifesto atual é útil para parcial, não reproduz todo o projeto comercial e agentes/relacionamentos de forma fiel.

**Proposta:** manifesto v2 com alias lógico estável por agente/fluxo/tool, tipo, role, dependências, políticas, testes, módulos, campos, capacidades de integração e versão do template. Importar em duas fases, criar entidades e resolver vínculos no tenant destino; relatório antes de aplicar com criar/conflito/manter/pendência. Exportar estrutura e conhecimento genérico aprovado, nunca credenciais, dados/contatos de clientes, PII ou documentos privados; conhecimento e canais específicos são bindings pendentes. Backward compatibility v1 e migração explícita. Não sobrescrever customizações do cliente; upgrade de template por diff.

**Aceite:** roundtrip de atendimento + especialista + prospecção + workflow com tool/ai_decision preserva grafo, sem IDs da origem; segunda importação não duplica; sem conexão/configuração real permanece em rascunho.

### P1.5 — Configuração de prospecção orientada a campanhas e objetivos

**Evidência:** `AutopilotService.php:54–67, 257–345, 390–395` deriva targets de tipo_cliente_alvo, descrição, raio e cadência de tenant; já seleciona candidatos qualificados, limita quotas e suspende busca quando agenda cheia. `config/prospecting.php:4–5` exige permissão por padrão; ContactEligibility aplica opt-out, permissão, identidade, handoff e validade. Preservar esses controles.

**Proposta:** CampaignPreset/ProspectingPolicy (preferir estender ProspectingSearch e configuração existente; nova tabela só se campanhas simultâneas exigirem): nicho, região, casos de uso, exclusões, critérios ICP/fit e intenção, canais autorizados, fontes e evidências, limites/cadência, prazo e objetivo, elegibilidade do destinatário, capacidade da agenda, variações de mensagens aprovadas, custo máximo, regras de parada. Pesquisa pode ser automatizada com fontes permitidas, mas empresa encontrada não é automaticamente elegível para envio. Sem permissão, manter fila research_only e criar estratégia de aquisição de opt-in, não contornar regras por número alternativo, API não oficial ou mudança de IP. Channel policies e templates oficiais quando exigidos. Operação para o próprio negócio: selecionar uma região/nicho, piloto e após aceitação expandir, nunca disparo indiscriminado.

**Aceite:** empresa pode operar mais de um nicho sem perder rastreabilidade; cada lead tem origem e fatos/hipóteses distinguidos; restrições por campanha/tenant e dedupe por identidade; opt-out interrompe cadência, callbacks e envio futuro; nenhum envio sem elegibilidade.

### P2.1 — Métricas de negócio e cobrança

**Evidência:** `ProjectMetrics.php:17–27, 51–63` mede leads criados na janela que IsQualified, reuniões e custos no escopo do tenant. Lead::isQualified não equivale necessariamente a oportunidade comercial qualificada pelo vendedor. A janela de métricas começa no piloto, podendo misturar custo/volume de canais e atividades diferentes; status de conversão não tem toda a atribuição necessária. Quotas e ledger guardam implantação e consumo, mas isso não equivale a cobrança recorrente integrada ao contrato.

**Proposta:** milestones e atribuição por campanha, agente/canal/release e origem da reunião; separar lead elegível, conversa respondida, qualificação comercial confirmada, reunião confirmada, comparecimento e proposta/fechamento; registrar denominadores e data de evento. Dashboard custo por resultado, custo real (IA, fornecedores, infra rateada, suporte), margem e limite mensal. Medir p50/p95 de resposta e pendências de operação. Usar TenantQuota/UsageRecord e AgencyProject existentes. Depois de validar receita inicial, registrar fee implantação + mensalidade + franquias/excedentes, vigência, SLA e export/fatura manual; cobrança integrada com gateway escolhido em fase separada. Não inventar ROI ou preço do cliente.

### P2.2 — White label e operação em escala pequena

**Evidência:** DomainService já registra, verifica DNS, provisiona TLS, atualiza e desabilita; supervisor atual propõe seis workers default e dois default/enrichment. Não há comprovação desta auditoria de DNS, TLS, capacidade ou filas em produção.

**Proposta:** usar wildcard de domínio da agência e TLS quando configurado; domínio customizado de cliente com DNS/ownership/TLS validado e tenant resolver estrito; cache/queue/storage/channels sempre escopados, sessões e broadcasts testados. Healthcheck em cada tenant e painel de pendências com ação concreta. Separar filas inbound/reply, outbound, AI briefing, tools/workflows, scheduled/enrichment, import pesado conforme carga; priorizar atendimento sobre tarefas de pesquisa, limites por empresa/canal e circuit breaker, backoff para 429/5xx. Redis para locks/cache/queues compartilhados com métricas; Postgres de operação quando concorrência justificar, sem alterar banco da Receita. Medir CPU, RAM, fila, tokens e latência; ajustar workers pelo resultado. Verificar migração channel_scope_id em cópia de produção e rollback: após surgirem conversas distintas por telefone/canal, restaurar unique anterior pode colidir; rollback de código preserva schema/histórico ou exige migração de dados controlada.

### P2.3 — Conhecimento e segurança de manutenção

KnowledgeService tem busca lexical com chunks e sinônimos, limpeza de dados a revisar. Melhorar ingestão de documentos aprovados, fonte/data/validade e política de retenção/remoção definitiva; proteger contra instruções injetadas em sites/documentos, nunca permitir que conteúdo externo conceda ferramentas. Medir recall/precisão em perguntas do cliente antes de adicionar embeddings/pgvector; usar FTS/índices se necessário. Segredos criptografados, rotação, log redigido, escopos por tool/agent/tenant, testes de SSRF e isolamento, revisão de arquivos e dados exportados. Estabelecer backup/restauração e CI (Pint, PHPUnit, frontend build e smoke em bancos de teste), branch protection e deploy gradual. Verificar disponibilidade de CI no ambiente ao executar.

## 3. Arquitetura-alvo incremental

```mermaid
flowchart TD
  A[Briefing texto ou áudio] --> B[Plano versionado e cobertura]
  B --> C[Prévia e revisão]
  C --> D[Provisionamento idempotente em rascunho]
  D --> E[Release: empresa, domínio, agentes, policies, fluxos, tools]
  E --> F[Simulações e checklist]
  F --> G[Piloto em canais e contatos autorizados]
  G --> H[Ativação por escopo]
  H --> I[Eventos WhatsApp, CRM, pesquisa e agenda]
  I --> J[Guardas de operação e elegibilidade]
  J --> K[Router + policy + workflows]
  K --> L[AgentEngine ou ProspectingAgentAdapter]
  L --> M[ToolExecutor / BookingIntent]
  M --> N[Outbox / execução / reconciliação]
  N --> O[CRM, auditoria, métricas e notificações]
```

Manter Empresa como tenant, Brand/Domain para identidade, Agent/AgentVersion e AgentRun para execução, Workflow/WorkflowVersion e WorkflowRun no motor, WhatsAppChannel + Conversation para roteamento, Integration/Tool/ToolRun para capacidades, AgencyProject para ciclo de entrega, UsageRecord/TenantQuota para consumo. Entidades novas apenas onde lacunas não forem atendidas: solicitações/revisões persistentes de briefing, releases e resultados de homologação, tentativa de efeito/outbox, intenções de agendamento, campanhas se necessário. Nomes sugeridos, não afirmar que as classes novas já existem.

### Configuração-alvo do briefing (exemplo conceitual, não schema atual)

```yaml
schema_version: 2
company:
  name: null # sem marca pública até ser confirmada
  internal_label: agencia
  locale: pt_BR
  timezone: America/Sao_Paulo
  offer: Projetos personalizados de agentes, automação e integração de sistemas
  pricing: implantacao_e_mensalidade
agents:
  - key: alex
    role: consultor_comercial
    objective: qualificar_e_agendar
    tone: natural_consultivo
    transparency: assistente_virtual_se_perguntado
    tools: [consultar_agenda, agendar_reuniao, transferir_atendimento]
prospecting:
  enabled: false # só habilitar após piloto e autorização
  permission_required: true
  sources: [bases_e_sites_empresariais_permitidos]
  followup_days: [2, 5, 10] # default sugerido, sujeito à permissão e regras
  stop_on: [opt_out, recusa, handoff, booking, invalid_contact]
calendar:
  provider: pending
  require_fresh_availability: true
  duration_minutes: 30
  buffer_minutes: 15
  min_notice_hours: 24
  max_offered_slots: 3
  booking_requires_explicit_acceptance: true
activation:
  initial_status: draft
  outbound_automatic: false
  integration_writes: false
  release_tests_required: true
  budget: pending
```

Fatos, horários reais, credenciais, domínio real, preço fechado e limites de campanhas devem ser confirmados ou integrados; defaults devem constar na revisão. Nenhum disparo real ao criar o projeto.

## 4. Fluxo do próprio agente comercial Alex

1. Define nicho prioritário e critérios de ICP (ex. imobiliárias de SC), dor e oferta de diagnóstico. A pesquisa automatizada identifica empresas por fontes autorizadas e registra evidência. Verifica pertinência, qualidade e duplicidade.
2. Lead sem autorização de canal permanece research_only. Lead elegível segue para abordagem personalizada baseada em fatos verificáveis, sem elogio/diagnóstico inventado. Identificar a agência e fornecer saída simples.
3. Usa memória comercial, cargo do interlocutor e perguntas curtas: volume de atendimentos, ferramentas atuais, desafios e urgência. Classifica intenção: interessado, não agora, não interessado, outro responsável, pedido de humano.
4. Se houver abertura real, propõe reunião de diagnóstico. Consulta calendário conectado sem expor eventos privados, mostra até três horários verificados. Não afirma estar livre sem verificar.
5. Após escolha inequívoca do prospect, registra BookingIntent e reserva slot válido; confirma reunião somente após backend confirmar agenda e, quando conectado/necessário, evento externo. Caso esteja ocupado, apresenta alternativas.
6. Notifica Guilherme com nome da empresa, contatos autorizados, problema, sistema atual, oportunidade, origem dos fatos, reunião, link e histórico relevante. Atualiza CRM. Encerra follow-up de aquisição após reunião.
7. Follow-ups apenas enquanto elegíveis, dentro de datas/limites e sem insistir quando recusar. Orçamento/contrato e fechamento ficam com Guilherme. Prova social só quando real.

## 5. Experiência de gestão ideal

### Agência (superadmin)

- Visão de clientes/projetos, etapa atual, próximas pendências e riscos.
- Novo projeto → briefing → arquitetura e estimativa → revisão → criar rascunho.
- Estúdio organizado por Objetivo e resultado, Agentes, Fluxos, Conhecimento, Integrações, Canais, Domínios, Operação e Versões.
- Painel de testes/release com comparação e botão de piloto seguro; ativação só em escopos aprovados.
- Clonar template/projeto → revisar diferenças → conectar recursos reais.
- Painel central de operação: mensagens presas, integrações indisponíveis, calendários desatualizados, custos e capacidade.
- Cobrança e suporte por cliente após o core estar pronto.

### Cliente

- Identidade visual, domínio/subdomínio, atendimento/caixa de entrada, leads, agenda, métricas e acesso conforme permissões.
- Pode assumir atendimento e ver histórico; gerenciar dados comerciais autorizados.
- Não precisa conhecer stack, prompts internos, chaves ou configurar engine.
- Novos módulos aparecem quando contratados e habilitados; usar ModuleRegistry e políticas existentes.

## 6. Roadmap com prioridades e critérios de parada

Estimativa de esforço de desenvolvimento para uma pessoa familiarizada com o repo, com tempo dedicado: **15–25 dias úteis** para P0/P1 e piloto; prazo real depende da disponibilidade do Guilherme, integrações e ambientes. P2 não deve bloquear primeiras vendas. Implementar PRs pequenos e testáveis.

| Etapa | Esforço indicativo | Entregas e condição de saída |
| --- | --- | --- |
| 0. Baseline | 1 dia | Branch de evolução, dados sintéticos, suíte atual com relatório, build, migrações e backup em sandbox. |
| 1. Confiabilidade | 4–6 dias | P0.1–P0.4; proteção de fallback, retries de resposta, tool claim, gate operacional e zero duplicação nos testes. Pode dividir em PRs. |
| 2. Agenda + Alex | 3–5 dias | P0.5, conectar calendário de teste, confirmação explícita, cenário comercial ponta a ponta e relatório de custo. Rodar apenas com contas/contatos de teste. |
| 3. Briefing e release | 4–7 dias | P1.1–P1.3: configuração de operação pelo briefing, persistência, validação e provas de release multiagente; usar Alex como fixture. |
| 4. Replicação e primeiro nicho | 3–6 dias | P1.4–P1.5, manifesto v2, campanha organizada por ICP, template de imobiliária ou atendimento integrado ao cliente piloto. |
| 5. Operação comercial | Contínuo | P2: métricas, billing, monitoramento, retenção, conectores mais pedidos e otimização guiada por uso. |

Não iniciar múltiplos agentes por padrão. Começar com um Alex, um canal homologado e uma campanha elegível. Delegar para especialista apenas quando a separação de tarefas trouxer resultado. Não criar novo app a cada novo cliente.

### Testes obrigatórios antes da liberação

- Baseline existente + casos novos das classes relevantes: AgentRouterTest, AgentEngineTest, HandsFreeAutonomyTest, AutonomousFlowTest, ToolExecutorTest, WorkflowRunSafetyTest, AgencyProjectTest, AiAutoSetupAndRecommendedImprovementsTest, MeetingTest, SellerAgendaTest, TenantIsolationTest, LivewireTenantIsolationTest, WhatsAppCloudWebhookTest, WuzapiWebhookTest.
- Concorrência real em Postgres/Redis; retries, queue worker restart, duplicidade e dead-letter/incident.
- Webhook duplicado e assinatura inválida; sessão, domínio, Reverb e APIs de outro tenant; documentos e prompt injection; configuração/segredos e endpoint SSRF.
- Projeto em draft/tested/pilot/active/reset; dois canais e diferentes agentes; publicar nova versão invalida prova correta; manifest roundtrip.
- Agenda desconectada, stale, fuso, duas reservas sobrepostas, erro externo após commit, reagendamento, cancelamento e confirmação explícita.
- Fluxo Alex: lead não autorizado (não envia), elegível, resposta, qualificação, recusa/opt-out, oferta de slot, escolha, reserva, confirmação, notificação do dono.
- Métricas e logs com correlação sem dados excessivos; gastos limitados, fallback bloqueado; build frontend e migrações aplicadas/reversíveis em cópia.
- Piloto real só após configurar contas, calendário, domínio, permissões de contato, limites de orçamento e monitoramento. Não registrar como aprovado só com mocks.

## 7. Comando único para Codex/Claude Code

> Você é arquiteto e engenheiro responsável pela evolução incremental do ZapLeads para uma agência white label de agentes personalizados, com implantação + mensalidade. Leia o repositório atual, AGENTS.md se existir, docs/evolution, este plano e o histórico git. Compare com a referência 2f1df965f1b438f37b840fb4a3521942a814dca5; classifique achados corrigidos, vigentes e inconclusivos antes de implementar. Preserve todas as funcionalidades em produção, stack Laravel/Livewire, tenants, canais e agentes existentes, CRM, prospecção, agenda, templates, domínios e integrações. Não reescreva o sistema e não introduza tecnologia ou tabelas sem justificativa. Trabalhe em branch de desenvolvimento com alterações aditivas, testes e pequenos commits. Rode baseline, documente falhas preexistentes e proteja dados usando banco e contas de teste. Execute o roadmap por etapas P0→P1→P2 e pare se os critérios de aceite críticos falharem: (1) alinhar fallback, quota e kill switch do atendimento e prospecção; (2) idempotência end-to-end, resposta única e outbox para efeitos externos; (3) reservar ToolRun antes de escrita, reconciliar resultados ambíguos e proteger workflow/approval; (4) impor uma política de implantação/pausa para todos os fluxos, preservando legado; (5) unificar agenda interna e integração de calendário, BookingIntent com aceite do contato e confirmação real; (6) evoluir briefing text/audio para plano estruturado, durável, versionado, revisável e idempotente com cobertura de requisitos; (7) homologar release inteira por canal/agente/fluxo/tools/knowledge com testes persistidos e rollback; (8) manifesto portátil v2 com referências lógicas, replicação segura, templates e campanha orientada a ICP; (9) métricas de resultado, custo e painel de operação. Faça o projeto interno Alex, consultor comercial natural e transparente sobre ser assistente virtual se perguntado, sem alegar ser humano. Configure a jornada pesquisa → elegibilidade → abordagem → qualificação → follow-up permitido → disponibilidade real → aceite explícito → agendamento → notificação ao dono/CRM. Não crie fatos, contatos, credenciais, horários ou domínio fictícios como se fossem verdadeiros. Não envie mensagens a terceiros, não conecte contas reais, não ative automações ou cobre clientes durante implementação. Trate briefing incompleto como pendência, nunca como permissão. Use fakes e ambientes de teste. Preserve proteção de opt-out, autorização de envio, escopo de tenant, segurança de ferramentas, auditoria e custos. Não publique/agende operação real sem configuração e homologação. Após cada etapa rode os testes impactados e baseline quando viável; inclua testes de concorrência e falhas externas. Entregue diff, lista de arquivos, testes com resultados efetivos, migrações, flags, instruções de deploy/rollback, razões das decisões, riscos remanescentes e atualização de docs/evolution/PROGRESS.md. Não declare aprovação de operação real com evidência simulada.

## 8. Fontes técnicas principais

Todos os links abaixo apontam à versão auditada do GitHub.

- [AiAutoSetupService](https://github.com/GuilhermeJeske1006/zapLeads/blob/2f1df965f1b438f37b840fb4a3521942a814dca5/app/Services/Admin/AiAutoSetupService.php), [BriefingProjectPlan](https://github.com/GuilhermeJeske1006/zapLeads/blob/2f1df965f1b438f37b840fb4a3521942a814dca5/app/Services/Admin/BriefingProjectPlan.php), [GenerateTenantBriefingPreview](https://github.com/GuilhermeJeske1006/zapLeads/blob/2f1df965f1b438f37b840fb4a3521942a814dca5/app/Jobs/GenerateTenantBriefingPreview.php).
- [AgentRouter](https://github.com/GuilhermeJeske1006/zapLeads/blob/2f1df965f1b438f37b840fb4a3521942a814dca5/app/Services/Agents/AgentRouter.php), [AgentEngine](https://github.com/GuilhermeJeske1006/zapLeads/blob/2f1df965f1b438f37b840fb4a3521942a814dca5/app/Services/Agents/AgentEngine.php), [ProspectingAgentAdapter](https://github.com/GuilhermeJeske1006/zapLeads/blob/2f1df965f1b438f37b840fb4a3521942a814dca5/app/Services/Agents/ProspectingAgentAdapter.php), [AutoRespondJob](https://github.com/GuilhermeJeske1006/zapLeads/blob/2f1df965f1b438f37b840fb4a3521942a814dca5/app/Jobs/AutoRespondJob.php).
- [ProjectDeployment](https://github.com/GuilhermeJeske1006/zapLeads/blob/2f1df965f1b438f37b840fb4a3521942a814dca5/app/Services/Agency/ProjectDeployment.php), [ProjectManifest](https://github.com/GuilhermeJeske1006/zapLeads/blob/2f1df965f1b438f37b840fb4a3521942a814dca5/app/Services/Agency/ProjectManifest.php), [ProjectMetrics](https://github.com/GuilhermeJeske1006/zapLeads/blob/2f1df965f1b438f37b840fb4a3521942a814dca5/app/Services/Agency/ProjectMetrics.php).
- [ToolExecutor](https://github.com/GuilhermeJeske1006/zapLeads/blob/2f1df965f1b438f37b840fb4a3521942a814dca5/app/Services/Tools/ToolExecutor.php), [ToolPresets](https://github.com/GuilhermeJeske1006/zapLeads/blob/2f1df965f1b438f37b840fb4a3521942a814dca5/app/Services/Tools/ToolPresets.php), [WorkflowEngine](https://github.com/GuilhermeJeske1006/zapLeads/blob/2f1df965f1b438f37b840fb4a3521942a814dca5/app/Services/Workflows/WorkflowEngine.php).
- [AutopilotService](https://github.com/GuilhermeJeske1006/zapLeads/blob/2f1df965f1b438f37b840fb4a3521942a814dca5/app/Services/Autopilot/AutopilotService.php), [OperationControl](https://github.com/GuilhermeJeske1006/zapLeads/blob/2f1df965f1b438f37b840fb4a3521942a814dca5/app/Services/Autopilot/OperationControl.php), [ContactEligibility](https://github.com/GuilhermeJeske1006/zapLeads/blob/2f1df965f1b438f37b840fb4a3521942a814dca5/app/Services/Prospecting/ContactEligibility.php).
- [SellerCalendar](https://github.com/GuilhermeJeske1006/zapLeads/blob/2f1df965f1b438f37b840fb4a3521942a814dca5/app/Services/Agenda/SellerCalendar.php), [MeetingService](https://github.com/GuilhermeJeske1006/zapLeads/blob/2f1df965f1b438f37b840fb4a3521942a814dca5/app/Services/Agenda/MeetingService.php).
- [Execução documentada do plano anterior](https://github.com/GuilhermeJeske1006/zapLeads/blob/2f1df965f1b438f37b840fb4a3521942a814dca5/docs/evolution/EXECUCAO_PLANO_AGENCIA.md).

**Recomendação final:** use Alex como projeto zero da agência e trate cada primeiro cliente como oportunidade de criar ou melhorar um template replicável. A experiência de provisionamento por IA avançou; o gargalo passou a ser execução end-to-end confiável, release testada e calendário integrado. Evite gastar semanas em features genéricas antes de validar o ciclo comercial.
