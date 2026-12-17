# Plano de implementação: três números da Veddi (oficial + dois comerciais)

Data: 17/12/2026. Base: especificação "Atualizações da prospecção e do pós-venda Veddi no FA Labs" (17/12/2026), conferida contra `main` em `55608c7`.

Este plano diz o que mudar, em que arquivo e em que ordem. A especificação explica os porquês; aqui só ficam as decisões de implementação e o que a leitura do código mudou nela.

## 0. O que a leitura do código acrescenta à especificação

| Ponto da especificação | O que o código mostra | Efeito no plano |
| --- | --- | --- |
| "Uma chave técnica libera contatos sem autorização" | `config/prospecting.php` já tem `require_permission` com padrão `true`; o bypass só existe se o `.env` puser `false` (CLAUDE.md ainda documenta `false`) | Travar em `true` fora de `local`/`testing`, como `TWILIO_WEBHOOK_VALIDATE`; corrigir CLAUDE.md |
| Seleção de canal | `OutreachService::channelFor()` cai no balanceamento quando o canal da conversa não pode enviar | Remover esse fallback quando o lead já tem responsável: adiar, não trocar de número |
| Distribuição | `AutopilotService::approach()` soma a capacidade de **todos** os canais `sendable()` | Filtrar por função `comercial` no `approach()`, nos `blockers()` e no `channelFor()` |
| Agente por canal | `AgentRouter::agentFor()` já fixa o agente do canal (`whatsapp_channels.agent_id`) | Só configurar e testar; sem código novo |
| Opt-out e reunião | `InboundMessageService.php:329` e `AutoRespondJob.php:316` chamam `MeetingService::cancelAll()` em qualquer opt-out | Separar "não quero propaganda", "não me mande nada" e "cancele a reunião" |
| Envio ambíguo | `SendWhatsAppMessageJob` tem 5 tentativas; uma exceção depois do aceite cai em `failed()` e devolve o rascunho à fila | Novo status `unknown`, sem reenvio automático |
| Cadência | `FollowUpCadence::STEPS` fixa D2/D5/D10 | Passos configuráveis; D10 desligado no início |
| Silêncio | `SilenceFollowUp` cutuca aos 15 min e avisa o dono aos 60 min | Desligar nas conversas comerciais comuns |
| Próximas ações | `OpportunityFollowUp::next()` entrega a maior parte das ações a `human`; `opportunity_tasks` já existe com `source_key` único | Estender `opportunity_tasks` com dono `bot`, em vez de criar outra tabela |
| Marcos | `lead_milestones` (único por lead/estágio) já existe | Reaproveitar para a jornada comercial |
| Transbordo | Só existe `whatsapp_channels.handoff_whatsapp` (texto) e `ChannelDirectory` (links `wa.me` para agentes de atendimento) | `HandoffCase` é novo |
| Ferramentas | `Tools/ApprovalService`, `ToolExecutor`, `approval_requests` existem | A política por ferramenta reaproveita esse caminho |
| AGENTS.md | Não existe no repositório | As regras valem do CLAUDE.md |
| Twilio | `WhatsAppChannel::PROVIDER_TWILIO` é legado e não envia; CLAUDE.md ainda descreve Twilio como caminho principal | Atualizar CLAUDE.md e a tela de canais |

## 1. Decisões que dependem de você

Sem elas dá para fazer o P0 inteiro; o P1 e o P2 param nos pontos indicados.

1. **Provedor dos três números**: Cloud API nos três (recomendado pela especificação) ou WuzAPI durante a transição? Muda a regra de template/janela de 24h (`hasSessionWindow()`) e o que dá para reconciliar no envio ambíguo.
2. **Calendário**: Google Calendar (Meet automático) ou Microsoft Graph (Teams)? O P1.5 começa pelo escolhido.
3. **Captação autorizada**: landing por segmento dentro do app (`/c/{slug}`) ou formulário externo que chama uma API? Sem uma das duas, o estoque autorizado é zero e o piloto não envia nada (comportamento correto, mas parado).
4. **Endpoints Veddi**: quais de `docs/INTEGRACAO_API_VEDDI.md` existem de fato e quem emite os eventos. O P2.3 em diante depende disso.
5. **Nomes dos assistentes** (Lia/Caio) e os textos de apresentação: confirmar antes de publicar os agentes.

## 2. P0: base operacional

Critério de saída: nos testes, nenhuma primeira mensagem sai pelo canal errado, sem autorização ou em duplicidade.

### P0.1 Função do canal

- Migration: `whatsapp_channels.funcao` (`string(20)`, padrão `comercial`, valores `oficial|comercial`). Backfill: o canal `is_default` de cada empresa com outros canais vira `oficial` **somente** se o usuário confirmar na tela; a migration não decide sozinha (deixa todos `comercial` e mostra aviso).
- `WhatsAppChannel`: constantes `FUNCAO_OFICIAL`, `FUNCAO_COMERCIAL`; `scopeProspecting()` = `sendable()` + `funcao = comercial`; `mayProspect()`; hook `saving` força `limite_diario_prospeccao = 0` em `oficial`.
- Barreiras (todas, não só a interface):
  - `AutopilotService::blockers()` e `approach()`: usar `prospecting()` em vez de `sendable()`.
  - `OutreachService::channelFor()`: canal da conversa ou do rascunho com `funcao = oficial` → `OutreachException('official_channel')`; nova seleção só entre `prospecting()`.
  - `OutboundMessagePolicy::reason()`: `purpose = prospecting` e canal `oficial` → `official_channel`. Também para `callback` a um número diferente do da conversa (já é tratado como prospecção pela checagem de permissão).
  - `SendWhatsAppMessageJob::sendLocked()`: mesma checagem, para mensagens já na fila antes do deploy.
- `Livewire/WhatsAppChannels`: seletor de função; esconde o limite de prospecção no oficial; o oficial exige um agente `atendimento` ou nenhum.
- `ChannelDirectory::destinations()`: o destino de transbordo passa a ser o canal `oficial` da empresa (não "qualquer canal com agente de atendimento").
- Strings em `lang/es.json`.

### P0.2 Responsável único pelo lead

- Migration: `leads.canal_responsavel_id` (FK `whatsapp_channels`, nullable), `leads.atribuido_em`; tabela `lead_assignments` (histórico: empresa, lead, canal, agente, motivo `inicial|transferencia|canal_removido`, `versao`, `created_at`, `encerrado_em`).
- `LeadAssignmentService::assign(Lead)`: compare-and-set (`UPDATE leads SET canal_responsavel_id = ? WHERE id = ? AND canal_responsavel_id IS NULL`), que funciona igual em SQLite e Postgres; quem perde relê o vencedor. Escolha: o canal comercial com menor `(usados hoje + pendentes) / limite` (a ordenação que já existe em `channelFor()`).
- `channelFor()`: com responsável, usa só ele. Indisponível (desconectado, pausado, `canSend()` falso) → `OutreachException('channel_unavailable')`, que é transitória: o rascunho fica pendente e o piloto passa ao próximo lead. Nunca outro número.
- `transfer(Lead, canal, motivo)`: só por ação do usuário ou remoção do canal; grava em `lead_assignments`.
- Primeira abordagem única no banco: `outreach_drafts.primeiro_contato_chave` (nullable, único) = `empresa_id:telefone_e164`, preenchido só em `etapa = 0`, sem `indicacao`, e limpo quando o rascunho vira `skipped`/`failed` por `markUndelivered()`. Hoje o `duplicate_phone` só é checado no código; com dois workers os dois passam.
- Conversa inbound em canal comercial sem responsável: o canal dela vira o responsável.

### P0.3 Autorização por finalidade

- Migration em `contact_permissions`: `base_legal` (`consentimento|legitimo_interesse|execucao_contrato`), `texto_aceito`, `versao_texto`, `origem` (`landing|ctwa|conversa_iniciada|formulario_externo|importacao_com_evidencia`), `lead_contact_id` nullable. `purpose` passa a aceitar `prospecting|marketing|support|operational`.
- `ContactPermissionService`: `allows()`/`blocks()` recebem `$purpose` (padrão `prospecting`, para não quebrar chamadas); `require_permission` ignorado fora de `local`/`testing`; `grant()` aceita as novas origens e exige `texto_aceito` + `versao_texto` para `landing`/`formulario_externo`; `revoke($empresaId, $phone, ?array $purposes)` (opt-out comercial revoga `prospecting` e `marketing`, não `support`).
- `AutopilotService::permissionRows()`: purpose como parâmetro, mesma regra do serviço.
- Conversa iniciada pelo contato num canal comercial: registra evidência `conversa_iniciada` válida só para responder (janela), nunca para cadência promocional futura. A permissão de prospecção continua exigindo aceite explícito.
- Painel do lead (`LeadDossier`): mostra origem dos dados, base legal e permissões por finalidade.

### P0.4 Estoque autorizado no piloto

- `selectionFunnel()`: passo novo `authorized` separado de `contactable`.
- `replenish()`: se `candidates` sem a regra de permissão ≥ meta do dia e `candidates` com ela = 0, não busca; registra `AutopilotEvent::recordOnce('permission_stock_empty')` e o painel `/piloto` explica o gargalo. Resolve o item 18 da validação.
- Meta diária: `piloto_abordagens_dia = 10` como valor inicial, dividido entre os comerciais; adicionar canal não sobe a meta.

### P0.5 Envio ambíguo

- `Message`: status `unknown` no `STATUS_RANK` entre `sending` e `sent`; `advanceStatus()` aceita sair de `unknown` para qualquer status do provedor.
- `WhatsAppService` (WuzAPI e Cloud): distinguir falha **antes** do envio (conexão recusada, DNS, 4xx de validação → pode repetir) de falha **depois** (timeout de leitura, 5xx sem corpo → `unknown`). O resultado ganha `ambiguous: true`.
- `SendWhatsAppMessageJob`: `ambiguous` → `advanceStatus('unknown')`, sem `release()` nem `failed()`; o rascunho fica `sent_unconfirmed`, não volta à fila.
- Comando `messages:reconcile-unknown` (a cada 5 min): o webhook de status que chegar resolve sozinho; passados 30 min sem status, o rascunho vai para revisão humana com motivo `delivery_unknown`. Não reenvia. Cloud API não tem consulta de status por id; WuzAPI também não. Isso fica documentado.

### P0.6 Opt-out × compromisso

- `OptOutDetector` devolve tipo: `stop_marketing` ("não tenho interesse", "não quero propaganda"), `stop_all` ("não me mande mais nada", "sair") e `cancel_meeting` ("cancela a reunião").
- `InboundMessageService` e `AutoRespondJob`:
  - `stop_marketing`: revoga `prospecting`/`marketing`, encerra cadência; a reunião marcada continua com lembretes.
  - `stop_all`: bloqueia a conversa; a reunião continua, os lembretes são cancelados e o dono recebe aviso para decidir.
  - `cancel_meeting`: `MeetingService::cancel()` só da reunião citada.
- Ajustar os testes de opt-out que hoje esperam o cancelamento.

### P0.7 Saúde e conhecimento

- `whatsapp_channels.ultimo_webhook_em`, gravado pelos três webhooks. `OperationHealth` passa a acusar canal sem webhook há mais de X horas em horário comercial, atraso de fila e heartbeat do scheduler (parte já existe em `automation_heartbeats`; completar).
- Knowledge (`KnowledgeService`, `documents`): `revisado_em`, `valido_ate`, `responsavel`. Documento vencido sai da busca do agente. Preço só de documento válido e marcado `tipo = preco`.
- Preencher a base comercial (preço, teste de 7 dias, módulos). Tarefa sua, não de código.

### P0: testes novos

Itens 1, 2, 3, 5, 9, 14, 18 da validação da especificação:
`ChannelRoleTest` (oficial nunca prospecta: piloto, `channelFor`, política, job na fila), `LeadAssignmentConcurrencyTest` (dois `request()` simultâneos → uma atribuição, um rascunho `etapa 0`), `PermissionPurposeTest`, `AmbiguousSendTest`, `OptOutKindsTest`, `AutopilotPermissionStockTest`.

## 3. P1: jornada até a reunião sem aprovação de rotina

Critério de saída: interessado autorizado chega a reunião confirmada sem aprovação humana de rotina.

### P1.1 Estado da jornada

- Migration em `leads`: `jornada_estado`, `jornada_motivo`, `proxima_acao`, `proxima_acao_em`. Estados: `pesquisado, aguardando_permissao, elegivel, atribuido, contato_iniciado, respondendo, qualificado, escolhendo_horario, agendado` + saídas `retorno_programado, sem_interesse, sem_resposta, numero_incorreto, aguardando_humano, opt_out, falha_tecnica`.
- `LeadJourney` (serviço): tabela de transições permitidas; cada transição grava `lead_milestones` e `audit_logs`. O `status` do funil visual continua como está e é derivado (`agendado` → `reuniao`, etc.).

### P1.2 Executor de próximas ações

- `opportunity_tasks`: `dono` (`bot|humano`), `payload` json, `tentativas`, `bloqueado_ate`, `versao`.
- `OpportunityFollowUp::next()`: `qualify_interest`, `proposal_follow_up` e retorno combinado passam a `bot` quando há permissão e canal; `humano` só para exceções tipificadas (handoff, identidade ambígua, entrega `unknown`).
- `journey:run` (a cada minuto): pega tarefas vencidas com lock por lead (`AutoRespondJob` já usa lock por lead; mesma chave), revalida com `ContactEligibility` + `OutboundMessagePolicy` e executa. Tarefa vencida depois de uma resposta nova é cancelada, não executada (item 15).
- `prospeccao_envio_automatico` ligado só aceita envio se houver permissão `prospecting` válida e canal comercial; sem isso, o rascunho espera.

### P1.3 Cadência e silêncio

- `FollowUpCadence::STEPS` vira `config('prospecting.cadence')`: D2 e D5 ligados, D10 desligado. Encerra como `sem_resposta` depois do último passo ativo.
- Retorno combinado (`ScheduledCallback`) cancela a cadência; resposta cancela tudo antes de decidir a próxima ação (já é parcialmente feito em `FollowUpCadence::stop()`; centralizar no executor).
- `SilenceFollowUp`: não cutuca nem avisa o dono em conversa comercial, exceto em `escolhendo_horario` (uma retomada após `silencio_retomada_horas`, padrão 4h, dentro do horário).

### P1.4 Qualificação

- `resources/ai/skills/conversa-ate-reuniao/SKILL.md`: uma pergunta por mensagem, responder antes de perguntar, separar evidência de hipótese, apresentação do assistente (nome do canal/agente), preço só do documento válido.
- `ReplyPlaybook`: inclui `IDENTIDADE_DO_ASSISTENTE` do agente do canal e a tabela de preços válida.
- `OutreachMessageValidator`: links permitidos por finalidade (domínio da agenda, do suporte e da documentação oficial em `empresas.links_permitidos`); a primeira mensagem continua sem link.

### P1.5 Agenda integrada

- `calendar_connections` (empresa ou vendedor, provedor `google|microsoft`, tokens criptografados, calendário fonte).
- `meetings`: `uuid`, `versao`, `externo_provedor`, `externo_evento_id`, `conferencia_url`, `sync_status` (`pendente|sincronizado|falhou|desconhecido`), `reserva_expira_em`; status novo `held`.
- Fluxo: `MeetingService::hold()` (transação local, como `book()` hoje, sem chamada de rede) → `SyncMeetingToCalendarJob` (outbox) cria o evento com `conferenceDataVersion=1` e `requestId = meetings.uuid`, e grava `privateExtendedProperty zapleads_meeting_id` → em sucesso `scheduled`; o bot só confirma o horário depois disso. Timeout: procura o evento pela propriedade antes de criar outro. Falha definitiva: libera a reserva e oferece outros horários.
- `AvailabilityService`: freebusy do provedor com cache curto; consulta que falhou não oferece horário daquele calendário (a mesma regra de `SellerCalendar`).
- Lembretes: confirmação, 24h e 1h (`MeetingReminder`), chave `meeting:{id}:v{versao}:{antecedencia}`. Remarcar sobe a versão e invalida os antigos.
- Resultado: `meetings.resultado` (`realizada|no_show|desconhecido`), padrão `desconhecido`; no-show só por evento confiável ou marcação humana.

### P1: testes

Itens 4, 6, 7, 8, 15, 16 da validação: `JourneyTransitionsTest`, `NextActionRunnerTest`, `CalendarSyncTest` (Guzzle `MockHandler`: timeout depois do aceite encontra o mesmo evento), `MeetingRescheduleRemindersTest`, `DuplicateInboundTest`.

## 4. P2: transbordo e pós-venda

Critério de saída: contratação confirmada inicia orientação coerente; dúvida ou incidente chega à equipe com contexto verificável.

### P2.1 HandoffCase

- Tabela `handoff_cases`: empresa, conversation, lead, canal de origem, `motivo` (lista fechada da seção 7 da especificação), `gravidade`, `resumo`, `tentativas`, `protocolo` (`VED-` + 6 caracteres aleatórios, único), `status` (`aberto|em_atendimento|resolvido|devolvido`), `chave_dedupe` única (`conversation:motivo:ocorrencia`).
- `HandoffService::open()`: idempotente; grava antes de responder; a mensagem cita o protocolo só depois do commit. Falhou → mensagem sem protocolo com o link do oficial.
- A conversa pausa o bot no assunto (`automation_mode = human` + `handoff_case_id`); volta só com `resolvido`/`devolvido`.
- Disparos: estágio `humano` do `AIService::conduzirProspeccao()`, falha repetida, dúvida sem fonte (Knowledge vazio), pedido explícito.
- Escalonamento interno: `OwnerWhatsAppNotifier` + e-mail conforme gravidade e horário; nada insistente ao cliente.
- Tela `/atendimento/casos` (Livewire): fila, resumo, histórico permitido.
- Canal oficial: localiza o caso pelo telefone verificado ou pelo protocolo; dados específicos só depois de `ContactIdentityService` confirmar o vínculo.

### P2.2 Política de ferramentas

- `tools.politica` (`auto|aprovacao|proibida`) por versão. Proibidas sempre: cancelamento contratual, desconto, estorno, cobrança, fiscal, chave de pagamento, acesso administrativo.
- `ToolExecutor`: escopo (empresa, cliente, filial) resolvido no servidor, nunca vindo de argumento do modelo.

### P2.3 Pós-venda (depende da decisão 4)

- Tabelas `veddi_clientes` (id externo, empresa/filiais externas, contato verificado), `customer_journeys`, `customer_milestones`, `integration_events` (inbox: provedor, `event_id` único, `occurred_at`, `schema_version`, assinatura, `processed_at`).
- `POST /webhook/veddi`: HMAC + janela de timestamp contra replay, grava no inbox e processa na fila; evento fora de ordem não regride etapa.
- `veddi:reconcile` diário pelos endpoints de consulta.
- `CustomerJourneyService`: ações da tabela da seção 8; suspende engajamento com caso aberto.
- Skill `resources/ai/skills/pos-venda-veddi/SKILL.md` e agente `atendimento` publicado no oficial.
- Lead marcado `convertido` à mão gera pendência de reconciliação, não jornada.

### P2: testes

Itens 10, 11, 12, 13, 17.

## 5. P3: otimização

- Pesos do score por variante (`LeadScoringService`, `config/scoring.php`): menos proximidade, mais necessidade confirmada; a variante atual fica como linha de base.
- `AngleExperiment` por segmento e espalhado entre os dois canais; registrar variante, versão e população.
- `FunnelReport`: opt-ins, elegíveis, aceites, entregas, respostas, agendamentos, reuniões realizadas, trials, ativados, handoffs por motivo, custo por reunião realizada.
- Resumo diário por e-mail sem pedido de aprovação.

## 6. Transversal

- Filas: `inbound` (recebimento + opt-out), `replies` (bot + agenda), `support`, `default`, `enrichment`. Ajustar `deploy/oci` (workers por fila) e `composer start`.
- Orçamento separado: `piloto_gasto_dia_usd` só para aquisição; `respostas_gasto_dia_usd` novo, e ao esgotar o bot manda aviso fixo e abre handoff.
- Documentação: CLAUDE.md (canais por função, permissão por finalidade, `unknown`, Twilio legado), `docs/OPERACAO_AUTONOMA.md`.
- Nada de envio real, ativação de campanha ou novas condições comerciais como efeito de migration. O `piloto_ativo` continua desligado depois do deploy.

## 7. Ordem de execução sugerida

| Passo | Entrega | Depende de |
| --- | --- | --- |
| 1 | P0.1 função do canal + testes | — |
| 2 | P0.2 responsável único + chave de primeiro contato | 1 |
| 3 | P0.3 + P0.4 permissão por finalidade e estoque | — |
| 4 | P0.6 tipos de opt-out | — |
| 5 | P0.5 envio ambíguo | decisão 1 ajuda, não bloqueia |
| 6 | P0.7 saúde e validade do conhecimento | — |
| 7 | P1.1–P1.3 jornada, executor, cadência, silêncio | 2, 3 |
| 8 | P1.4 qualificação e identidade do assistente | decisão 5 |
| 9 | P1.5 agenda integrada | decisão 2 |
| 10 | P2.1–P2.2 handoff e política de ferramentas | 1 |
| 11 | P2.3 pós-venda | decisão 4 |
| 12 | P3 | dados reais de P1 |

Cada passo fecha com `php -d memory_limit=1G vendor/bin/phpunit`, migration testada em SQLite e Postgres, e uma linha no CLAUDE.md quando muda regra.

Homologação final (fora do código): três números com contatos de teste autorizados, calendário real controlado, entrega observada no aparelho, áudio, reunião, lembrete, transbordo.
