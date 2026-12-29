<?php

namespace App\Jobs;

use App\Models\Agent;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\HandoffCase;
use App\Models\Message;
use App\Services\Agency\ProjectDeployment;
use App\Services\Agents\AgentEngine;
use App\Services\Agents\ProspectingAgentAdapter;
use App\Services\Agents\ReplyExecutionPolicy;
use App\Services\Prospecting\ConversationActions;
use App\Services\Costs\BudgetExceeded;
use App\Services\Autopilot\IncidentService;
use App\Services\Autopilot\OwnerWhatsAppNotifier;
use App\Services\Tenancy\TenantContext;
use App\Services\Workflows\WorkflowEngine;
use App\Services\Agenda\AvailabilityService;
use App\Services\Agenda\MeetingService;
use App\Services\AIService;
use App\Services\Handoff\HandoffService;
use App\Services\Prospecting\OutreachService;
use App\Services\Prospecting\CallbackService;
use App\Services\Prospecting\ContactRoleReader;
use App\Services\Prospecting\InviteExperiment;
use App\Services\Prospecting\PlaybookConversation;
use App\Services\Prospecting\ProspectingHandoff;
use App\Services\Prospecting\ConversationSkill;
use App\Services\Prospecting\ReferralService;
use App\Services\Prospecting\ReplyPlaybook;
use App\Services\WhatsApp\ContactTypingTracker;
use App\Services\WhatsAppService;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;

class AutoRespondJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    /** Bot replies to one conversation in 24h: past this, two bots may be talking to each other. */
    public const DAILY_LIMIT = 15;

    private const AUDIO_NOT_HEARD = 'audio_not_heard';

    public const PROCESSING = 'reply_processing';
    public const PROCESSED = 'reply_processed';
    public const UNCERTAIN = 'reply_uncertain';

    /** Times this job went back to the queue because another conversation of the same lead was being answered. */
    private const MAX_DEFERRALS = 3;

    private const DEFERRAL_DELAY_SECONDS = 20;

    /** Bounded grace period while the contact is actively typing ("composing") on WhatsApp. */
    public const MAX_TYPING_DEFERRALS = 6;

    public const TYPING_DEFER_SECONDS = 15;

    public function __construct(
        private Conversation $conversation,
        private string $incomingText,
        private ?int $messageId = null,
        private int $deferrals = 0,
        private int $typingDeferrals = 0,
    ) {}

    public function handle(AIService $ai, WhatsAppService $whatsApp, OutreachService $outreach, MeetingService $meetings, AvailabilityService $availability, TenantContext $tenants): void
    {
        $this->conversation->refresh()->unsetRelation('empresa');
        $empresa = $this->conversation->empresa;

        // The contact may have opted out since the message that triggered this.
        if (!$empresa?->bot_ativo || !$this->conversation->botMayReply()) {
            return;
        }

        $tenants->runAs($empresa, function () use ($outreach, $meetings, $availability, $empresa, $tenants): void {
            $ttl = max(10, (int) config('agents.conversation_lock_seconds', 90));
            $wait = max(0, (int) config('agents.conversation_lock_wait_seconds', 10));
            $lock = Cache::lock($tenants->cacheKey("auto_respond:conv:{$this->conversation->id}"), $ttl);

            if (!$this->acquireConversationLock($lock, $wait)) {
                $this->deferForLock($empresa, 'conversation');

                return;
            }

            try {
                $this->conversation->refresh()->unsetRelation('empresa');
                $freshEmpresa = $this->conversation->empresa;
                if (!$freshEmpresa?->bot_ativo || !$this->conversation->botMayReply()) {
                    return;
                }

                // One lead, one speaker: the front desk's and the owner's conversations are answered one at
                // a time, so two bots never book the same meeting, ask the same question or contradict each other.
                $leadLock = $this->conversation->lead_id
                    ? Cache::lock($tenants->cacheKey("auto_respond:lead:{$this->conversation->lead_id}"), $ttl)
                    : null;
                if ($leadLock && !$this->acquireConversationLock($leadLock, max(0, (int) config('agents.lead_lock_wait_seconds', 15)))) {
                    $this->deferForLock($empresa, 'lead');

                    return;
                }

                try {
                    $this->conversation->refresh()->unsetRelation('empresa');
                    if (!$this->conversation->empresa?->bot_ativo || !$this->conversation->botMayReply()
                        || !app(ProjectDeployment::class)->permitsReply($this->conversation, $this->messageId)) {
                        return;
                    }
                    if ($this->shouldDeferForTyping()) {
                        $this->deferForTyping();

                        return;
                    }
                    if (!$this->claimInbound()) {
                        return;
                    }

                    $this->respond($outreach, $meetings, $availability, $this->conversation->empresa);
                    if ($this->messageId !== null) {
                        $this->conversation->messages()->whereKey($this->messageId)
                            ->where('automation_reply_state', self::PROCESSING)
                            ->update(['automation_reply_state' => self::PROCESSED]);
                    }
                } finally {
                    $leadLock?->release();
                }
            } finally {
                $lock->release();
            }
        });
    }

    private function deferForLock(Empresa $empresa, string $type): void
    {
        $context = ['conversation_id' => $this->conversation->id, 'message_id' => $this->messageId, 'lock' => $type];

        if ($this->deferrals >= self::MAX_DEFERRALS || $this->attempts() >= $this->tries) {
            app(IncidentService::class)->open($empresa, "reply_lock:{$this->conversation->id}:{$this->messageId}", $context);

            return;
        }

        if ($this->job && !$this->job instanceof SyncJob) {
            $this->release(self::DEFERRAL_DELAY_SECONDS);

            return;
        }

        if ($type === 'lead') {
            dispatch(new self($this->conversation, $this->incomingText, $this->messageId, $this->deferrals + 1, $this->typingDeferrals))
                ->delay(now()->addSeconds(self::DEFERRAL_DELAY_SECONDS));
        }
    }

    private function shouldDeferForTyping(): bool
    {
        if ($this->typingDeferrals >= self::MAX_TYPING_DEFERRALS) {
            return false;
        }
        if ($this->job instanceof SyncJob) {
            return false;
        }
        if ($this->job === null && config('queue.default') === 'sync' && !(Queue::getFacadeRoot() instanceof QueueFake)) {
            return false;
        }
        if ($this->messageId !== null && $this->conversation->messages()->where('sender', 'lead')->where('id', '>', $this->messageId)->exists()) {
            return false;
        }

        return app(ContactTypingTracker::class)->isTyping($this->conversation);
    }

    private function deferForTyping(): void
    {
        dispatch(new self($this->conversation, $this->incomingText, $this->messageId, $this->deferrals, $this->typingDeferrals + 1))
            ->delay(now()->addSeconds(self::TYPING_DEFER_SECONDS));
    }

    private function claimInbound(): bool
    {
        if ($this->messageId === null) {
            return true;
        }

        if ($this->conversation->messages()->where('sender', 'lead')->where('id', '>', $this->messageId)->exists()
            || $this->conversation->messages()->where('reply_to_message_id', $this->messageId)->exists()) {
            return false;
        }

        return $this->conversation->messages()->whereKey($this->messageId)->where('sender', 'lead')
            ->whereNull('automation_reply_state')->update(['automation_reply_state' => self::PROCESSING]) === 1;
    }

    private function acquireConversationLock(Lock $lock, int $waitSeconds): bool
    {
        if ($waitSeconds <= 0) {
            return $lock->get();
        }

        try {
            return (bool) $lock->block($waitSeconds);
        } catch (LockTimeoutException) {
            return false;
        }
    }

    private function respond(OutreachService $outreach, MeetingService $meetings, AvailabilityService $availability, Empresa $empresa): void
    {
        $channel = $this->conversation->whatsappChannel;
        $managed = app(ProjectDeployment::class)->hasProject($empresa);
        $playbook = !$managed && (!$channel?->agent_id || $channel->agent?->tipo === Agent::TIPO_PROSPECCAO)
            ? ReplyPlaybook::for($this->conversation) : null;
        $replyTo = $this->messageId;
        // The empresa's own playbook: its handovers go to the configured people and it books nothing.
        $regras = $playbook['regras'] ?? null;
        $handOver = fn (array $decision) => app(ProspectingHandoff::class)->apply($this->conversation, $playbook['lead'], $regras, $decision);
        $failure = fn (string $resumo) => ['motivo' => 'erro', 'preferencia' => null, 'resumo' => $resumo];

        // With the playbook, giving up still tells the contact where to go.
        $forced = null;

        $sentToday = $this->conversation->messages()
            ->where('ai_generated', true)
            ->where('created_at', '>', now()->subDay())
            ->count();
        if ($sentToday >= self::DAILY_LIMIT) {
            if ($regras) {
                $forced = $failure('Limite diário de respostas automáticas atingido.');
            } elseif ($playbook) {
                $outreach->askForHuman($this->conversation, $playbook['lead'], 'Limite diário de respostas automáticas atingido.', 'erro_repetido');
                return;
            } else {
                $this->escalateNonProspectToHuman($empresa, $outreach, 'Limite diário de respostas automáticas atingido.', 'erro_repetido');
                return;
            }
        }

        // Set when this run asks for a person: its own message must not be held back by that.
        $handingOver = false;
        // Set when the callback service writes the reply instead of the AI.
        $callbackReplaced = false;

        // A screenshot to go with the reply, when the prospect wants to see.
        $material = null;

        // A voice note nobody heard is never answered by guessing: ask once to write, then hand over.
        $unheard = $this->messageId !== null && Message::find($this->messageId)?->isUnheardAudio();
        if ($unheard && $this->conversation->messages()->where('automation_purpose', self::AUDIO_NOT_HEARD)
            ->where('created_at', '>', now()->subDay())->exists()) {
            if ($regras) {
                $forced ??= $failure('Áudios recebidos não puderam ser transcritos.');
            } elseif ($playbook) {
                $outreach->askForHuman($this->conversation, $playbook['lead'], 'Áudios recebidos não puderam ser transcritos.', 'erro_repetido');
                return;
            } else {
                $this->escalateNonProspectToHuman($empresa, $outreach, 'Áudios recebidos não puderam ser transcritos.', 'erro_repetido');
                return;
            }
        }

        $decision = $regras && !$unheard ? app(PlaybookConversation::class)->rules($this->conversation, $this->incomingText) : null;
        // A clear request keeps its own reason; a demo still to be asked about doesn't hold the bot here.
        if ($forced && (!$decision || ($decision['motivo'] === 'demonstracao' && $decision['preferencia'] === null))) {
            $decision = $forced;
        }
        $action = $unheard || $decision ? null : app(ConversationActions::class)->resolve($this->conversation, $this->incomingText, $playbook);
        // A prospect saying their system fails is talking about their operation, not about our support.
        if ($regras && ($action['reason'] ?? null) === 'operacao_parada') {
            $action = null;
        }
        if ($regras && ($action['reason'] ?? null) === 'negociacao') {
            [$decision, $action] = [['motivo' => 'negociacao', 'preferencia' => null, 'resumo' => null], null];
        }

        if ($decision) {
            $result = $handOver($decision);
            [$aiResponse, $handingOver] = [$result['message'], $result['handing_over']];
            if ($handingOver) {
                $this->conversation->update(['etapa_bot' => 'humano']);
            }
        } elseif ($action && ($playbook || !isset($action['reason']))) {
            $aiResponse = $action['message'];
            if (isset($action['reason'])) {
                $handoffCase = $this->escalateNonProspectToHuman($empresa, $outreach, $this->incomingText, $action['reason']);
                $handingOver = true;
                if (!$handoffCase) {
                    $aiResponse = __('conversation.failed', [], $empresa->locale ?: 'pt_BR');
                }
            } elseif (isset($action['stage'])) {
                $this->conversation->update(['etapa_bot' => $action['stage']]);
            }
        } elseif ($unheard) {
            $aiResponse = __('messages.audio_not_heard', [], $empresa->locale ?: 'pt_BR');

        // A prospect: the conversation skill leads, and may tell us a meeting was agreed.
        } elseif ($playbook) {
            try {
                $reply = app(ProspectingAgentAdapter::class)->conduct($this->conversation, $playbook, $this->messageId);
            } catch (BudgetExceeded) {
                $reply = null;
            }
            $this->conversation->refresh()->unsetRelation('empresa');
            if (!$this->conversation->botMayReply() || !$this->conversation->empresa?->bot_ativo) {
                return;
            }
            if ($this->messageId !== null && $this->conversation->messages()->where('sender', 'lead')->where('id', '>', $this->messageId)->exists()) {
                return;
            }
            if ($reply === null || app(ReplyExecutionPolicy::class)->haltReason($this->conversation->empresa)) {
                if (!$regras) {
                    $outreach->askForHuman($this->conversation, $playbook['lead'], 'A resposta automática não pôde ser gerada.', 'erro_repetido');

                    return;
                }
                // An empty answer: the playbook's handover below tells the contact where to go.
                $reply = ['mensagem' => '', 'etapa' => null, 'reuniao_inicio' => null, 'reuniao_quando' => null, 'reuniao_cancelada' => false];
            }
            $aiResponse = $reply['mensagem'] ?? '';
            $lead = $playbook['lead'];
            // The journey reads it: "convite" with the agenda on means the contact is choosing a time.
            if (in_array($reply['etapa'] ?? null, ConversationSkill::STAGES, true)) {
                $this->conversation->update(['etapa_bot' => $reply['etapa']]);
            }
            // What the contact said of themselves moves the role from the next reply on.
            if ($reply) {
                ContactRoleReader::declare($this->conversation, $lead, $reply['papel_declarado'] ?? null);
            }
            $material = $playbook['materials'][$reply['material_id'] ?? 0] ?? null;

            $callbackRequest = in_array($reply['retorno']['acao'] ?? null, ['agendar', 'cancelar'], true);
            $source = $this->messageId ? Message::find($this->messageId) : null;
            if ($callbackRequest && $source) {
                $aiResponse = app(CallbackService::class)->apply($this->conversation, $lead, $source, $reply['retorno']);
                $callbackReplaced = true;
            } elseif ($source && CallbackService::mayRequestCallback((string) $source->message)) {
                // A temporal phrase can also be unrelated to a callback: release a held referral.
                app(ReferralService::class)->learnFrom($source, deferCallback: false);
            }

            // Recorded even if no text goes out: the contact already said yes.
            if (!$regras && !$callbackRequest && $reply && $reply['reuniao_inicio'] !== null && $playbook['agenda']) {
                $locale = $empresa->locale ?: 'pt_BR';
                $meeting = $meetings->book($lead, $reply['reuniao_inicio'], $this->conversation);
                $others = $meeting ? null : $this->otherTimes($availability, $empresa, $reply['reuniao_inicio']);
                if (!$meeting && $others !== null) {
                    // Somebody else has it: say so and offer what is free.
                    $aiResponse = __('sellers.time_taken', ['horarios' => $others], $locale);
                } elseif (!$meeting) {
                    // Nothing to offer: don't confirm what isn't booked.
                    $aiResponse = __('messages.meeting_time_unavailable', [], $locale);
                    $outreach->askForHuman($this->conversation, $lead, 'Sem horário livre para marcar a reunião aceita.', 'outro');
                    $handingOver = true;
                } elseif ($aiResponse === '') {
                    // Booked, but the AI's text broke a rule: the contact still gets the confirmation.
                    $aiResponse = __('messages.meeting_confirmed', ['quando' => $availability->label($empresa, $meeting->starts_at)], $locale);
                }
            } elseif (!$regras && !$callbackRequest && $reply && $reply['reuniao_cancelada'] && $playbook['agenda']) {
                $meetings->cancelAll($lead);
            } elseif (!$regras && !$callbackRequest && $reply && ($reply['etapa'] ?? null) === 'agendada' && !$meetings->upcoming($lead)) {
                if (!$playbook['agenda'] && $reply['reuniao_quando'] !== null) {
                    $outreach->bookMeeting($lead, $reply['reuniao_quando']);
                }
                // With the agenda on, "agreed" without a bookable time must not read as confirmed.
                if ($playbook['agenda']) {
                    $aiResponse = __('messages.meeting_time_unavailable', [], $empresa->locale ?: 'pt_BR');
                    $outreach->askForHuman($this->conversation, $lead, 'Reunião aceita sem horário marcável.', 'outro');
                    $handingOver = true;
                }
            }

            // Asked for a person, or the contact is left unanswered (failed or rejected reply).
            // Guard against premature human handover when:
            // 1) The model misclassifies a gatekeeper referral exchange ("vou passar pra supervisora") as humano; or
            // 2) The empresa enabled full AI flow (bot_fluxo_completo_ia) and the contact didn't explicitly ask for a human.
            $unanswered = $aiResponse === '' && ($reply['etapa'] ?? null) !== 'automatica';
            $contactAskedHuman = $this->contactRequestedHuman($this->incomingText);
            $suppressSoftHandover = !$unanswered
                && ($reply['etapa'] ?? null) === 'humano'
                && !$contactAskedHuman
                && (
                    (bool) $empresa->bot_fluxo_completo_ia
                    || (($playbook['gatekeeper'] ?? false) && !$this->replyPromisesHuman($aiResponse))
                );
            $asked = $regras && !$callbackRequest ? app(PlaybookConversation::class)->decide($this->conversation, $reply) : null;
            $soft = !$callbackRequest && !$suppressSoftHandover && ($reply['etapa'] ?? null) === 'humano';
            if ($regras && ($asked || $unanswered || $soft)) {
                $result = $handOver($asked ?? ($unanswered
                    ? $failure('A resposta automática falhou ou foi recusada pela revisão.')
                    : ['motivo' => $contactAskedHuman ? 'vendedor' : 'sem_fonte', 'preferencia' => null, 'resumo' => null]));
                [$aiResponse, $handingOver, $material] = [$result['message'], $result['handing_over'], null];
                if ($handingOver) {
                    $this->conversation->update(['etapa_bot' => 'humano']);
                }
            } elseif ($regras) {
                if (!$callbackRequest) {
                    $aiResponse = app(InviteExperiment::class)->apply($this->conversation, $reply, $aiResponse);
                }
            } elseif ($unanswered || $soft) {
                $handoffCase = $outreach->askForHuman(
                    $this->conversation,
                    $lead,
                    $unanswered ? 'A resposta automática falhou ou foi recusada pela revisão.' : null,
                    match (true) {
                        $unanswered => 'erro_repetido',
                        $contactAskedHuman => 'pedido_humano',
                        default => 'duvida_sem_fonte',
                    },
                );
                $handingOver = true;
            }
        } else {
            // Opt-in workflow dispatch for non-prospect conversations (prospection stays untouched).
            $workflowResult = app(ReplyExecutionPolicy::class)->blockedReason($empresa) ? ['handoff' => false] : app(WorkflowEngine::class)->dispatchForMessage(
                $empresa,
                $this->conversation,
                $this->incomingText,
                $this->conversation->lead,
                $this->messageId,
            );
            if ($workflowResult['handoff']) {
                $handoffCase = $this->escalateNonProspectToHuman($empresa, $outreach, $workflowResult['handoff_motivo'] ?: 'Triagem automática encaminhou para humano.',
                    HandoffCase::classify(($workflowResult['handoff_motivo'] ?? '') . ' ' . $this->incomingText));
                $handoffMsg = trim((string) ($workflowResult['handoff_message'] ?? ''));
                if ($handoffMsg === '') {
                    return;
                }
                $aiResponse = $handoffMsg;
                $handingOver = true;
            } elseif ($action) {
                $handoffCase = $this->escalateNonProspectToHuman($empresa, $outreach, $this->incomingText, $action['reason']);
                $handingOver = true;
                $aiResponse = $handoffCase ? $action['message'] : __('conversation.failed', [], $empresa->locale ?: 'pt_BR');
            } else {
                // The empresa's configurable agent when switched on; otherwise (and on failure) the legacy bot.
                $answer = app(AgentEngine::class)->reply($this->conversation, $this->incomingText, $this->messageId);
                $aiResponse = $answer['mensagem'];
                if ($answer['handoff']) {
                    $handoffCase = $this->escalateNonProspectToHuman($empresa, $outreach, 'Agente de atendimento solicitou intervenção humana.',
                        $this->contactRequestedHuman($this->incomingText) ? 'pedido_humano' : 'duvida_sem_fonte');
                    $handingOver = true;
                }
                if ($answer['engine'] === 'blocked') {
                    return;
                }
            }
        }

        // A concrete promise needs a committed case, even under full AI automation.
        if (!$handingOver && !$callbackReplaced && !$decision && preg_match('/\b(?:a equipe|algu[eé]m da equipe|uma pessoa|o time) (?:vai |te |vai te )?(?:mandar?|enviar?|ligar?|chamar?|retornar?|responder)\b|\b(?:j[aá] avisei|vou avisar|vou encaminhar para) (?:a |algu[eé]m da )?equipe\b/iu', $aiResponse)) {
            if ($regras) {
                $result = $handOver(['motivo' => 'vendedor', 'preferencia' => null, 'resumo' => 'A resposta prometia retorno da equipe.']);
                [$aiResponse, $handingOver] = [$result['message'], $result['handing_over']];
            } else {
                $handoffCase = $this->escalateNonProspectToHuman($empresa, $outreach, $this->incomingText, 'pedido_humano');
                $handingOver = true;
                $aiResponse = __($handoffCase ? 'conversation.handoff' : 'conversation.failed', [], $empresa->locale ?: 'pt_BR');
            }
        }

        $this->conversation->refresh()->unsetRelation('empresa');
        if (empty($aiResponse) || !$this->conversation->botMayReply($handingOver) || !$this->conversation->empresa?->bot_ativo
            || app(ReplyExecutionPolicy::class)->haltReason($this->conversation->empresa)
            || !app(ProjectDeployment::class)->permitsReply($this->conversation, $this->messageId)) {
            return;
        }

        $channel = $this->conversation->whatsappChannel;

        if ($this->conversation->channel_scope_id && (!$channel?->canSend() || $channel->isUnlinked())) {
            return;
        }

        // The playbook's handover already paused the bot: its message goes even if the contact kept
        // writing meanwhile, so it isn't tied to the message it answers.
        if ($regras && $handingOver) {
            $replyTo = null;
        }

        if ($replyTo !== null && $this->conversation->messages()->where('sender', 'lead')->where('id', '>', $replyTo)->exists()) {
            return;
        }

        // Support handovers tell the protocol (only one that was committed) and the official number.
        if ($handingOver && !$regras && (!$playbook || $action) && ($handoffCase ?? null) !== null) {
            $aiResponse = rtrim($aiResponse) . "\n\n" . app(HandoffService::class)->contactLine($handoffCase, $this->conversation);
        }

        $image = $material && !$handingOver && !$callbackReplaced ? $material : null;
        $attributes = [
            'conversation_id' => $this->conversation->id,
            'sender' => 'user',
            'message' => $aiResponse,
            'type' => $image ? 'image' : 'text',
            'media_url' => $image?->url(),
            'sales_material_id' => $image?->id,
            'status' => 'sending',
            'ai_generated' => true,
            'automation_reply_state' => DeliverAutomatedReplyJob::QUEUED,
            'automation_purpose' => match (true) {
                $handingOver => 'handover',
                $unheard => self::AUDIO_NOT_HEARD,
                default => 'reply',
            },
        ];
        $message = $replyTo === null
            ? Message::create($attributes)
            : Message::firstOrCreate(['reply_to_message_id' => $replyTo], $attributes);
        if ($message->wasRecentlyCreated) {
            DeliverAutomatedReplyJob::dispatch($message->id)->afterCommit();
        }
    }

    /**
     * Up to three free times to offer instead of $taken, the ones closest to it first, written for
     * the contact. Null when $taken is itself free (the booking failed for another reason) or
     * nothing is.
     */
    private function otherTimes(AvailabilityService $availability, Empresa $empresa, string $taken): ?string
    {
        $slots = $availability->freeSlots($empresa);
        $tz = $empresa->timezone ?: config('app.timezone');
        try {
            $wanted = CarbonImmutable::createFromFormat('!Y-m-d H:i', trim($taken), $tz);
        } catch (\InvalidArgumentException) {
            return null;
        }
        if (!$slots || $availability->find($empresa, $taken)) {
            return null;
        }

        $distance = fn (CarbonImmutable $slot) => abs($slot->getTimestamp() - $wanted->getTimestamp());
        usort($slots, fn (CarbonImmutable $a, CarbonImmutable $b) => $distance($a) <=> $distance($b));
        $chosen = array_slice($slots, 0, 3);
        sort($chosen);

        return implode('; ', array_map(fn (CarbonImmutable $slot) => $availability->label($empresa, $slot), $chosen));
    }

    /**
     * Pauses automation on non-prospect handoffs and notifies the tenant owner (email via ProspectNeedsYou
     * when a lead exists, plus WhatsApp when notificar_dono_whatsapp is enabled), deduplicated per conversation.
     */
    private function contactRequestedHuman(string $text): bool
    {
        return (bool) preg_match(
            '/\b(humano|humana|atendente|falar com (uma )?pessoa|falar com algu[eé]m|rob[oô]|atendimento humano|persona real|hablar con alguien)\b/iu',
            $text,
        );
    }

    private function replyPromisesHuman(string $text): bool
    {
        return (bool) preg_match(
            '/\b(algu[eé]m da (empresa|equipe)|nossa equipe (vai|te)|um (atendente|especialista|vendedor) (vai|te)|uma pessoa (da empresa|vai|pode assumir)|alguien del equipo)\b/iu',
            $text,
        );
    }

    private function escalateNonProspectToHuman(Empresa $empresa, OutreachService $outreach, string $motivo, string $caso = 'outro'): ?HandoffCase
    {
        $lead = $this->conversation->lead;
        if ($lead) {
            return $outreach->askForHuman($this->conversation, $lead, $motivo, $caso);
        }

        $this->conversation->requestHuman();
        $case = app(HandoffService::class)->open($this->conversation, $caso, $motivo);
        app(OwnerWhatsAppNotifier::class)->notifyHumanNeeded($empresa, $this->conversation, null, $case ? "{$case->protocolo} {$motivo}" : $motivo);

        return $case;
    }
}
