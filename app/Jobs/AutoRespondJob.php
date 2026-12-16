<?php

namespace App\Jobs;

use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Message;
use App\Services\Agency\ProjectDeployment;
use App\Services\Agents\AgentEngine;
use App\Services\Agents\ProspectingAgentAdapter;
use App\Services\Agents\ReplyExecutionPolicy;
use App\Services\Costs\BudgetExceeded;
use App\Services\Autopilot\OwnerWhatsAppNotifier;
use App\Services\Tenancy\TenantContext;
use App\Services\Workflows\WorkflowEngine;
use App\Services\Agenda\AvailabilityService;
use App\Services\Agenda\MeetingService;
use App\Services\AIService;
use App\Services\Prospecting\OutreachService;
use App\Services\Prospecting\CallbackService;
use App\Services\Prospecting\ContactRoleReader;
use App\Services\Prospecting\ReferralService;
use App\Services\Prospecting\ReplyPlaybook;
use App\Services\Prospecting\SilenceFollowUp;
use App\Services\WhatsAppService;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

class AutoRespondJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    /** Bot replies to one conversation in 24h: past this, two bots may be talking to each other. */
    public const DAILY_LIMIT = 15;

    private const AUDIO_NOT_HEARD = 'audio_not_heard';

    /** How fast the bot "types" while the contact sees "digitando…". */
    private const TYPING_CHARS_PER_SECOND = 25;

    /** Times this job went back to the queue because another conversation of the same lead was being answered. */
    private const MAX_DEFERRALS = 3;

    private const DEFERRAL_DELAY_SECONDS = 20;

    public function __construct(
        private Conversation $conversation,
        private string $incomingText,
        private ?int $messageId = null,
        private int $deferrals = 0,
    ) {}

    public function handle(AIService $ai, WhatsAppService $whatsApp, OutreachService $outreach, MeetingService $meetings, AvailabilityService $availability, TenantContext $tenants): void
    {
        $this->conversation->refresh()->unsetRelation('empresa');
        $empresa = $this->conversation->empresa;

        // The contact may have opted out since the message that triggered this.
        if (!$empresa?->bot_ativo || !$this->conversation->botMayReply()) {
            return;
        }

        $tenants->runAs($empresa, function () use ($ai, $whatsApp, $outreach, $meetings, $availability, $empresa, $tenants): void {
            $ttl = max(10, (int) config('agents.conversation_lock_seconds', 90));
            $wait = max(0, (int) config('agents.conversation_lock_wait_seconds', 10));
            $lock = Cache::lock($tenants->cacheKey("auto_respond:conv:{$this->conversation->id}"), $ttl);

            if (!$this->acquireConversationLock($lock, $wait)) {
                Log::info('AutoRespondJob skipped: conversation lock active', [
                    'empresa_id' => $empresa->id,
                    'conversation_id' => $this->conversation->id,
                    'message_id' => $this->messageId,
                ]);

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
                    $this->deferForLead($empresa->id);

                    return;
                }

                try {
                    $this->conversation->refresh()->unsetRelation('empresa');
                    if (!$this->conversation->empresa?->bot_ativo || !$this->conversation->botMayReply()
                        || !app(ProjectDeployment::class)->permitsReply($this->conversation, $this->messageId)) {
                        return;
                    }
                    $this->respond($ai, $whatsApp, $outreach, $meetings, $availability, $this->conversation->empresa);
                } finally {
                    $leadLock?->release();
                }
            } finally {
                $lock->release();
            }
        });
    }

    /** The lead is being answered in another conversation: try again shortly instead of dropping this message. */
    private function deferForLead(int $empresaId): void
    {
        $context = ['empresa_id' => $empresaId, 'conversation_id' => $this->conversation->id, 'message_id' => $this->messageId];

        if ($this->deferrals >= self::MAX_DEFERRALS) {
            Log::warning('AutoRespondJob gave up: lead busy in another conversation', $context);

            return;
        }

        Log::info('AutoRespondJob deferred: lead busy in another conversation', $context + ['deferrals' => $this->deferrals]);
        dispatch(new self($this->conversation, $this->incomingText, $this->messageId, $this->deferrals + 1))
            ->delay(now()->addSeconds(self::DEFERRAL_DELAY_SECONDS));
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

    private function respond(AIService $ai, WhatsAppService $whatsApp, OutreachService $outreach, MeetingService $meetings, AvailabilityService $availability, Empresa $empresa): void
    {

        // Messages sent in a burst get one answer, from the job of the last one.
        if ($this->messageId !== null && $this->conversation->messages()->where('sender', 'lead')->where('id', '>', $this->messageId)->exists()) {
            return;
        }

        $playbook = $this->conversation->whatsappChannel?->agent_id
            ? null
            : ReplyPlaybook::for($this->conversation);
        $replyTo = $playbook ? null : $this->messageId;
        if ($replyTo !== null && (
            !$this->conversation->messages()->whereKey($replyTo)->where('sender', 'lead')->exists()
            || $this->conversation->messages()->where('reply_to_message_id', $replyTo)->exists()
        )) {
            return;
        }

        $sentToday = $this->conversation->messages()
            ->where('ai_generated', true)
            ->where('created_at', '>', now()->subDay())
            ->count();
        if ($sentToday >= self::DAILY_LIMIT) {
            if ($playbook) {
                $outreach->askForHuman($this->conversation, $playbook['lead']);
            } else {
                $this->escalateNonProspectToHuman($empresa, $outreach, 'Limite diário de respostas automáticas atingido.');
            }
            return;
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
            if ($playbook) {
                $outreach->askForHuman($this->conversation, $playbook['lead']);
            } else {
                $this->escalateNonProspectToHuman($empresa, $outreach, 'Áudios recebidos não puderam ser transcritos.');
            }
            return;
        }

        if ($unheard) {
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
                $outreach->askForHuman($this->conversation, $playbook['lead']);

                return;
            }
            $aiResponse = $reply['mensagem'] ?? '';
            $lead = $playbook['lead'];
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
            if (!$callbackRequest && $reply && $reply['reuniao_inicio'] !== null && $playbook['agenda']) {
                $locale = $empresa->locale ?: 'pt_BR';
                $meeting = $meetings->book($lead, $reply['reuniao_inicio'], $this->conversation);
                $others = $meeting ? null : $this->otherTimes($availability, $empresa, $reply['reuniao_inicio']);
                if (!$meeting && $others !== null) {
                    // Somebody else has it: say so and offer what is free.
                    $aiResponse = __('sellers.time_taken', ['horarios' => $others], $locale);
                } elseif (!$meeting) {
                    // Nothing to offer: don't confirm what isn't booked.
                    $aiResponse = __('messages.meeting_time_unavailable', [], $locale);
                    $outreach->askForHuman($this->conversation, $lead);
                    $handingOver = true;
                } elseif ($aiResponse === '') {
                    // Booked, but the AI's text broke a rule: the contact still gets the confirmation.
                    $aiResponse = __('messages.meeting_confirmed', ['quando' => $availability->label($empresa, $meeting->starts_at)], $locale);
                }
            } elseif (!$callbackRequest && $reply && $reply['reuniao_cancelada'] && $playbook['agenda']) {
                $meetings->cancelAll($lead);
            } elseif (!$callbackRequest && $reply && ($reply['etapa'] ?? null) === 'agendada' && !$meetings->upcoming($lead)) {
                if ($reply['reuniao_quando'] !== null) {
                    $outreach->bookMeeting($lead, $reply['reuniao_quando']);
                }
                // With the agenda on, "agreed" without a bookable time must not read as confirmed.
                if ($playbook['agenda']) {
                    $aiResponse = __('messages.meeting_time_unavailable', [], $empresa->locale ?: 'pt_BR');
                    $outreach->askForHuman($this->conversation, $lead);
                    $handingOver = true;
                }
            }

            // Asked for a person, or the contact is left unanswered (failed or rejected reply).
            $unanswered = $aiResponse === '' && ($reply['etapa'] ?? null) !== 'automatica';
            if ($unanswered || (!$callbackRequest && ($reply['etapa'] ?? null) === 'humano')) {
                $outreach->askForHuman($this->conversation, $lead);
                $handingOver = true;
            }
        } else {
            // Opt-in workflow dispatch for non-prospect conversations (prospection stays untouched).
            $workflowResult = app(ReplyExecutionPolicy::class)->blockedReason($empresa) ? ['handoff' => false] : app(WorkflowEngine::class)->dispatchForMessage(
                $empresa,
                $this->conversation,
                $this->incomingText,
                $this->conversation->lead,
            );
            if ($workflowResult['handoff']) {
                $this->escalateNonProspectToHuman($empresa, $outreach, $workflowResult['handoff_motivo'] ?: 'Triagem automática encaminhou para humano.');
                $handoffMsg = trim((string) ($workflowResult['handoff_message'] ?? ''));
                if ($handoffMsg === '') {
                    return;
                }
                $aiResponse = $handoffMsg;
                $handingOver = true;
            } else {
                // The empresa's configurable agent when switched on; otherwise (and on failure) the legacy bot.
                $answer = app(AgentEngine::class)->reply($this->conversation, $this->incomingText, $this->messageId);
                $aiResponse = $answer['mensagem'];
                if ($answer['handoff']) {
                    $this->escalateNonProspectToHuman($empresa, $outreach, 'Agente de atendimento solicitou intervenção humana.');
                    $handingOver = true;
                }
                if ($answer['engine'] === 'blocked') {
                    return;
                }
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

        $seconds = self::typingSeconds($aiResponse);
        if ($seconds > 0 && $whatsApp->typing($this->conversation->telefone, $this->conversation->empresa_id, $channel)) {
            Sleep::for($seconds)->seconds();

            // A person may have taken over, or the contact opted out, while it was "typing".
            $this->conversation->refresh()->unsetRelation('empresa');
            if (!$this->conversation->botMayReply($handingOver) || !$this->conversation->empresa?->bot_ativo
                || !app(ProjectDeployment::class)->permitsReply($this->conversation, $this->messageId)) {
                $whatsApp->typing($this->conversation->telefone, $this->conversation->empresa_id, $channel, false);
                return;
            }
        }

        if ($replyTo !== null && $this->conversation->messages()->where('sender', 'lead')->where('id', '>', $replyTo)->exists()) {
            return;
        }

        $attributes = [
            'conversation_id' => $this->conversation->id,
            'sender'          => 'user',
            'message'         => $aiResponse,
            'type'            => 'text',
            'status'          => 'sending',
            'ai_generated'    => true,
            'automation_purpose' => match (true) {
                $handingOver => 'handover',
                $unheard     => self::AUDIO_NOT_HEARD,
                default      => 'reply',
            },
        ];
        $message = $replyTo === null
            ? Message::create($attributes)
            : Message::firstOrCreate(['reply_to_message_id' => $replyTo], $attributes);
        if (!$message->wasRecentlyCreated) {
            return;
        }

        // The image goes only with the AI's own words, which are its caption.
        $result = null;
        $image = $material && !$handingOver && !$callbackReplaced ? $material->dataUrl() : null;
        if ($image) {
            $message->update(['type' => 'image', 'media_url' => $material->url(), 'sales_material_id' => $material->id]);
            $result = $whatsApp->sendImageMessage(
                $this->conversation->telefone,
                $image,
                $aiResponse,
                $this->conversation->empresa_id,
                $channel,
                $message,
            );
        }

        // No image, or it didn't go: the words alone still answer the contact.
        if (!($result['success'] ?? false)) {
            if ($image) {
                $message->update(['type' => 'text', 'media_url' => null, 'sales_material_id' => null]);
            }
            $result = $whatsApp->sendTextMessage(
                $this->conversation->telefone,
                $aiResponse,
                $this->conversation->empresa_id,
                $channel,
                $message,
            );
        }

        if ($result['success'] ?? false) {
            $this->conversation->lead?->markApproached();

            $message->update(['provider_message_id' => $result['data']['id'] ?: null]);
            $message->advanceStatus(WhatsAppService::localStatus($result['data']['status']));

            if (!$handingOver) {
                app(SilenceFollowUp::class)->watch($this->conversation, $message);
            }
        } else {
            $message->advanceStatus('failed', $result['code'] ?? null);
        }
    }

    /** By the size of the text: at least 2s, at most the configured ceiling (0 turns it off). */
    private static function typingSeconds(string $text): int
    {
        // The worker is held while it waits: never long enough to reach the job timeout.
        $max = min(20, max(0, (int) config('services.bot.typing_max_seconds')));

        return min($max, max(2, (int) ceil(mb_strlen($text) / self::TYPING_CHARS_PER_SECOND)));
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
    private function escalateNonProspectToHuman(Empresa $empresa, OutreachService $outreach, string $motivo): void
    {
        $lead = $this->conversation->lead;
        if ($lead) {
            $outreach->askForHuman($this->conversation, $lead);
        } else {
            $this->conversation->requestHuman();
        }

        if ($empresa->notificar_dono_whatsapp) {
            $contact = $lead?->nome ?: ($this->conversation->perfil_nome ?: $this->conversation->telefone);
            $text = "[{$empresa->nome}] Atendimento precisa de humano ({$contact}): {$motivo}";
            app(OwnerWhatsAppNotifier::class)->send(
                $empresa,
                $text,
                dedupeKey: "handoff:conv:{$this->conversation->id}",
                cooldownMinutes: 30,
            );
        }
    }
}
