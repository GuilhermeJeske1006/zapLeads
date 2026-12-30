<?php

namespace App\Jobs;

use App\Models\Agent;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\HandoffCase;
use App\Models\Lead;
use App\Models\Message;
use App\Services\InboundMessageService;
use App\Services\Agents\ProspectingAgentAdapter;
use App\Services\Agents\ReplyExecutionPolicy;
use App\Services\Prospecting\ConversationActions;
use App\Services\Costs\BudgetExceeded;
use App\Services\Autopilot\IncidentService;
use App\Services\Autopilot\OwnerWhatsAppNotifier;
use App\Services\Tenancy\TenantContext;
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
use App\Support\Phone;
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

    /** A concrete promise that a person will follow up: it needs a committed case. */
    private const HUMAN_PROMISE = '/\b(?:a equipe|algu[eé]m da equipe|uma pessoa|o time) (?:vai |te |vai te )?(?:mandar?|enviar?|ligar?|chamar?|retornar?|responder)\b|\b(?:j[aá] avisei|vou avisar|vou encaminhar para) (?:a |algu[eé]m da )?equipe\b/iu';

    public const PROCESSING = 'reply_processing';
    public const PROCESSED = 'reply_processed';
    public const UNCERTAIN = 'reply_uncertain';

    /** Times this job went back to the queue because another conversation of the same lead was being answered. */
    private const MAX_DEFERRALS = 3;

    private const DEFERRAL_DELAY_SECONDS = 20;

    /** Bounded grace period while the contact is actively typing ("composing") on WhatsApp. */
    public const MAX_TYPING_DEFERRALS = 6;

    public const TYPING_DEFER_SECONDS = 15;

    /** Set when this run scheduled a callback to another person: the callback writes to them. */
    private bool $callbackForOther = false;

    public function __construct(
        private Conversation $conversation,
        private string $incomingText,
        private ?int $messageId = null,
        private int $deferrals = 0,
        private int $typingDeferrals = 0,
    ) {}

    public function handle(AIService $ai, WhatsAppService $whatsApp, OutreachService $outreach, TenantContext $tenants): void
    {
        $this->conversation->refresh()->unsetRelation('empresa');
        $empresa = $this->conversation->empresa;

        // The contact may have opted out since the message that triggered this.
        if (!$empresa?->bot_ativo || !$this->conversation->botMayReply()) {
            return;
        }

        $tenants->runAs($empresa, function () use ($outreach, $empresa, $tenants): void {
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
                    // Nobody will answer: a referral held back for this reply must not be lost.
                    app(ReferralService::class)->release($this->conversation);

                    return;
                }

                // One lead, one speaker: the front desk's and the owner's conversations are answered one at
                // a time, so two bots never ask the same question or contradict each other.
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
                        || app(ReplyExecutionPolicy::class)->haltReason($this->conversation->empresa)) {
                        return;
                    }
                    if ($this->shouldDeferForTyping()) {
                        $this->deferForTyping();

                        return;
                    }
                    if (!$this->claimInbound()) {
                        return;
                    }

                    try {
                        $this->respond($outreach, $this->conversation->empresa);
                    } finally {
                        // A newer message is answered by its own job, which reads the whole burst.
                        if ($this->messageId === null || !$this->conversation->messages()->where('sender', 'lead')->where('id', '>', $this->messageId)->exists()) {
                            app(ReferralService::class)->release($this->conversation, $this->callbackForOther);
                        }
                    }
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

    private function respond(OutreachService $outreach, Empresa $empresa): void
    {
        $channel = $this->conversation->whatsappChannel;
        $playbook = !$channel?->agent_id || $channel->agent?->tipo === Agent::TIPO_PROSPECCAO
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
        // Set when a task for the team was opened for what the reply may promise.
        $promiseBacked = false;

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
            // A stop the word lists missed: recorded and confirmed like any other, never only promised.
            if ($reply['pediu_parar'] ?? false) {
                app(InboundMessageService::class)->stop($this->conversation);

                return;
            }
            if ($reply === null || app(ReplyExecutionPolicy::class)->haltReason($this->conversation->empresa)) {
                if (!$regras) {
                    $outreach->askForHuman($this->conversation, $playbook['lead'], 'A resposta automática não pôde ser gerada.', 'erro_repetido');

                    return;
                }
                // An empty answer: the playbook's handover below tells the contact where to go.
                $reply = ['mensagem' => '', 'etapa' => null, 'reuniao_quando' => null];
            }
            $aiResponse = $reply['mensagem'] ?? '';
            if ($playbook['gatekeeper'] ?? false) {
                $aiResponse = $this->withoutPromiseAboutOwner($aiResponse, $empresa);
            }
            $lead = $playbook['lead'];
            // The journey reads it.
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
                $this->callbackForOther = ($reply['retorno']['outro_contato'] ?? false) === true;
            }
            if (($reply['etapa'] ?? null) !== 'automatica') {
                $promiseBacked = $this->openEmailTask($lead);
            }

            // Recorded even if no text goes out: the contact already said yes.
            if (!$regras && !$callbackRequest && ($reply['etapa'] ?? null) === 'agendada' && $reply['reuniao_quando'] !== null) {
                $outreach->bookMeeting($lead, $reply['reuniao_quando']);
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
            $soft = !$callbackRequest && !$suppressSoftHandover && ($reply['etapa'] ?? null) === 'humano'
                // A lone emoji asks for nobody.
                && !PlaybookConversation::saysNothing($this->incomingText);
            if ($regras && ($asked || $unanswered || $soft)) {
                $result = $handOver($asked ?? ($unanswered
                    ? $failure('A resposta automática falhou ou foi recusada pela revisão.')
                    : ['motivo' => $contactAskedHuman ? 'vendedor' : 'sem_fonte', 'preferencia' => null, 'resumo' => null]));
                // What the data answers isn't lost because the rest goes to a person.
                $answer = !$unanswered ? trim((string) ($reply['resposta'] ?? '')) : '';
                [$aiResponse, $handingOver, $material] = [trim("{$answer}\n\n{$result['message']}"), $result['handing_over'], null];
                if ($handingOver) {
                    $this->conversation->update(['etapa_bot' => 'humano']);
                }
            } elseif ($regras) {
                if ((($playbook['welcome'] ?? false) || ($playbook['first_contact'] ?? false)) && !$callbackRequest) {
                    $aiResponse = $regras->welcome($aiResponse);
                }
                // With an image the caption is about it: inviting to "see an example" would contradict it.
                if (!$callbackRequest && !$material) {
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
            // The bot only talks to prospects: anyone else goes to a person.
            $handoffCase = $this->escalateNonProspectToHuman($empresa, $outreach,
                $action ? $this->incomingText : 'Contato fora da prospecção aguarda resposta.', $action['reason'] ?? 'outro');
            if (!$action) {
                return;
            }
            $handingOver = true;
            $aiResponse = $handoffCase ? $action['message'] : __('conversation.failed', [], $empresa->locale ?: 'pt_BR');
        }

        // The front desk asked for something to forward: without the link, whoever gets it can't be
        // tied to the lead.
        if (!$handingOver && !$callbackReplaced && $aiResponse !== '' && ($link = $playbook['bridge_link'] ?? null)
            && $this->asksForTextToForward($this->incomingText) && !str_contains($aiResponse, (string) $playbook['lead']->ponte_codigo)) {
            $line = __('conversation.forward_link', ['link' => $link], $empresa->locale ?: 'pt_BR');
            // Two links would leave the wrong one to be forwarded.
            $aiResponse = preg_match('~https?://|wa\.me/~i', $aiResponse) ? $line : rtrim($aiResponse) . "\n\n" . $line;
        }

        // A concrete promise needs a committed case, even under full AI automation.
        if (!$handingOver && !$callbackReplaced && !$decision && !$promiseBacked && preg_match(self::HUMAN_PROMISE, $aiResponse)) {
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
            || app(ReplyExecutionPolicy::class)->haltReason($this->conversation->empresa)) {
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
        if ($handingOver && (!$playbook || $action) && ($handoffCase ?? null) !== null) {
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
     * Pauses automation on non-prospect handoffs and notifies the tenant owner (email via ProspectNeedsYou
     * when a lead exists, plus WhatsApp when notificar_dono_whatsapp is enabled), deduplicated per conversation.
     */
    private function contactRequestedHuman(string $text): bool
    {
        return (bool) preg_match(
            // "Vc é robô?" is a question the reply answers, not a request for a person.
            '/\b(humano|humana|atendente|falar com (uma )?pessoa|falar com algu[eé]m|n[aã]o (quero|falo com) (falar com )?rob[oô]|atendimento humano|persona real|hablar con alguien)\b/iu',
            $text,
        );
    }

    /**
     * The contact gave an e-mail to receive something: the bot sends none, so a person gets the task.
     */
    private function openEmailTask(Lead $lead): bool
    {
        $email = ReplyPlaybook::emailToSendTo($this->incomingText);
        if ($email === null) {
            return false;
        }

        $task = "Enviar material por e-mail para {$email}.";
        $case = app(HandoffService::class)->open($this->conversation, 'outro', $task, $lead);
        if (!$case) {
            return false;
        }
        if (($case->detalhes['email'] ?? null) !== $email) {
            $case->update(['detalhes' => [...(array) $case->detalhes, 'email' => $email]]);
            app(OwnerWhatsAppNotifier::class)->notifyHumanNeeded($this->conversation->empresa, $this->conversation, $lead, "{$case->protocolo} {$task}");
        }

        return true;
    }

    /**
     * A front desk passing the owner's number on is not asking for a person: a sentence promising
     * that someone will call the owner is dropped, instead of handing the front desk over to sales.
     */
    private function withoutPromiseAboutOwner(string $reply, Empresa $empresa): string
    {
        if ($this->contactRequestedHuman($this->incomingText)
            || preg_match('/\b(me (?:liga|ligue|chama|chame|retorna|retorne)|algu[eé]m (?:me )?(?:liga|chama))\b/iu', $this->incomingText)) {
            return $reply;
        }

        $passedANumber = Phone::findIn($this->incomingText, $empresa->country ?? 'BR', $this->conversation->telefone_e164) !== [];
        $sentences = preg_split('/(?<=[.!?])\s+/u', trim($reply), -1, PREG_SPLIT_NO_EMPTY);
        $kept = array_filter($sentences, fn (string $sentence) => !preg_match(self::HUMAN_PROMISE, $sentence)
            || !($passedANumber || preg_match('/\b(ele|ela|o dono|a dona|o respons[aá]vel)\b/iu', $sentence)));
        if (count($kept) === count($sentences)) {
            return $reply;
        }

        return $kept === []
            ? __('conversation.referral_thanks', [], $empresa->locale ?: 'pt_BR')
            : implode(' ', $kept);
    }

    private function asksForTextToForward(string $text): bool
    {
        if (preg_match('/\b(n[aã]o|nem)\b[^.!?]{0,15}\b(encaminh|repass|posso)/iu', $text)) {
            return false;
        }

        return (bool) preg_match('/\b(encaminh\w*|repass\w*)|\b(manda\w*|mande\w*|envia\w*|envie|passa|escreve\w*)\b[^.!?]{0,30}\b(texto|mensagem|msg|link)\b/iu', $text);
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
