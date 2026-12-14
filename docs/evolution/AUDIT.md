# Fase 0 — Auditoria e Baseline

Data da auditoria: 2026-12-14  
Base de código: `ZapLeads` (branch atual, HEAD `5be037c` antes das alterações de evolução).

## 1. Stack Real Descoberta

| Camada | Tecnologia real no repositório |
|---|---|
| Linguagem / Runtime | PHP `^8.2` (executado em PHP 8.5.9 local) |
| Framework web | Laravel `12.x` + Laravel Breeze (Blade) |
| Interface reativa | Livewire `4.2` + Alpine.js + Tailwind CSS v4 + Vite |
| Banco principal | SQLite em dev/testes (`:memory:` no PHPUnit); compatível com PostgreSQL em produção |
| Banco auxiliar CNPJ | PostgreSQL dedicado (`receita`, porta 5433 via `docker-compose.yml`), somente leitura para a aplicação |
| Banco auxiliar Places | SQLite local (`storage/app/places/places.sqlite`) importado via DuckDB / Overture Maps |
| Filas / Agendamento | Laravel Queue (`default`, `enrichment`, `receita`) + Laravel Scheduler (`routes/console.php`) |
| Tempo real | Laravel Reverb / Pusher (`routes/channels.php`) |
| IA | Anthropic Claude SDK (`anthropic-ai/sdk`), centralizado em `App\Services\AIService` (tiers `fast` e `quality`) |
| Transcrição de áudio | OpenAI / Groq via `App\Services\Transcription\AudioTranscriber` |
| WhatsApp | Contrato `App\Services\WhatsApp\Contracts\WhatsAppProvider` (WuzAPI) + Twilio SDK em `App\Services\WhatsAppService` |
| Pagamentos | Laravel Cashier / Stripe (`BillingController`, `PlanoStep`) |
| Testes | PHPUnit `11.5` (`phpunit.xml`), Guzzle `MockHandler` para Claude, `Http::fake` para WuzAPI |

## 2. Fluxo Completo de Prospecção Mapeado

1. **Pesquisa / Importação**: `ProspectingWizard` ou `AutopilotService` (`autopilot:run`) -> `ProspectingService` -> `FindInternetLeadsJob` -> `PlacesProviderInterface` (`OvertureProvider` padrão, `GooglePlacesProvider`, `MapboxPlacesProvider`). Progresso via `ProspectingSearch::advance()` + broadcast `ProspectingSearchUpdated`.
2. **Enriquecimento e Contatos**: `EnrichLeadJob` -> `LeadEnrichmentService` (cascata de `Steps/`: `GooglePlaceDetailsStep`, `WebsiteScrapeStep` via `SafeHttp` + `Throttle` + `RobotsTxt`, `CnpjMatchStep` / `CnpjStep` via `CnpjLookup`, `WhatsAppCheckStep`, `LineTypeStep`, `WebResearchStep`, `ContactResolverStep` -> `lead_contacts` e `leads.telefone` / `telefone_e164`).
3. **Qualificação e Score**: `ScoreLeadsJob` -> `LeadScoringService` + `AIService::avaliarLeads()` (`lead_score` v2 = 40% fit + 25% contact confidence + 20% pain + 15% proximity).
4. **Abordagem e Revisão**: `OutreachService::request()` -> `GenerateOutreachDraftJob` -> `OutreachWriter` (`AngleExperiment` A/B em 3 ângulos + `OutreachMessageValidator`) -> `OutreachDraft` (`Leads/OutreachQueue`).
5. **Envio e Cadência**: `OutreachService::approve()` -> `OutreachScheduler` (horário comercial no fuso da empresa, teto diário por canal, espaçamento 45–120s) -> `SendOutreachDraftJob` / `SendWhatsAppMessageJob` -> `WhatsAppService` (`WhatsAppProvider` / Twilio). Falha final chama `OutreachService::markUndelivered()`. Após primeiro envio, `FollowUpCadence` agenda D2/D5/D10.
6. **Recebimento, Opt-Out, Indicação e Bot**: `POST /webhook/wuzapi` (`ValidateWuzapiSignature` + dedupe em cache) ou `POST /webhook/twilio` (`ValidateTwilioSignature`) -> `InboundMessageService::store()` -> `ProcessInboundMessageJob`:
   - `transcribe()` (áudio via `AudioTranscriber`);
   - `checkOptOut()` (`OptOutDetector` -> bloqueia conversa, cancela reuniões, sequências e rascunhos pendentes, checa saúde do canal);
   - `ContactIdentityService::rejectWrongRecipient()` e `ReferralService::learnFrom()`;
   - Agenda `AutoRespondJob` com delay humano (`BOT_REPLY_DELAY_MIN..MAX`).
7. **Condução pela IA, Agenda, Materiais e Handoff**: `AutoRespondJob`:
   - Verifica `bot_ativo`, `botMayReply()`, janela de burst (apenas última mensagem responde), limite diário (`DAILY_LIMIT = 15`), áudio não ouvido.
   - Se `ReplyPlaybook::for($conversation)` existe (prospect): `AIService::conduzirProspeccao()` + `CallbackService` + `MeetingService` / `AvailabilityService` / `SellerCalendar` + `SalesMaterial` + `OutreachService::askForHuman()`.
   - Caso contrário (cliente não-prospect): `AgentEngine::reply()` (quando flags ligadas e há agente publicado) com fallback automático para `AIService::gerarMensagem()`.
8. **Silêncio, Retornos e Supervisão Operacional**: `conversations:silence` (`SilenceFollowUp`), `callbacks:send` (`CallbackService`), `meetings:remind` (`MeetingReminder`), `autopilot:supervise` (`AutopilotSupervisor`), `operations:heartbeat`, `operations:self-test`, `operations:digest`, `operations:health`.

## 3. Matriz de Funcionalidades Atuais

| Funcionalidade atual | Arquivo / Símbolo | Comportamento | Cobertura | Destino proposto | Risco | Estratégia de compatibilidade |
|---|---|---|---|---|---|---|
| Prospecção (busca, enriquecimento, score) | `ProspectingService`, `LeadEnrichmentService`, `LeadScoringService`, `AutopilotService` | Busca local/API, cascata de contatos, score v2, piloto autônomo | Alta (`Prospecting*`, `Enrichment/*`, `AutopilotTest`) | Manter como módulo de primeira classe (`Prospecting`) | Baixo | Intocado; manter contratos e jobs atuais |
| Abordagem, cadência e revisão | `OutreachService`, `OutreachWriter`, `OutreachScheduler`, `FollowUpCadence` | 3 ângulos A/B, validação determinística, fila de revisão, D2/D5/D10 | Alta (`Outreach*`, `FollowUpCadenceTest`, `AngleExperimentTest`) | Manter no módulo `Prospecting` / `Campaigns` | Baixo | Intocado; preservar fila de revisão e opt-out |
| Entrada WhatsApp + Opt-out + Transcrição | `WebhookController`, `InboundMessageService`, `WuzapiEventHandler`, `OptOutDetector` | Dedupe por evento, assinatura HMAC/Twilio, transcrição, opt-out, indicação | Alta (`WuzapiWebhookTest`, `TwilioWebhookTest`, `OptOutTest`, `VoiceNoteTest`, `ReferralTest`) | Preservar como `Channel Gateway` | Médio | Adaptadores aditivos; nunca inferir tenant sem canal autenticado |
| Resposta IA para prospects | `AutoRespondJob`, `ReplyPlaybook`, `AIService::conduzirProspeccao`, `ConversationSkill` | Skill de prospecção até reunião, agenda multi-vendedor, callbacks, materiais | Alta (`AIServiceTest`, `MeetingTest`, `SellerAgendaTest`, `ScheduledCallbackTest`, `SalesMaterialTest`) | Manter fluxo legado intacto até migração opt-in futura | Alto | Não alterar ramo de prospecção na Fase 3 |
| Resposta IA de atendimento (não-prospect) | `AutoRespondJob`, `AIService::gerarMensagem` | Usa `empresas.ai_persona`, `contexto_comercial` e catálogo de produtos | Média (`AIServiceTest`) | Evoluir para `AgentEngine` configurável por versão | Médio | Feature flag dupla (`AGENT_ENGINE_ENABLED` + `empresas.agent_engine_ativo`), padrão legado + fallback em falha |
| Multi-tenancy (`Empresa`) | `Empresa`, `User`, Livewire components, `routes/channels.php`, `WhatsAppService` | 1:1 `user_id` -> `Empresa`, escopo manual por `empresa_id` nas queries | Média (`LivewireTenantIsolationTest`, `WhatsAppServiceTenantTest`) | Evoluir com `TenantContext`, `empresa_users` (RBAC), `#[Locked]` e cache segregado | Médio | Aditivo (`empresa_users`), preserva `User::empresa()` 1:1 |
| Provedor WhatsApp | `WhatsAppProvider`, `WuzapiProvider`, `WhatsAppService` | Abstração WuzAPI + legado Twilio | Alta (`WuzapiProviderTest`, `WhatsAppChannelsTest`) | Manter atrás do contrato existente; expandir adaptadores na Fase 4 | Baixo | Não migrar números automaticamente |
| SSRF / Egress seguro | `App\Support\Net\SafeHttp`, `Throttle`, `RobotsTxt` | Bloqueia IPs privados, valida redirects, limita 1 MB e rate limit | Alta (`ThrottleTest`, `RobotsTxtTest`, `WebsiteScrapeStepTest`) | Reutilizar no `ToolExecutor` / `Integration Hub` (Fase 4) | Baixo | Reutilizar diretamente, sem duplicar |
| Custos e orçamento | `UsageMeter`, `DailyBudget`, `ApiUsage`, `Admin\CostsController` | Registra uso de IA/Places/Lookup e reservas por `empresa_id` | Alta (`ApiCostsTest`, `AutonomousOperationsTest`) | Reutilizar em `AgentEngine` e ferramentas (Fases 3–6) | Baixo | Já integrado em `AIService` e `AgentEngine` |
| Billing / Assinatura | `BillingController`, `PlanoStep`, Cashier Stripe | Trial 14 dias + assinatura recorrente | Baixa/Média | Preservar; evoluir metering na Fase 6 somente com aprovação | Alto | Intocado |
| Simulador | `ProspectingSimulator`, `SimulatorSandbox`, `SimulatorPanel` | SQLite descartável + `FakeWhatsAppProvider` + Claude real | Alta (`SimulatorTest`) | Estender futuramente para testar agentes configuráveis | Baixo | Intocado |

## 4. Acoplamentos e Riscos Identificados na Auditoria

1. **Memória na suíte PHPUnit**: o padrão local de 128 MB esgota durante a execução completa dos 656+ testes (`php -d memory_limit=1G vendor/bin/phpunit` executa sem estourar, pico ~147 MB).
2. **`#[Locked]` ausente em 10 componentes Livewire** que expunham `public Empresa $empresa;` (corrigido na Fase 1).
3. **Chave de cache sem `empresa_id`** em `AIService::sugerirCampanha()` (corrigido na Fase 1 usando `TenantContext`).
4. **Dependência de rede / relógio em 2 testes preexistentes**:
   - `AutonomousFlowTest` chama `places:import` sem fixar `places.release`, tentando baixar o catálogo Overture via HTTP (falha em ambiente sem internet).
   - `SimulatorTest` (2 testes) dispara `OutreachScheduler` no relógio real; fora do horário comercial (09:00–18:00), a primeira mensagem fica agendada em vez de enviada imediatamente.
5. **Tenancy 1:1 acoplado a `User::empresa()`**: operadores adicionais ou múltiplos usuários por empresa exigem `empresa_users` aditivo sem quebrar `User::empresa()`.

## 5. Baseline Reproduzível (Fase 0)

Comando reproduzível (ambiente isolado, sem envios externos):

```bash
php -d memory_limit=1G vendor/bin/phpunit
```

Resultado baseline antes de qualquer alteração (2026-12-14 08:08 BRT, sem rede externa, sem container `receita-db`):
- **Total**: 656 testes, 2247 asserções.
- **Passaram**: 624.
- **Pulados (Skipped)**: 28 (testes de `Receita/*`, pulados automaticamente quando Postgres `receita_test` na porta 5433 não responde).
- **Falhas/Erros preexistentes**: 4
  1. `Tests\Feature\AutonomousFlowTest::test_from_an_empty_base_to_a_booked_meeting` — `places:import` tenta consultar URL do catálogo Overture (bloqueada no ambiente isolado sem rede).
  2. `Tests\Feature\AutonomousFlowTest::test_the_next_autopilot_search_brings_only_places_not_seen` — mesma causa acima.
  3. `Tests\Feature\SimulatorTest::test_a_whole_conversation_changes_stages_without_sending_or_touching_real_data` — executado às 08:08 (fora da janela 09:00–18:00 de `OutreachScheduler`), deixando lead em `novo` agendado em vez de `abordado`.
  4. `Tests\Feature\SimulatorTest::test_a_referred_number_becomes_the_contact_and_gets_its_own_draft` — mesma causa de relógio acima.
