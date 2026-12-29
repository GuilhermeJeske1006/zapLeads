# FA labs — CLAUDE.md

## Project

SaaS platform: digital product catalogs + WhatsApp automation + AI lead scoring.
Multi-tenant (one `Empresa` per user). Onboarding wizard before app access.

## Stack

- Laravel 12, Livewire 4, Alpine.js, Tailwind v4
- SQLite (dev), Pusher (WebSockets)
- Twilio (WhatsApp), Anthropic Claude API (AI/leads)
- Mapbox (geolocation + prospecting map)

## Dev Setup

```bash
composer start          # everything below at once (+ Reverb, receita-db, WuzAPI via WUZAPI_COMPOSE_DIR); scripts/start.sh
php artisan serve       # http://localhost:8000
npm run dev             # Vite HMR
php artisan queue:work --queue=default,enrichment  # jobs; "enrichment" runs lead enrichment
php artisan schedule:work  # autopilot:run (10 min), meetings:remind (15 min), hourly whatsapp:check-channels, monthly Receita/places imports
php artisan queue:work receita --queue=receita --timeout=14400  # the monthly Receita import (hours long)
```

Migrate + seed: `php artisan migrate --seed`
Receita (local CNPJ data, Postgres): `docker compose up -d receita-db`, then `php artisan migrate --database=receita --path=database/migrations/receita`; load with `php artisan receita:import` (≈ 7 GB download for the month; zips deleted once read); then `php artisan leads:enrich-receita` queues the existing leads to be crossed with it (free steps only, resumable; `--agora` runs here)
Deployed app (no local import): `php artisan receita:publicar` copies the local "atual" to `RECEITA_PUBLISH_URL` into a new schema and swaps when complete
Places (prospecting search, free): `brew install duckdb` once, then `php artisan places:import` (Overture Maps Places for `PLACES_UFS` into `storage/app/places/places.sqlite`; monthly via the scheduler)
Master admin: `php artisan make:master-admin`

## Production (Hostinger VPS or Oracle Cloud)

One Linux VM runs everything in Docker Compose (`deploy/oci/`, see its README): Caddy (TLS) + php-fpm + Reverb + scheduler + queue workers + Postgres (`zapleads`, `receita`, `wuzapi`) + Redis (cache/session) + WuzAPI. Hostinger KVM 1/2 (x86_64, `root@<ip>`) or OCI Always Free A1 (arm64, `ubuntu@<ip>`); `deploy.sh` sizes Postgres/FPM/workers from the VM's RAM. Release: every push to `main` deploys itself (the VM polls GitHub each minute, `deploy/oci/autodeploy.sh`, log in `/opt/zapleads/autodeploy.log`); `deploy/oci/deploy.sh <user@ip> code` deploys local HEAD and the `.env` (builds on the VM, migrates). On a small VM (`make-env.py --no-imports`) the monthly Receita/places imports run on the dev machine and go up with `deploy.sh <host> receita|places`. Secrets live in the gitignored `deploy/oci/.secrets/production.env` (`make-env.py`). Code must work on Postgres and on a case-sensitive filesystem: SQLite never enforces `string` (255) lengths, and Livewire tags resolve class names by case (`<livewire:whatsapp-channels>` ≠ `WhatsAppChannels`; reference such components by class).

## Auth

- Laravel Breeze (Blade)
- Dev login: `admin@catalogo.test` / `password`
- Onboarding middleware (`EnsureOnboardingComplete`) blocks app until empresa + plano set

## Key .env Vars

```
ANTHROPIC_API_KEY=
MAPBOX_TOKEN=
PLACES_PROVIDER=overture         # overture (local, free) | google (billed) | mapbox
PLACES_UFS=SC                    # states imported by places:import; empty = whole country
PLACES_MIN_CONFIDENCE=0.4        # Overture's certainty that a place exists
PLACES_DUCKDB_BIN=duckdb
PLACES_DISK=                     # object storage disk the places copy is published to (places:import, --publicar) and downloaded from
PLACES_AUTO_IMPORT=true          # false where DuckDB isn't installed (Laravel Cloud)
RECEITA_PUBLISH_URL=             # importing machine: the deployed app's Postgres, written by receita:publicar
RECEITA_AUTO_IMPORT=true         # false on a host that only reads a published copy
GOOGLE_PLACES_API_KEY=           # only with PLACES_PROVIDER=google (search + Place Details)
ENRICHMENT_WEB_RESEARCH=false    # web search on Claude, US$ 10 / 1,000 searches
TWILIO_LOOKUP_ENABLED=false      # line type lookup, paid per query
TWILIO_SID=
TWILIO_AUTH_TOKEN=
TWILIO_WEBHOOK_VALIDATE=true   # "false" only outside production
RECEITA_DB_*=                    # Postgres of the Receita copy (docker-compose.yml: port 5433, receita/receita)
RECEITA_UFS=SC                   # states imported by receita:import
RECEITA_BASE_URL=                # default: the official Nextcloud share; {mes} = AAAA-MM
RECEITA_KEEP_ZIPS=false          # keep the zips (needed for receita:import --sem-download)
RECEITA_MATCH_MIN=70             # CnpjMatcher: name + address score to accept a CNPJ
RECEITA_MATCH_GAP=15             #   ... and its lead over another company
ENRICHMENT_CONTACT_MIN=20        # contact score for a number to be the lead's WhatsApp (config/enrichment.php)
ENRICHMENT_CONTACT_DIRECT=70     #   ... and to write to it as the owner's (estrategia direto)
PROSPECTING_REQUIRE_PERMISSION=false # true: prospect only numbers with a recorded permission (revoked always blocks); ignored outside local/testing (always required)
LEGITIMATE_INTEREST_VERSION=2026-12-v1 # version of the legitimate interest assessment confirmed in /piloto; bump when its text changes
PROSPECTING_CADENCE_D2=true      # cold follow-up steps; D10 off by default
PROSPECTING_CADENCE_D5=true
PROSPECTING_CADENCE_D10=false
OPTIN_TEXT_VERSION=2026-12-v1    # version of the /autorizar/{slug} text; bump when the text changes
HANDOFF_PROTOCOL_PREFIX=VED      # handover protocols VED-XXXXXX
GOOGLE_CALENDAR_CLIENT_ID=       # Google Calendar OAuth (offline access); redirect = /calendario/google/retorno
GOOGLE_CALENDAR_CLIENT_SECRET=
GOOGLE_CALENDAR_REDIRECT_URI=
LEAD_SCORE_VARIANT=v2            # config/scoring.php: v2 (baseline) | necessidade
BOT_REPLY_DELAY_MIN=8            # seconds the bot waits before answering (random up to _MAX);
BOT_REPLY_DELAY_MAX=25           #   a burst of messages then gets one answer
BOT_TYPING_MAX_SECONDS=12        # then "digitando…" by text size, up to this (max 20, 0 = off)
TRANSCRIPTION_PROVIDER=openai    # openai | groq: transcribes voice notes (config/transcription.php)
OPENAI_API_KEY=                  #   without the provider's key, the bot asks the contact to write
GROQ_API_KEY=
SIMULATOR_ENABLED=               # /simulador; default: only when APP_ENV=local (Claude calls are billed)
```

Pusher: set `BROADCAST_CONNECTION=pusher` + `PUSHER_*` vars for real-time chat.

## Routes (web.php)

| Method | Path | Purpose |
|--------|------|---------|
| GET | `/prospeccao` | Prospecting wizard: perfil → resultados → revisar → acompanhar (`?passo=`, `?busca=`) |
| GET | `/leads` | Lead base with filters (opens the dossier panel) |
| GET | `/piloto` | Autopilot on/off, daily limits, agenda, meetings, activity log |
| GET | `/simulador` | Prospecting simulator (the real agent, fake WhatsApp); 404 unless `SIMULATOR_ENABLED` |
| GET | `/agenda/{token}.ics` | Calendar subscription feed (no auth; the 40-char token is the credential) |
| GET/POST | `/autorizar/{slug}` | Public opt-in: the contact authorizes WhatsApp contact (permission source `landing`, text + version kept) |
| GET | `/calendario/google/conectar`, `/retorno` | Google Calendar OAuth for the empresa agenda or a seller (`?vendedor=`) |
| GET | `/atendimento/casos` | Handover cases (protocol, reason, severity; take, resolve, hand back) |
| POST | `/webhook/veddi/{token}` | Veddi events for the post-sale journey (HMAC `X-Veddi-Signature`, 300 s) |
| GET | `/loja/{slug}` | Public catalog — captures lead + geo |
| POST | `/loja/{slug}/lead` | Lead capture endpoint |
| POST | `/webhook/twilio` | Twilio inbound (no CSRF, no auth; Twilio signature required) |
| GET | `/lang/{locale}` | Language switcher (pt_BR / es) |
| * | `/onboarding/*` | Wizard steps (guest + auth variants) |
| * | `/admin/*` | Master admin only (`EnsureMasterAdmin`); `/admin/custos` = API costs, cost per qualified lead, prompt cache |

## App Structure

```
app/
  Http/
    Controllers/
      Admin/                   # master admin panel
      Auth/                    # Breeze auth
      PublicCatalogoController.php
      WebhookController.php    # WhatsApp webhooks
  Livewire/
    Chat/ChatPanel.php         # WhatsApp Web-style real-time chat
    Dashboard/DashboardPanel.php  # metrics + Leaflet map + AI insights
    Dashboard/ProspectingMetrics.php  # funnel by period/search + A/B by angle, template, channel
    Prospecting/ProspectingWizard.php  # /prospeccao steps 1–2 (search, live progress, map, results)
    Leads/
      LeadsTable.php           # /leads
      LeadDossier.php          # side panel; open with the "open-lead-dossier" event
      OutreachQueue.php        # step 3: review queue
      PipelineBoard.php        # step 4: kanban by lead status (wire:sort)
    Onboarding/
      EmpresaStep.php
    Store/ProdutoManager.php
    Simulator/SimulatorPanel.php  # /simulador
    WhatsAppChannels.php
  Models/
    Empresa, Lead, Conversation, Message, MessageLog
    Produto, WhatsAppChannel
    Sequence, SequenceStep, SequenceEnrollment
    ProspectingSearch
  Services/
    WhatsAppService.php        # Twilio send/receive
    AIService.php              # Anthropic API — lead scoring + auto-reply
    LeadService.php
    GeoService.php
    Geo/Distance.php
    Geo/GeocodingService.php
    Prospecting/ProspectingService.php
    Prospecting/Providers/     # OvertureProvider (default), GooglePlacesProvider, MapboxPlacesProvider
    Places/                    # local Overture copy: OvertureImporter (places:import), PlacesDatabase (SQLite)
    Prospecting/OutreachService.php  # review queue, 24h window, templates
    Enrichment/                # LeadEnrichmentService + Steps/ (Place Details, site, CNPJ, web research, Lookup, resolver)
    Receita/                   # local CNPJ copy: ReceitaImporter (receita:import), ReceitaDownloader, ReceitaSchema
    Scoring/LeadScoringService.php  # lead_score v2 (fit + contact + pain + proximity)
    Costs/UsageMeter.php       # prices every paid call into api_usages (config/costs.php)
    Metrics/FunnelReport.php   # prospecting funnel, reply rate by template/channel
    Prospecting/AngleExperiment.php  # A/B of the first message's angle
    ChannelHealthService.php   # Twilio quality/limit per channel, pauses prospecting (+ ProspectingPaused e-mail)
    Simulator/                 # ProspectingSimulator + SimulatorSandbox (throwaway SQLite, fake provider, sync queue)
    LeadMessenger.php          # catalog follow-up / lead_capture sends, 24h-window aware
    InboundMessageService.php  # opt-out + bot after an inbound message (ProcessInboundMessageJob)
  Jobs/
    SendWhatsAppMessageJob.php
    FollowUpWhatsAppJob.php    # 24h delay follow-up
    AutoRespondJob.php         # AI auto-reply
    ProcessSequenceStepJob.php
    FindInternetLeadsJob.php
    ImportReceitaJob.php       # monthly CNPJ load, "receita" queue connection
  Events/
    NewMessageReceived.php     # broadcast via Pusher
    MessageSent.php
    MessageStatusUpdated.php
    ProspectingSearchUpdated.php  # search stage/progress, private channel empresa.{id}.prospecting
  Repositories/
    ConversationRepository.php
    LeadRepository.php
  Middleware/
    EnsureOnboardingComplete.php
    EnsureMasterAdmin.php
    SetLocale.php
```

## Autopilot and agenda

- `AutopilotService` (`autopilot:run` → `RunAutopilotJob`, unique per empresa) is a workflow in code, not an LLM agent: each round queues the day's first messages for qualified leads never drafted (`OutreachService::request()`) and, with less than a day's stock, starts a search (customer types in turn, radius ×1/×2/×4, `filtros.apenas_novos` skips known places and numbers). It stops on blockers (`blockers()`), the daily US$ cap (`api_usages`), Sunday, or a full review queue. It never bypasses `OutreachService`: sending without review is still only `prospeccao_envio_automatico`. Replies to prospects are not capped by the budget. Off by default.
- Meetings: only `MeetingService` writes `meetings` (`slot_key` unique per empresa prevents double booking). With `empresas.agenda_ativa`, `ReplyPlaybook` lists free times (`AvailabilityService`) and the AI returns `reuniao_inicio`; the code books it and never lets a reply confirm a time it couldn't book. Free dates/times are stripped before the invented-number check. Opt-out and `descartado` cancel. `meetings:remind` sends one reminder in the 24h before. Without the agenda, the free-text `leads.reuniao_quando` flow stands.
- Sellers (`sellers`, `/piloto` → `Autopilot/SellersPanel`): with active ones, a time is free while at least one has no meeting and no calendar event in it; `MeetingService` gives the meeting to the free one with the fewest ahead (`meetings.seller_id`, `slot_key` suffixed `#id`) and e-mails them the invite/cancellation (`SellerMeetingInvite`). Without sellers the single agenda stands. Calendars are iCal addresses (encrypted, read-only, via `SafeHttp`): `SellerCalendar` caches busy times 5 min, rereads when booking, serves the last good reading for 1 h, then stops offering that seller. `IcsBusyReader` expands recurrences itself and throws on anything it can't read exactly. A taken time gets the closest free ones back (`sellers.time_taken`).
- `AutoRespondJob` answers a burst of messages once and hands over after 15 bot replies in 24h.
- Silence (`SilenceFollowUp`, `conversations:silence` every minute): a bot reply ending in "?" is watched; unanswered after `empresas.silencio_cutucar_min` (15) the bot asks once if the contact is still there, after `silencio_avisar_min` (60) the owner and active sellers get `ContactWentSilent` by e-mail (0 turns a step off; set in `/piloto`). Anything written afterwards, a booked meeting or a requested callback ends it. At most one nudge per conversation per 24h, only 08–21h (and within the bot's hours).

## Three numbers: roles, journey, handover, post-sale

Plan: `docs/PLANO_TRES_NUMEROS_VEDDI.md` (one official number, two commercial ones with their own assistant).

- Channel role `whatsapp_channels.funcao` (`oficial` | `comercial`): the official number never prospects (`limite_diario_prospeccao` forced 0, `OutboundMessagePolicy` refuses `official_channel`); `assistente_nome` is how the bot presents itself on that number (Lia, Caio). One responsible commercial number per lead (`LeadAssignmentService`, `leads.canal_responsavel_id`): first claim wins, only a recorded transfer changes it.
- One team across numbers: every bot (prospecting `ReplyPlaybook`, `AgentEngine`, legacy) gets `SenderIdentity::teamRule` (`NUMEROS_DA_EMPRESA`: this number's role + the other sendable numbers' name, role and assistant; never a phone or link), and `AgentEngine` also gets `HISTORICO_DO_LEAD` (`LeadMemory::timeline`, headers name the number). `messages.whatsapp_channel_id` records the number each message went through (inbound/phone set it, sends update it to the channel actually used, else the conversation's); without a bot bound to a channel one contact is one thread across numbers, so `Message::textForAi($answeringOn)` marks messages of another number `[pelo número comercial "X" (assistente Caio)]`. Tests: `NumbersInterlinkTest`.
- Owner link (`OwnerBridge`): with a gatekeeper (front desk, employee), `ReplyPlaybook` gives the bot a wa.me link to the lead's commercial number with a short text and the lead's code (`leads.ponte_codigo`). Where a permission is required (production) the bot asks the front desk to forward it instead of asking for the owner's number (a referred number can't be written to without permission); elsewhere it's offered as an alternative. The reply validator accepts that exact link only. When someone writes through it (`InboundMessageService::process`, before referrals), the conversation joins the lead with `papel_declarado = dono` and the number becomes a contact (origem `ponte_dono`, usually the primary); the bot then sells to them. Commercial numbers only; nothing goes to the owner before they write.
- Permission by purpose (`contact_permissions.purpose`: prospecting, marketing, support, operational). Prospecting always needs one outside local/testing, unless the empresa confirmed B2B legitimate interest in `/piloto` (`empresas.legitimo_interesse_em/_por/_versao`): then a company lead's (`internet`/`manual`) number from a public business source (`prospecting.legitimate_interest_origins`; never partners' `cnpj_socio*`) may be prospected without a record, marketing still needs consent, and `outreach_attempts.base_legal` keeps what each approach rested on. An opt-out writes a revoked row for every purpose without one (source `opt_out`), so it blocks legitimate interest too; a contact who wrote first gets `support` only (`conversa_iniciada`); revoked always blocks. Opt-out kinds: `stop_marketing` vs `stop_all` (`OptOutDetector`); opt-out doesn't cancel meetings.
- A send whose outcome is unknown (timeout after the request left) becomes `messages.status = unknown` and is never resent; `messages:reconcile-unknown` (5 min) waits for a status webhook, then flags the draft and opens an incident.
- Journey `leads.jornada_estado` is derived from facts (`LeadJourney`, `JourneyObserver`), never typed; `journey:run` (every minute, `NextActionRunner`) runs the bot's own next actions under the per-lead lock.
- Knowledge: prices only from a valid knowledge document of type preço (validity dates); links in replies only to hosts in `empresas.links_permitidos` (`/empresa` → Vendas); first messages still allow no links.
- Google Calendar (`calendar_connections`, tokens encrypted): busy times from freebusy (5 min cache, fresh read before booking; unreadable calendar offers no slots). Meetings are booked locally after the fresh read; `SyncMeetingToCalendarJob` (outbox, event id = meeting uuid, idempotent, Meet link into `conferencia_url`) creates/deletes the event; a failure shows as `sync_status = falhou` in the agenda and health. A seller's meeting goes to that seller's calendar only. Reminders 24h and 1h (`meeting_reminders`, one per meeting version and kind).
- Handover (`HandoffCase`, `HandoffService`): every handover opens or reuses one open case per conversation (protocol `VED-XXXXXX`, reason, severity that only rises); support conversations get the protocol (and the official number's link when on another number), prospects don't. `/atendimento/casos` takes, resolves or hands back; `handoff:escalate` (10 min) e-mails the team once per case after 15/60/240 min by severity, 08–20h. No SLA is promised.
- Tools (`tools.politica`: auto | aprovacao | proibida): money (refund, discount, charge, payment, Pix), contracts, fiscal and admin tools are `proibida` by nature (`Tool::forbiddenByNature`, read-only GETs may read money/contract data); `ToolExecutor` blocks `tool_forbidden` and agents never see them. A tool schema can't take `empresa_id`/`company_id`/`filial_id`…: the tenant comes from the server.
- Post-sale (spec §8): `veddi:webhook {empresa}` issues the address and secret. Events land in `integration_events` (encrypted payload, one per id), are processed on the queue (`VeddiEventProcessor`) into `veddi_clientes` (restaurant ≠ lead; stage derived from `customer_milestones`, so late events never regress it) and milestones (trial, activation, cancellation, onboarding steps, menu, first real order; test orders ignored, a cancelled first order is taken back). Only contract events carry the customer's contact; order events never feed a phone. `subscription.activated` moves the linked lead to `convertido`; a cancellation opens a case. With `empresas.pos_venda_ativo` (off by default) `PostSaleJourney` sends, from the official number only, a welcome and a first-order note, once each; nothing while a case is open, after opt-out or to a cancelled customer. The official agent gets the customer's facts and `resources/ai/skills/pos-venda-veddi/SKILL.md` (`PostSaleContext`). Veddi sends no trial/subscription events yet (only order.*, catalog, coupon, branch): those are contracts to negotiate. `integration:retry` (15 min) requeues lost events.
- Metrics: `FunnelReport::outcomes()` adds commercial opt-ins, meetings held / no-show / no result (never mixed), trials, activations, handoffs by reason and cost per held meeting (panel `/piloto` and the digest). `AngleExperiment` runs per segment (`outreach_attempts.segmento` = the lead's ramo) once that segment has a winner. Score weights by variant in `config/scoring.php` (`ai_insights.score_variant`).

## Prospecting playbook (Veddi)

Per empresa: `empresas.playbook_prospeccao` (`ProspectingPlaybook`; `php artisan prospeccao:playbook {empresa} --ativar --canal= --vendas= --suporte=`, `--desativar`). Without it nothing changes; it never touches search, scoring or selection (`VeddiSelectionInvarianceTest`). With it, on its commercial number:

- Writing: rules in `resources/ai/skills/veddi-prospeccao/` (`ABERTURA.md` for first messages/follow-ups, `SKILL.md` over the general conversation skill). Code enforces "Ana da Veddi" in first messages, no re-introduction, one question, no time offered or confirmed.
- Handover: clear cases are decided before the AI (`PlaybookConversation::rules`: discount, demo, seller, customer with a failure), the rest from extra reply fields. `ProspectingHandoff` keeps one `HandoffCase` per conversation (`destino`, `detalhes`), sends it to the sales or support number, gives the contact that number and pauses the bot; an unreachable destination leaves the case open with an incident. A demo asks day/period once; the seller is told at that opening and again with the preference. Ana never books a meeting and never writes a phone number (the handover text does).
- Cadence: D2/D5/D10 counted from the first send (D10 on unless `d10: false`; the global default stays off), D30 is only an internal review task; no silence nudge or opportunity follow-up.
- Invite A/B (`InviteExperiment`): after a confirmed difficulty; `--relatorio` reads it, `--realizada=VED-XXXXXX` records a demo that happened. No automatic winner.

## Voice notes and bot images

- Voice notes: Claude takes no audio, so `AudioTranscriber` sends it to an OpenAI-compatible endpoint (`TRANSCRIPTION_PROVIDER` openai|groq, config/transcription.php, metered). WuzAPI's webhook carries the file as `base64`; it travels only in the encrypted `ProcessInboundMessageJob` payload and is never stored (no playback in the chat). `InboundMessageService::transcribe()` runs before opt-out, referrals and bot; the message stays `type = audio`, its text becomes the transcript and `transcribed_at` is set. An unheard note (`Message::isUnheardAudio()`: failed, no key, over `TRANSCRIPTION_MAX_SECONDS`) is never guessed at: the bot asks once to write, then hands over. Phone numbers from a transcript are never used. `php artisan transcription:compare <files>` compares providers (billed).
- Bot images: `sales_materials` (uploaded in `/empresa`, `SalesMaterials`). `ReplyPlaybook` offers the active ones not yet sent (none to a company front desk, max 2 per conversation); the AI returns `material_id`, accepted only in stage `convite`. `AutoRespondJob` sends it with the reply as caption (data URL), falling back to text alone. Never on the first message or follow-ups.

## Simulator

`/simulador` runs the real pipeline (review queue, send, inbound, bot, referrals, opt-out, cadence, meetings) for a fictitious lead. Each empresa gets a throwaway SQLite file in `storage/app/simulador` (connection `simulador`), rebuilt on every start; `SimulatorSandbox::run()` swaps database, queue, cache, broadcasting, mail and the WhatsApp provider for the call, and shows owner notifications as events. Nothing is sent and real data is untouched; Claude calls are real and billed.

## UI conventions

- Styles live in `resources/css/app.css` as `ui-*` classes: `ui-control`, `ui-label`, `ui-btn` + `-primary|secondary|ghost|soft|danger`, `ui-card`, `ui-alert-*`, `ui-badge-*`, `ui-table`. Prefer them (or `<x-field>`, `<x-input>`, `<x-select>`, `<x-textarea>`, `<x-button>`, `<x-card>`, `<x-badge>`, `<x-table>`) over ad-hoc Tailwind on controls.
- Colors: use tokens (`--brand-solid` for filled brand buttons, `--focus`, `--on-accent`); never `!important` theme hacks. Light theme is a CSS-variable remap on `html[data-theme="light"]`.
- Every control has a label and, on error, `aria-invalid` + `aria-describedby="{id}-error"`; overlays use `role="dialog" aria-modal` + `x-trap` (`<x-modal>`).
- Strings: `__('Texto PT')` keyed by Portuguese in `lang/es.json` (master-admin `admin/` views stay PT).

## Multi-language

Supported: `pt_BR`, `es`. Files in `lang/`. Switched via `/lang/{locale}` + session.

## Account setup

Users go to the dashboard after saving their company details. Billing is handled outside the app.

## Twilio

Sandbox number: `+19899354903`
Webhook: `POST /webhook/twilio` — receives inbound messages, fires `NewMessageReceived` event → Pusher → `ChatPanel`. It only saves the message and credits the reply; opt-out check (AI for long messages), its confirmation and the bot run in `ProcessInboundMessageJob` (`InboundMessageService`).

- Webhook requests must carry a valid `X-Twilio-Signature` (`ValidateTwilioSignature` middleware). A local tunnel that rewrites the URL can set `TWILIO_WEBHOOK_VALIDATE=false`; ignored in production.
- Inbound messages go to the empresa whose `WhatsAppChannel` owns the `To` number. Unknown numbers are dropped — never fall back to another empresa.
- No global sender: every send goes through a channel of the empresa (the conversation's, else `Empresa::defaultChannel()`); without one, `WhatsAppService` returns `no_channel`. In dev, register the WhatsApp sandbox `whatsapp:+14155238886` as a channel.
- 24h session: free text only within 24h of the contact's last message (`Conversation::isSessionOpen()`, `last_inbound_at`); outside it, an approved `WhatsAppTemplate` (Twilio ContentSid, `WhatsAppService::sendContentTemplate`). Every send passes `statusCallback`; Twilio errors (e.g. 63016) land in `messages.error_code`.
- Automatic messages to catalog leads (24h follow-up, `lead_capture` sequences) go through `LeadMessenger`: free text inside the session, else the first approved template the text fills, else nothing (logged).
- Prospect outreach never goes out unreviewed: `OutreachService::request()` → `GenerateOutreachDraftJob` → review queue (`Leads/OutreachQueue`) → `approve()` (API, scheduled by `OutreachScheduler`: daily cap per channel, business hours in `empresas.timezone`, 45–120 s gap) or `markAssisted()` (user sends from their own WhatsApp via `wa.me`).
- A send that gives up (`SendWhatsAppMessageJob::failed`) calls `OutreachService::markUndelivered()`: the draft returns to the queue as `failed` (`send_failed`), its attempt is deleted and a first message's cadence stops. One number gets one first message: `request()` refuses `duplicate_phone` when another lead with the same `telefone_e164` has one pending or sent.
- Outreach text: `OutreachWriter` writes the first message in three angles (observacao, dor_do_segmento, roteamento) and the follow-ups; every AI message must pass `OutreachMessageValidator` (≤300 chars, no links, ≤1 emoji, no number missing from the data). Template variables come from the reviewed text (`MessageParts`), not from the AI. After the first send, `FollowUpCadence` queues D2/D5/D10 follow-ups into the same review queue; any inbound message, "Ele respondeu" or opt-out ends it.
- Replies to a prospect follow the skill `resources/ai/skills/conversa-ate-reuniao/SKILL.md` (`ConversationSkill`, adapted from matheusmongarde/garimpo, MIT; edit the file to change how the AI talks). `AIService::conduzirProspeccao()` returns `leitura` (how the contact writes and feels, generated before the message; shown in the simulator, not stored) + message + stage + `reuniao_quando`, validated like outreach (no links, no invented numbers). When the bot sees the contact accept a period, `OutreachService::bookMeeting()` moves the lead to `reuniao` with `leads.reuniao_quando` for the user to confirm the time (free-text flow without the agenda; with it, see "Three numbers"). The owner gets `ProspectNeedsYou` by e-mail for a new or changed meeting, and when the bot needs a person (stage `humano`, or a failed/rejected reply; once per conversation per 12h).
- Prospecting roadmap: `docs/PLANO_MELHORIAS_PROSPECCAO.md`.

## WhatsApp providers (WuzAPI and Meta Cloud API)

Each `WhatsAppChannel` is one number with its own provider and token. `WhatsAppService::providerFor()` picks the provider by channel: a channel's token only goes to that provider's server.

- WuzAPI: one instance per number on a shared server; `/webhook/wuzapi` (HMAC `x-hmac-signature`). Messages typed on the linked phone or WhatsApp Web (`IsFromMe`) go into the conversation as `sender = user`, `messages.origem = celular` (`PhoneSentMessage`; contact = `Chat`/`RecipientAlt`, ours skipped by `provider_message_id`, notes to self ignored) and pause the bot (`takeOver`), except the text of a first message marked "sent from my WhatsApp" in the last 12h.
- Chat (`/chat`, `ChatPanel`): one chip per number (assistant name, linked/unlinked/inactive, unread), author per outgoing message (`Message::authorLabel`: Automático / Equipe / Pelo celular), "Assumir conversa" pauses the bot without writing. Every outgoing message broadcasts `ConversationActivity` (sync, after commit, failures only logged) on `empresa.{id}.chat` so open chats refresh.
- Cloud API: one Meta app, any number of WABAs/numbers; `/webhook/whatsapp-cloud` (GET verify, POST `X-Hub-Signature-256`), tenant by `phone_number_id`. Version `v25.0` (`WHATSAPP_CLOUD_API_VERSION`). `to` is E.164 with "+". Media in: `[imagem]`-style text, contact cards as in WuzAPI; voice notes send `media_id` and are downloaded in `ProcessInboundMessageJob` (length read from the OGG; unknown length = not transcribed). Images out are uploaded first. Not done: templates outside the 24h window (`templates_not_supported`; templates are Twilio ContentSids) and `POST /{WABA_ID}/subscribed_apps` (subscribe in Meta's panel).
- Hidden numbers: `lid:…` (WuzAPI) and `bsuid:…` (Cloud username, sent as `recipient`) have no `telefone_e164`; their address is `conversations.telefone` and only the API that issued the id can write to it. Never query `where('telefone_e164', $x)` with a possibly null `$x` (Laravel turns it into `whereNull`). `conversations.provider_user_id` keeps the Cloud id so the conversation (and its block) is found when Meta stops sending the phone.
- A conversation is answered through the channel of the contact's last message. Delivery status only advances (`Message::advanceStatus`). The Cloud screen saves a channel only after Meta accepts the token and Phone Number ID.
- Workflows: a step that throws closes the run as `failed`; `running` for 30 min = `interrupted`; `waiting_human` runs end when the conversation returns to the bot. `AgentEngine`: an empty answer without handoff falls back to the legacy bot.
- Opt-out: "cancelar assinatura/pedido/horário…" goes to the classifier; a bare "cancelar"/"sair" blocks at once.

## Patterns

- Livewire components own their own data fetching — no separate API endpoints for UI
- Jobs dispatched from Services, not Controllers
- `Empresa` scopes all tenant data — always filter by `empresa_id`
- Public catalog routes are guest-accessible; everything else requires auth + onboarding
- AI: every Claude call goes through `AIService` (`structured()` for JSON via structured outputs, `text()` for prose) with a tier — `fast` (Haiku: keywords, ranking, classification; never pass effort) or `quality` (Sonnet 5.5: messages people read; effort `low`, maxTokens ≥ 2000 since thinking counts). Clamp numbers yourself: schemas can't express min/max. Tests fake the API with a Guzzle `MockHandler` transporter bound to `Anthropic\Client`.
- Places search: `PLACES_PROVIDER` (config/places.php) picks one provider; a missing local copy never falls back to a paid one. `overture` is a `CategorySearchProvider`: `AIService::escolherCategoriasLocais` (Haiku) picks categories present around the point and name words (terms `barber_shop`, `nome:barbearia|manicure`); ranking is confidence + mobile phone − distance. Imported places keep Google-style `endereco` (read by `App\Support\Endereco`); social profile URLs are not stored as `website`. No ratings or reviews, and `GooglePlaceDetailsStep` only runs with `google`. A search result with a number the empresa already has (`telefone_e164`, internet/manual lead) updates that lead instead of creating one. Data: Overture Maps Foundation (CDLA Permissive 2.0; Foursquare records Apache 2.0).
- Lead CNPJ: `CnpjMatchStep` (`CnpjMatcher`) finds it in the Receita copy by phone (with and without the ninth digit), by the site's CNPJ (`leads.cnpj_site`; outside the imported states through BrasilAPI) or by name + address (score ≥ `RECEITA_MATCH_MIN` and `RECEITA_MATCH_GAP` ahead of another company); otherwise `cnpj_match_status = ambiguo` with `cnpj_candidatos` for the user. `leads.cnpj` only holds a confirmed CNPJ; `cnpj_match_metodo = manual` is never overwritten. The lead's city/UF/CEP come from `endereco` (`App\Support\Endereco`), not `leads.cidade` (that is the search's city). `CnpjStep` then reads the company through `CnpjLookup` (local copy first, then BrasilAPI/Minha Receita, cached 30 days): porte, `is_mei`, `natureza_juridica`, the decision maker (`decisor_nome`: managing or single partner among people; a MEI's owner) and `lead_socios` (name, role, age range; never the CPF). A MEI's registry phone gets origem `cnpj_receita_mei`. Registry phones/e-mail that look like the accountant's (an accountant e-mail, or outside a MEI another area code than the lead's) are left out, with `dossie.contato_receita_ignorado`. Ambiguous leads: "Escolher empresa" in `LeadDossier` (only the lead's own `cnpj_candidatos`) → `LeadEnrichmentService::chooseCompany()` → `EnrichLeadJob(companyOnly)`: registry + WhatsApp check + contacts, no paid steps, score without AI. `lead_contacts.origens` lists every source of a number.
- Lead contacts: `WhatsAppCheckStep` asks WhatsApp through the empresa's linked number (`WhatsAppNumberChecker`, 50 per call, answers cached `ENRICHMENT_WHATSAPP_CHECK_DAYS`, paused on 429) which numbers have WhatsApp (`lead_contacts.tem_whatsapp`) and which are business profiles (`business_name`). `ContactScorer` gives each number the chance of being the owner's WhatsApp from `config/enrichment.php` (base by source + mobile + personal WhatsApp + several sources − big company; 0 when not on WhatsApp). The primary contact (→ `leads.telefone`, `contact_confidence`) is the best number with WhatsApp (checked, or unchecked with a wa.me/"WhatsApp:" or a mobile line) at `ENRICHMENT_CONTACT_MIN` or more; `leads.estrategia` is `direto` from `ENRICHMENT_CONTACT_DIRECT`, else `pedir_indicacao`, null without one (`contact_confidence` 0 = no WhatsApp). After changing the weights: `php artisan leads:rescore-contacts`.
- Referrals (indicação pela conversa): `ReferralService` runs on every inbound message of a prospect (`InboundMessageService::process`, after the opt-out check). The WhatsApp profile name (`conversations.perfil_nome`; WuzAPI `PushName`, Twilio `ProfileName`) matching the decision maker or a partner (`NomeNormalizer::mesmaPessoa`) confirms the owner: contact `dono_confirmado_em`, confidence 100, `leads.dono_confirmado_em`. Otherwise a phone in the reply (`Phone::findIn`, which also reads contact cards: `WuzapiEventHandler` turns a vCard into "Cartão de contato: nome — telefone") becomes a contact with origem `indicacao` (`LeadEnrichmentService::addPhones`: WhatsApp check + rescore, no paid steps); when it becomes the primary, `OutreachService::request(indicacao: true)` queues the first message to it (`OutreachWriter::referralMessage`, variant `indicacao`, outside the A/B). Sending it moves the lead from `respondeu` back to `abordado`, so the cold cadence runs again for that person; its follow-ups only repeat what was sent since that message. Each case lands in `lead_contact_outcomes` (dono/empresa by origem); `php artisan leads:contact-sources` shows the owner rate per source to tune `config/enrichment.php`.
- Who answers (`ContactRoleReader`, `conversations.papel_contato`): on every inbound message of a prospect the role is read from the WhatsApp profile name — `dono` (matches decision maker/partner, or `dono_confirmado_em`), `empresa` (matches the lead's name, razão social or the Business account's verified name: may be the front desk or an owner using the business name, never assumed), `desconhecido` (a personal name not in the registry), `sem_nome` — and overridden only by what the contact said of themselves (`papel_declarado` from the AI reply: `dono` or `funcionario`; `funcionario` records an `empresa` outcome). `ReplyPlaybook` adds `QUEM_RESPONDEU` and makes the bot a gatekeeper approach for `empresa`/`funcionario` (even when `estrategia` is `direto`), a sales approach for `dono`, and asks who decides for `desconhecido`/`sem_nome`. The profile name is never used to greet the person. Before the first message the contact's name is unknowable (WuzAPI `/user/check` only gives `VerifiedName`), so the first message still follows `estrategia`.
- Approach by kind of lead (`ApproachProfile`, `config/approach.php`): `OutreachWriter::leadData` adds `perfil_de_abordagem` — `tipo_de_empresa` (from Receita's porte: `autonomo` MEI, `pequena` ME/EPP, `media_grande` DEMAIS), `tipo_de_cliente` (`consumidor_final`/`empresas`/`misto`, from the ramo), `ramo` + `temas_provaveis` (keywords matched in the lead's segment, Overture/Google categories, name and CNAE; longest keyword wins) and `como_abordar` (tone/ask for porte and customer type) — so the first message, follow-ups and bot replies change with them. `empresas.abordagens_segmento` (`/empresa` → Vendas) lets the seller say what to stress per ramo (`foco_do_segmento`, first row matching wins). Keys the data doesn't support are left out; the AI is told to use a neutral tone then. Edit the texts in `config/approach.php`.
- Lead history (`LeadMemory`, `leads.memoria`): every conversation of the lead, whichever number (front desk, owner, others; not `blocked` ones), is one history. `timeline()` (events: sent drafts/follow-ups, meetings, callbacks + last messages of the other conversations, labelled "o dono / a equipe da empresa / outra pessoa", ≤4500 chars) goes into `ReplyPlaybook` (`HISTORICO_DO_LEAD`) and `callbackMessage`; `UpdateLeadMemoryJob` (2 min after an inbound message, unique per lead) has `AIService::resumirLead` (Haiku) keep `memoria` (resumo, pessoas, interesses, objeções, combinados, ja_respondeu, proximo_passo; phone numbers stripped) and `OutreachWriter::leadData` adds it as `memoria_do_lead`. `LEAD_MEMORY_AI=false` turns off both the summary and the AI-written callback (`CallbackService` then sends the fixed `callbacks.follow_up`; it also falls back to it when the AI text fails review). Memory is purged with the discarded lead (LGPD). `empresas.indicacao_envio_automatico` (`/piloto` switch, off by default) sends the message to a referred owner without review; everything else still follows `prospeccao_envio_automatico`. Examples/techniques for objections live in `SKILL.md` + the seller's `exemplos_do_ramo` (`/empresa` → Vendas); nothing is invented.
- Several bots (`AgentRouter`, `conversations.agent_id`): the first active, published agent of the kind (`atendimento` for `AgentEngine`, `prospeccao` for `ProspectingAgentAdapter`) to answer a conversation keeps it, even when other agents are created or published later (its newest published version answers). A new conversation goes to the bot already talking to the same lead (the owner continues with the bot the front desk met), else to the one with the fewest conversations in 7 days. Only when its bot can't answer (paused, unpublished, another tenant's) does the conversation move, once; with no bot available the binding waits and the legacy bot answers. `AutoRespondJob` holds a per-conversation lock and a per-lead lock (`AGENT_LEAD_LOCK_WAIT_SECONDS`): one lead's conversations are answered one at a time; a busy lead sends the job back to the queue (20 s, up to 3 times) instead of dropping the reply. `/admin` agents studio lists each bot's open conversations.
- Lead enrichment: `LeadEnrichmentService` runs `Services/Enrichment/Steps` as a cascade; steps add `ContactSignal`s to the context and `ContactResolverStep` writes `lead_contacts` (origem + evidencia on every contact, for LGPD) and picks the primary, which becomes `leads.telefone`. Paid steps (web search, Twilio Lookup) are off by default and only run for good leads.
- Fetch URLs we don't control (lead sites, anything typed by users) only through `App\Support\Net\SafeHttp` (SSRF: public IPs only, pinned, redirects checked, 1 MB cap).
- Calls to someone else's server go through `App\Support\Net\Throttle` (per-minute cap in the cache, shared by every worker): `SafeHttp` per host (`ENRICHMENT_PER_HOST_PER_MINUTE`), BrasilAPI/Minha Receita (`CNPJ_API_PER_MINUTE`). No slot within the wait: the call is skipped, never sent over the cap.
- `WebsiteScrapeStep` reads the site (up to 4 pages), one link-in-bio page (given as the site or linked from it; phones get origem `linktree`) and up to 2 `wa.link` shorteners. robots.txt and bot blocks (403/429) are obeyed, never worked around: linktr.ee (robots) and beacons.ai (Cloudflare) refuse our bot, Instagram/Facebook are never read.
- Lead score (v2): `lead_score` = 40% fit + 25% contact confidence + 20% pain + 15% proximity, from `LeadScoringService`; fit/pain/hook come from `AIService::avaliarLeads` and live in `ai_insights` (breakdown in `ai_insights.score_breakdown`). Re-evaluated after each search and enrichment; `php artisan leads:score` recomputes without AI. Only `internet`/`manual` leads; catalog leads keep their distance score. Sales profile (offer, pain, proofs, excluded segments) is on `empresas`, edited in `/empresa` → Vendas.
- Lead status is the funnel: `novo, abordado, respondeu, reuniao, proposta, convertido, descartado` (labels in `lang`, `messages.status_*`). Use `Lead::markApproached()` / `markReplied()` for automatic moves and `OutreachService::setStatus()` for user moves (it ends the cold cadence).
- Prospecting search progress: `prospecting_searches.stage` + `progress`, advanced with `ProspectingSearch::advance()`, which broadcasts (`ShouldBroadcastNow`; a broadcaster that is down only logs). Screens also poll while `isActive()`. `error` stores a translation key.
- Paid calls are metered: `AIService` records Claude usage itself; Places/Lookup call `UsageMeter::places()`/`lookup()` after a successful response. Entry points wrap their work in `UsageMeter::within(['empresa_id', 'prospecting_search_id', 'lead_id', 'origem'])` so rows land on who caused them. Prices: `config/costs.php` (list prices). "Lead qualificado" = `Lead::isQualified()` (fit ≥ 70 and `hasProbableWhatsApp()`).
- A/B: `AngleExperiment::suggest()` picks the first message's angle (least sent until 30 sends per angle, then the best reply rate 80% / explore 20%). Only `etapa = 0` attempts count.
- Channel health: `ChannelHealthService` pauses prospecting on a channel (quality dropped to LOW, sender OFFLINE, ≥10% opt-outs among API prospects in 7 days); `OutreachService` then refuses with `channel_paused`. Only the user resumes it (`WhatsAppChannels::retomarProspeccao`).
- Phones: match, dedupe and send by `telefone_e164` (`App\Support\Phone::canonical()`, read with `empresas.country`); `telefone` keeps the raw input. Never compare raw `telefone` strings. `Lead`/`Conversation` fill `telefone_e164` on save; `php artisan leads:normalize-phones` re-runs the backfill.
- Receita (CNPJ open data): a Postgres of its own (`receita` connection), shared by every empresa and read-only for the app. Query `atual.<table>` (estabelecimentos, empresas, socios, simples, qualificacoes); each monthly load goes into `receita_AAAA_MM` and swaps in only when complete (`ReceitaSchema::swap`), the previous one stays as `anterior`. Compare names with `App\Support\NomeNormalizer` (`nome()` for companies, `lugar()` for cities/streets), the same rules the import used. No CPF is imported. Tests use the `receita_test` database (`Tests\Concerns\UsesReceitaDb`) and are skipped when the container is down.
- Owners' other companies (`Receita\OwnerCompanies`, run by `CnpjStep`, local copy only): registry phones shared by more than `RECEITA_SHARED_PHONE_MAX` (3) companies without a common partner are the accountant's and are dropped. Partners' other companies and MEIs (matched by name: there is no CPF) go to `dossie.outras_empresas` when confirmed (shared phone, e-mail or address) or probable (rare name, same city); others are namesakes, only counted. Confirmed phones are contacts (`cnpj_socio`, `cnpj_socio_mei`); probable ones (`cnpj_socio_provavel`) are listed but score too low to be picked. Outreach never mentions the other companies; the dossier warns when another lead has the same owner.
- LGPD: `leads.descartado_em` is set when a lead becomes `descartado`; `leads:purge-discarded` (daily) deletes partners and contacts and clears the decision maker (and `dono_confirmado_em`) of leads discarded more than `LEAD_DISCARDED_RETENTION_DAYS` (90) ago. The lead and its phone stay (no re-prospecting, opt-out honored).
