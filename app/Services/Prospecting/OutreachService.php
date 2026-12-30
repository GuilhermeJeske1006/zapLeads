<?php

namespace App\Services\Prospecting;

use App\Jobs\GenerateOutreachDraftJob;
use App\Jobs\SendOutreachDraftJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Services\Operations\KillSwitchService;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\OutreachAttempt;
use App\Models\OutreachDraft;
use App\Models\WhatsAppChannel;
use App\Models\WhatsAppTemplate;
use App\Notifications\ProspectNeedsYou;
use App\Services\Costs\UsageMeter;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The one place that decides whether and how a prospect is approached. Nothing goes out without
 * review: request() queues a draft (written in three angles), the user picks and edits one, then
 * either approve() schedules it on the API channel or markAssisted() records that they sent it from
 * their own WhatsApp. Once sent, FollowUpCadence queues the follow-ups the same way.
 */
class OutreachService
{
    /** One "needs you" e-mail per conversation in this window. */
    private const HUMAN_ALERT_HOURS = 12;

    /** A send job later than this after its slot books a new one instead of sending. */
    private const LATE_GRACE_MINUTES = 10;

    /** The variant of a first message to a referred contact. */
    public const REFERRAL_ANGLE = 'indicacao';

    public function __construct(
        private readonly OutreachWriter $writer,
        private readonly OutreachScheduler $scheduler,
        private readonly FollowUpCadence $cadence,
        private readonly UsageMeter $meter,
        private readonly AngleExperiment $experiment,
        private readonly LeadFunnel $funnel,
    ) {}

    /** @throws OutreachException when the lead can't receive WhatsApp messages */
    public function assertReachable(Lead $lead, bool $manual = false): void
    {
        if (!$manual && $lead->empresa()->value('operacao_pausada_at')) {
            throw new OutreachException('operation_paused');
        }
        if (trim((string) $lead->telefone) === '') {
            throw new OutreachException('no_phone');
        }

        if (!$lead->telefone_e164) {
            throw new OutreachException('invalid_phone');
        }

        // A contact can opt out before becoming a lead; their conversation is blocked then.
        $blocked = Conversation::where('empresa_id', $lead->empresa_id)
            ->where('telefone_e164', $lead->telefone_e164)
            ->where('status', 'blocked')
            ->exists();

        if ($lead->isOptedOut() || $blocked) {
            throw new OutreachException('opted_out');
        }
    }

    /**
     * The API sends only to probable WhatsApps: a lead whose enrichment found none can still be
     * called, or tried from the user's own WhatsApp.
     *
     * @throws OutreachException
     */
    /** Scheduling on a number that isn't linked would only fail at send time. */
    private function assertLinked(WhatsAppChannel $channel): void
    {
        if ($channel->isUnlinked()) {
            throw new OutreachException('channel_disconnected');
        }
    }

    private function assertReachableByApi(Lead $lead, bool $manual = false): void
    {
        $this->assertReachable($lead, $manual);
        app(ContactEligibility::class)->assert($lead, manual: $manual);

        if ($lead->lacksProbableWhatsApp()) {
            throw new OutreachException('no_whatsapp');
        }
    }

    /**
     * Puts the lead in the review queue; the message is written in the background. A lead already
     * in the queue keeps its draft. No channel is needed: the user may send it from their own WhatsApp.
     * $indicacao: the lead's team passed this number on (ReferralService), the message says so.
     * $manual: started explicitly by a person on the UI; works even when automation is paused.
     *
     * @throws OutreachException
     */
    public function request(Lead $lead, ?WhatsAppChannel $channel = null, bool $indicacao = false, bool $manual = false): OutreachDraft
    {
        return DB::transaction(function () use ($lead, $channel, $indicacao, $manual) {
            Empresa::whereKey($lead->empresa_id)->lockForUpdate()->firstOrFail();

            return $this->requestLocked($lead, $channel, $indicacao, $manual);
        });
    }

    private function requestLocked(Lead $lead, ?WhatsAppChannel $channel, bool $indicacao, bool $manual): OutreachDraft
    {
        $this->assertReachable($lead, $manual);

        $empresa = $lead->empresa;
        if (!$manual && !app(KillSwitchService::class)->permitsAutomation($empresa, KillSwitchService::SCOPE_PROSPECTING)) {
            throw new OutreachException('project_operation_blocked');
        }
        if ($channel && ($channel->isManual() || (int) $channel->empresa_id !== (int) $empresa->id)) {
            throw new OutreachException('no_channel');
        }

        $pending = $empresa->outreachDrafts()
            ->where('lead_id', $lead->id)
            ->whereIn('status', OutreachDraft::PENDING)
            ->first();

        if ($pending) {
            if ($manual && !$pending->manual) {
                $pending->update(['manual' => true]);
            }

            return $pending;
        }

        // Two places can end up with one number (enrichment finds the same wa.me on a site):
        // one cold message per person, not one per lead.
        $sameNumber = $empresa->outreachDrafts()
            ->where('lead_id', '!=', $lead->id)
            ->where('etapa', 0)
            ->whereIn('status', [...OutreachDraft::PENDING, 'sent'])
            ->whereHas('lead', fn ($q) => $q->where('telefone_e164', $lead->telefone_e164))
            ->exists();

        if ($sameNumber) {
            throw new OutreachException('duplicate_phone');
        }

        $this->releaseFirstContactKey((int) $empresa->id, $lead->telefone_e164);
        try {
            $draft = OutreachDraft::create([
                'empresa_id'          => $empresa->id,
                'lead_id'             => $lead->id,
                'whatsapp_channel_id' => $channel?->id,
                'status'              => 'generating',
                'indicacao'           => $indicacao,
                'manual'              => $manual,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another worker queued a first message to this number in the meantime (primeiro_contato_chave).
            throw new OutreachException('duplicate_phone');
        }

        if (!$channel && ($assigned = $this->writingChannel($draft))) {
            $draft->update(['whatsapp_channel_id' => $assigned->id]);
        }

        GenerateOutreachDraftJob::dispatch($draft->id)->afterCommit();

        return $draft;
    }

    /**
     * Writes the message (GenerateOutreachDraftJob): the first one in three angles, with the one
     * the A/B test suggests picked (AngleExperiment), or the follow-up of the draft's cadence step. With
     * auto-send on, approves it right away.
     */
    public function prepare(OutreachDraft $draft): void
    {
        $manual = (bool) $draft->manual;
        $automationPermitted = app(KillSwitchService::class)->permitsAutomation($draft->empresa, KillSwitchService::SCOPE_PROSPECTING);
        if (!$manual && !$automationPermitted) {
            return;
        }
        $written = $this->meter->within(
            ['empresa_id' => $draft->empresa_id, 'lead_id' => $draft->lead_id, 'origem' => 'abordagem', 'manual' => $manual],
            fn () => match (true) {
                $draft->isFollowUp() => $this->writeFollowUp($draft),
                $draft->indicacao    => $this->writeReferral($draft),
                default              => $this->writeFirst($draft),
            },
        );

        if ($written === null) {
            OutreachDraft::whereKey($draft->id)->where('status', 'generating')->update(['status' => 'failed', 'erro' => 'generation_failed']);
            return;
        }

        $draft->refresh();
        if ($draft->status !== 'generating' || (!$manual && $draft->empresa()->value('operacao_pausada_at'))) {
            return;
        }
        $draft->update($written + ['status' => 'draft', 'erro' => null]);

        // A number the lead's own team passed on may skip review on its own switch: someone there asked for the contact.
        // Auto-send only runs while automation is permitted; manual drafts created during a pause wait for human review.
        if (app(KillSwitchService::class)->permitsAutomation($draft->empresa, KillSwitchService::SCOPE_PROSPECTING)
            && ($draft->empresa->prospeccao_envio_automatico || ($draft->indicacao && $draft->empresa->indicacao_envio_automatico))) {
            try {
                $this->approve($draft);
            } catch (OutreachException) {
                // Stays in the queue: the user decides how to send it.
            }
        }
    }

    /** The user picked another angle in the review card: its text replaces the current one. */
    public function chooseVariant(OutreachDraft $draft, string $angulo): void
    {
        $variante = $draft->variante($angulo);

        if ($draft->status === 'draft' && $variante) {
            $draft->update(['variante_escolhida' => $angulo, 'texto_final' => $variante['mensagem']]);
        }
    }

    /**
     * Schedules the draft on the API channel at its next free slot (daily cap, business hours,
     * random gap). Refused when WhatsApp wouldn't deliver it: outside the 24h session that takes
     * an approved template.
     *
     * @throws OutreachException
     */
    public function approve(OutreachDraft $draft, ?string $texto = null, bool $manual = false): OutreachDraft
    {
        return DB::transaction(function () use ($draft, $texto, $manual) {
            // Serialize slot reservations across all workers and channels of this tenant.
            Empresa::whereKey($draft->empresa_id)->lockForUpdate()->firstOrFail();
            $draft->refresh();

            return $this->approveLocked($draft, $texto, $manual);
        });
    }

    private function approveLocked(OutreachDraft $draft, ?string $texto, bool $manual): OutreachDraft
    {
        $this->assertStatus($draft, 'draft');

        if ($texto !== null) {
            $draft->texto_final = trim($texto);
        }
        if (trim((string) $draft->texto_final) === '') {
            throw new OutreachException('empty_message');
        }

        $isManual = $manual || (bool) $draft->manual;
        $this->assertReachableByApi($draft->lead, $isManual);
        $this->assertNumberNotReached($draft);
        $this->assertSameRecipient($draft);
        $channel = $this->channelFor($draft);
        $this->assertLinked($channel);
        $this->templateFor($draft, $channel);

        $slot = $this->scheduler->nextSlot(
            $channel,
            $draft->lead->horario_funcionamento,
            avoidWindows: ApproachProfile::avoidWindows($draft->lead),
            botDelaySeconds: $isManual ? 0 : $draft->empresa->randomReplyDelaySeconds(),
        );

        $draft->fill([
            'whatsapp_channel_id' => $channel->id,
            'status'              => 'approved',
            'scheduled_for'       => $slot,
            'erro'                => null,
            'manual'              => $isManual,
        ])->save();

        SendOutreachDraftJob::dispatch($draft->id)->delay($slot)->afterCommit();

        return $draft;
    }

    /** Rebook missed reservations and ignore duplicate jobs that arrive before their current slot. */
    public function deferMissedSlot(OutreachDraft $draft): bool
    {
        return DB::transaction(function () use ($draft) {
            Empresa::whereKey($draft->empresa_id)->lockForUpdate()->firstOrFail();
            $draft->refresh();
            if ($draft->status !== 'approved') {
                return true;
            }
            $this->assertReachableByApi($draft->lead, (bool) $draft->manual);
            $this->assertStillWanted($draft);
            if ($draft->scheduled_for?->isFuture()) {
                return true;
            }

            $channel = $this->channelFor($draft);
            // Only a job on time may send: a worker that was down would otherwise send at night, or all at once.
            if ($draft->scheduled_for?->gt(now()->subMinutes(self::LATE_GRACE_MINUTES))
                && $this->scheduler->usedToday($channel) <= $this->scheduler->dailyCap($channel)) {
                return false;
            }

            // Recover delayed workers without consuming another day's reserved capacity.
            $slot = $this->scheduler->nextSlot($channel, $draft->lead->horario_funcionamento, $draft->id, ApproachProfile::avoidWindows($draft->lead));
            $draft->update(['scheduled_for' => $slot]);
            SendOutreachDraftJob::dispatch($draft->id)->delay($slot)->afterCommit();

            return true;
        });
    }

    /**
     * Sends an approved draft at its slot (SendOutreachDraftJob). The checks run again: the lead
     * may have opted out or the session closed since approval.
     *
     * @throws OutreachException
     */
    public function send(OutreachDraft $draft): Message
    {
        return Cache::lock("outreach:send:{$draft->id}", 180)->block(5, function () use ($draft) {
            return $this->sendLocked($draft->fresh());
        });
    }

    private function sendLocked(OutreachDraft $draft): Message
    {
        $this->assertStatus($draft, 'approved');

        // A send that definitely failed may be tried again: its message stays in the chat, unlinked (the column is unique).
        Message::where('outreach_draft_id', $draft->id)->where('status', 'failed')->update(['outreach_draft_id' => null]);
        if (Message::where('outreach_draft_id', $draft->id)->exists()) {
            throw new OutreachException('delivery_unknown');
        }

        $lead = $draft->lead;
        $this->assertReachableByApi($lead, (bool) $draft->manual);
        $this->assertStillWanted($draft);
        // Two drafts to one number may both have been approved: only the first leaves.
        $this->assertNumberNotReached($draft, ['sent']);
        $this->assertSameRecipient($draft);
        $channel = $this->channelFor($draft);
        $template = $this->templateFor($draft, $channel);
        $text = $template ? $template['template']->render($template['variables']) : $draft->texto_final;

        $conversation = Conversation::firstOrCreate(
            ['empresa_id' => $draft->empresa_id, 'channel_scope_id' => $channel->agent_id ? $channel->id : 0,
                'telefone_e164' => $lead->telefone_e164],
            [
                'telefone'            => $lead->telefone,
                'lead_id'             => $lead->id,
                'nome_contato'        => $lead->nome,
                'status'              => 'active',
                'whatsapp_channel_id' => $channel->id,
            ]
        );

        $conversation->fill([
            'whatsapp_channel_id' => $channel->id,
            'lead_id'             => $conversation->lead_id ?? $lead->id,
            'last_message'        => $text,
            'last_message_at'     => now(),
            'status'              => 'active',
        ])->save();

        $message = Message::create([
            'outreach_draft_id' => $draft->id,
            'automation_purpose' => 'prospecting',
            'conversation_id'   => $conversation->id,
            'sender'            => 'user',
            'message'           => $text,
            'type'              => 'text',
            'status'            => 'sending',
            'ai_generated'      => true,
            'content_sid'       => $template['template']->content_sid ?? null,
            'content_variables' => $template['variables'] ?? null,
        ]);

        $this->approachReferred($draft);
        $draft->update(['status' => 'sent', 'sent_at' => now(), 'whatsapp_channel_id' => $channel->id]);
        $this->recordAttempt($draft, 'api', $text, $channel, $template['template'] ?? null);
        $this->cadence->onSent($draft);

        // Last: on a sync queue a send that gives up must find the draft already recorded as sent.
        SendWhatsAppMessageJob::dispatch($message, $draft->id);

        return $message;
    }

    /**
     * An approved message may wait days for its slot: not for a lead discarded meanwhile, or to a
     * number that wrote to us after the approval.
     *
     * @throws OutreachException
     */
    private function assertStillWanted(OutreachDraft $draft): void
    {
        $wroteSince = $this->conversationOf($draft)?->last_inbound_at?->gt($draft->updated_at);

        if ($draft->lead->status === 'descartado' || $wroteSince || $this->writtenByHand($draft)) {
            throw new OutreachException('lead_moved');
        }
    }

    /** Someone wrote to this number from the phone after the draft: the cold introduction is moot. */
    private function writtenByHand(OutreachDraft $draft): bool
    {
        return $draft->etapa === 0 && !$draft->indicacao && $draft->lead->telefone_e164
            && Message::where('origem', Message::ORIGEM_CELULAR)->where('created_at', '>=', $draft->created_at)
                ->whereHas('conversation', fn ($q) => $q->where('empresa_id', $draft->empresa_id)
                    ->where('telefone_e164', $draft->lead->telefone_e164))
                ->exists();
    }

    /**
     * The user sent the draft from their own WhatsApp through the wa.me link.
     *
     * @throws OutreachException
     */
    public function markAssisted(OutreachDraft $draft, string $texto): OutreachAttempt
    {
        $this->assertStatus($draft, 'draft');
        if (trim($texto) === '') {
            throw new OutreachException('empty_message');
        }
        $this->assertAssisted($draft);

        $draft->update(['texto_final' => trim($texto), 'status' => 'sent', 'sent_at' => now(), 'manual' => true]);

        $draft->lead->markApproached();
        $this->approachReferred($draft);

        $attempt = $this->recordAttempt($draft, 'assisted', $draft->texto_final);
        $this->cadence->onSent($draft);

        return $attempt;
    }

    /** Why the draft can't go from the user's own WhatsApp either (message key), or null. */
    public function assistedBlock(OutreachDraft $draft): ?string
    {
        try {
            $this->assertAssisted($draft);
        } catch (OutreachException $e) {
            return $e->messageKey();
        }

        return null;
    }

    /** @throws OutreachException */
    private function assertAssisted(OutreachDraft $draft): void
    {
        $this->assertReachable($draft->lead, manual: true);
        app(ContactEligibility::class)->assert($draft->lead, manual: true);
        $this->assertNumberNotReached($draft);
    }

    /** @throws OutreachException a follow-up whose conversation was with another number */
    private function assertSameRecipient(OutreachDraft $draft): void
    {
        if ($draft->isFollowUp() && !$this->cadence->sameRecipient($draft->lead)) {
            throw new OutreachException('recipient_mismatch');
        }
    }

    /**
     * One number gets one first message, also when the draft was queued before another lead with that
     * number got its own (a failed one tried again).
     *
     * @throws OutreachException
     */
    private function assertNumberNotReached(OutreachDraft $draft, array $statuses = ['approved', 'sent']): void
    {
        if ($draft->isFollowUp() || $draft->indicacao) {
            return;
        }

        $reached = OutreachDraft::where('empresa_id', $draft->empresa_id)
            ->where('lead_id', '!=', $draft->lead_id)
            ->where('etapa', 0)
            ->whereIn('status', $statuses)
            ->whereHas('lead', fn ($q) => $q->where('telefone_e164', $draft->lead->telefone_e164))
            ->exists();

        if ($reached) {
            throw new OutreachException('duplicate_phone');
        }
    }

    /** Bulk status updates (pause, failed job) skip the model hook that frees the key: free it before it is needed. */
    private function releaseFirstContactKey(int $empresaId, ?string $phone): void
    {
        if ($phone === null) {
            return;
        }

        OutreachDraft::where('primeiro_contato_chave', OutreachDraft::firstContactKey($empresaId, $phone))
            ->whereNotIn('status', OutreachDraft::PENDING)
            ->update(['primeiro_contato_chave' => null]);
    }

    /** Takes the draft out of the queue; an approved one is not sent. A skipped follow-up moves the cadence on. */
    public function skip(OutreachDraft $draft): void
    {
        // Same lock as send(): a message leaving right now is not rewritten as skipped.
        Cache::lock("outreach:send:{$draft->id}", 180)->block(5, function () use ($draft) {
            $draft->refresh();
            if (in_array($draft->status, ['draft', 'approved', 'failed'], true)) {
                $draft->update(['status' => 'skipped']);
                $this->cadence->onSkipped($draft);
            }
        });
    }

    /**
     * The send gave up after the draft was already recorded: nothing reached the lead. The draft goes
     * back to the queue as failed, the attempt leaves the metrics and a first message's cadence ends
     * (sending it again starts it over).
     */
    public function markUndelivered(int $draftId): void
    {
        $draft = OutreachDraft::find($draftId);
        if ($draft?->status !== 'sent') {
            return;
        }

        // Held back because the contact wrote meanwhile: not a failure to try again.
        $answered = Message::where('outreach_draft_id', $draft->id)->where('error_code', 'contact_replied')->exists();
        $attempts = OutreachAttempt::where('outreach_draft_id', $draft->id);
        $repliedAt = $answered ? (clone $attempts)->value('responded_at') : null;
        $attempts->delete();
        if ($repliedAt) {
            // The reply answers what did reach them.
            OutreachAttempt::where('lead_id', $draft->lead_id)->whereNull('responded_at')->latest('id')->first()
                ?->update(['responded_at' => $repliedAt]);
        }
        if (!$draft->isFollowUp()) {
            $this->cadence->stop($draft->lead, 'stopped');
        }
        $draft->update($answered
            ? ['status' => 'skipped', 'erro' => 'lead_moved', 'sent_at' => null]
            : ['status' => 'failed', 'erro' => 'send_failed', 'sent_at' => null]);
    }

    /** A draft the operation pause dropped goes back to review, unless the lead moved on meanwhile. */
    public function restore(OutreachDraft $draft): void
    {
        $lead = $draft->lead;
        if (!$lead || $lead->isOptedOut() || in_array($lead->status, FollowUpCadence::FINAL_STATUSES, true)
            || ($draft->isFollowUp() && $draft->enrollment?->status !== 'active')
            || OutreachDraft::where('lead_id', $draft->lead_id)->where('id', '>', $draft->id)->exists()) {
            return;
        }

        $this->releaseFirstContactKey((int) $draft->empresa_id, $lead->telefone_e164);
        $draft->refresh();
        $rewrite = trim((string) $draft->texto_final) === '';
        try {
            $draft->update(['status' => $rewrite ? 'generating' : 'draft', 'erro' => null, 'scheduled_for' => null]);
        } catch (UniqueConstraintViolationException) {
            return; // Another lead with this number holds the first message now.
        }
        if ($rewrite) {
            GenerateOutreachDraftJob::dispatch($draft->id);
        }
    }

    /** A failed draft goes back: rewritten when generation failed, otherwise to review with its text. */
    public function retry(OutreachDraft $draft, bool $manual = false): void
    {
        if ($draft->status !== 'failed') {
            return;
        }

        $isManual = $manual || (bool) $draft->manual;

        $regenerate = $draft->erro === 'generation_failed' || trim((string) $draft->texto_final) === '';
        $this->releaseFirstContactKey((int) $draft->empresa_id, $draft->lead?->telefone_e164);
        try {
            $draft->update($regenerate
                ? ['status' => 'generating', 'erro' => null, 'manual' => $isManual]
                : ['status' => 'draft', 'erro' => null, 'scheduled_for' => null, 'manual' => $isManual]);
            if ($regenerate) {
                GenerateOutreachDraftJob::dispatch($draft->id);
            }
        } catch (UniqueConstraintViolationException) {
            // Another lead with this number got its first message meanwhile.
            OutreachDraft::whereKey($draft->id)->update(['status' => 'failed', 'erro' => 'duplicate_phone', 'primeiro_contato_chave' => null]);
        }
    }

    /**
     * An inbound message from the number credits the last attempt to reach it, ends the cold cadence
     * and moves the lead to "respondeu". $leadId is the conversation's lead: the answer counts for it
     * even when it comes from a number that is not, or no longer, its primary one.
     */
    public function markReplied(int $empresaId, ?string $e164, ?int $leadId = null): void
    {
        // A hidden number answers for the conversation's lead only: a null number matches none.
        if ($e164 === null && $leadId === null) {
            return;
        }
        $answering = fn ($q) => $q->where(fn ($q) => $e164 === null
            ? $q->where('id', $leadId)
            : $q->where('telefone_e164', $e164)->when($leadId !== null, fn ($q) => $q->orWhere('id', $leadId)));

        OutreachAttempt::where('empresa_id', $empresaId)
            ->whereNull('responded_at')
            ->whereHas('lead', $answering)
            ->latest('id')
            ->first()
            ?->update(['responded_at' => now()]);

        Lead::where('empresa_id', $empresaId)->where($answering)->get()
            ->each(function (Lead $lead) {
                $this->cadence->stop($lead);
                $lead->markReplied();
                $this->cancelColdFirstMessage($lead);
            });
    }

    /** "Ele respondeu": a reply the system can't see, e.g. to a message sent from the user's own WhatsApp. */
    public function registerReply(Lead $lead): void
    {
        $lead->outreachAttempts()->whereNull('responded_at')->latest('id')->first()?->update(['responded_at' => now()]);
        $this->cadence->stop($lead);
        $lead->markReplied();
        $this->cancelColdFirstMessage($lead);
    }

    /** Moves the lead in the funnel (pipeline, lists). Past "abordado" the cold cadence has nothing left to do. */
    public function setStatus(Lead $lead, string $status): void
    {
        $this->funnel->move($lead, $status);

        if (in_array($status, FollowUpCadence::FINAL_STATUSES, true)) {
            $this->cancelColdFirstMessage($lead);
        }
    }

    /**
     * A lead that moved on gets no cold introduction: its first message still in the queue is taken
     * out, approved or not. A message to a referred contact is someone else's first and stays.
     */
    public function cancelColdFirstMessage(Lead $lead): void
    {
        OutreachDraft::where('lead_id', $lead->id)->where('etapa', 0)->where('indicacao', false)
            ->whereIn('status', [...OutreachDraft::PENDING, 'failed'])
            ->get()
            ->each(function (OutreachDraft $draft) {
                try {
                    // Same lock as send(): a message leaving right now is not rewritten as skipped.
                    Cache::lock("outreach:send:{$draft->id}", 180)->block(5, function () use ($draft) {
                        $draft->refresh();
                        if (in_array($draft->status, [...OutreachDraft::PENDING, 'failed'], true)) {
                            $draft->update(['status' => 'skipped', 'erro' => 'lead_moved']);
                        }
                    });
                } catch (LockTimeoutException $e) {
                    report($e);
                }
            });
    }

    /**
     * The contact accepted a day or period for a meeting: the lead moves to "reuniao" with what
     * was said, for someone to confirm the time. Later funnel stages and discarded leads are kept.
     * The owner is e-mailed when the meeting is new or its day changed.
     */
    public function bookMeeting(Lead $lead, string $quando): void
    {
        if (!in_array($lead->status ?? 'novo', ['novo', 'abordado', 'respondeu', 'reuniao'], true)) {
            return;
        }

        $quando = mb_substr($quando, 0, 160);
        // The model repeats the agreed time in later turns: that is the same meeting.
        if ($lead->status === 'reuniao' && mb_strtolower((string) $lead->reuniao_quando) === mb_strtolower($quando)) {
            return;
        }

        $lead->update(['reuniao_quando' => $quando, 'reuniao_combinada_em' => now()]);
        $this->setStatus($lead, 'reuniao');
        $this->tellOwner($lead, ProspectNeedsYou::MEETING);
    }

    /** The bot can't carry this conversation on: the owner is notified by email and WhatsApp (when enabled). */
    public function askForHuman(Conversation $conversation, Lead $lead, ?string $reason = null, string $motivo = 'pedido_humano'): ?\App\Models\HandoffCase
    {
        $conversation->requestHuman();
        $case = app(\App\Services\Handoff\HandoffService::class)->open($conversation, $motivo, $reason, $lead);
        if (Cache::add("prospect_needs_human:{$conversation->id}", true, now()->addHours(self::HUMAN_ALERT_HOURS))) {
            $this->tellOwner($lead, ProspectNeedsYou::HUMAN, $conversation->id);
        }

        if ($empresa = $conversation->empresa ?? $lead->empresa) {
            app(\App\Services\Autopilot\OwnerWhatsAppNotifier::class)->notifyHumanNeeded($empresa, $conversation, $lead, $case ? trim("{$case->protocolo} {$reason}") : $reason);
        }

        return $case;
    }

    private function tellOwner(Lead $lead, string $motivo, ?int $conversationId = null): void
    {
        $empresa = $lead->empresa;
        $empresa?->user?->notify((new ProspectNeedsYou($lead, $motivo, conversationId: $conversationId))->locale($empresa->locale ?: 'pt_BR'));
    }

    /**
     * How "send through the API" would go out right now, for the review card:
     * mode free (no session window on this channel), session (free text inside the 24h window),
     * template (with the text the lead will read) or blocked (with why).
     *
     * @return array{mode: string, reason?: string, template?: string, preview?: string}
     */
    public function deliveryPlan(OutreachDraft $draft, bool $manual = false): array
    {
        try {
            $this->assertReachableByApi($draft->lead, $manual || (bool) $draft->manual);
            $this->assertNumberNotReached($draft);
            $channel = $this->channelFor($draft, claim: false);
            $this->assertLinked($channel);
            $template = $this->templateFor($draft, $channel);
        } catch (OutreachException $e) {
            return ['mode' => 'blocked', 'reason' => $e->messageKey()];
        }

        return $template === null
            ? ['mode' => $channel->hasSessionWindow() ? 'session' : 'free']
            : ['mode' => 'template', 'template' => $template['template']->nome, 'preview' => $template['template']->render($template['variables'])];
    }

    /** Use the delivery channel when available; assisted drafts can exist without a channel. */
    private function writingChannel(OutreachDraft $draft): ?WhatsAppChannel
    {
        try {
            return $this->channelFor($draft);
        } catch (OutreachException) {
            return $draft->whatsappChannel;
        }
    }

    /**
     * The lead's responsible commercial number (LeadAssignmentService), the only one that writes to
     * it. A lead without one gets the number the contact already talks to, else the draft's, else a
     * balanced allocation across the commercial numbers, and that one becomes responsible ($claim).
     * The official number never prospects, and a responsible number that is down or paused delays
     * the draft: another number would not help that contact.
     *
     * @throws OutreachException
     */
    private function channelFor(OutreachDraft $draft, bool $claim = true): WhatsAppChannel
    {
        $assignments = app(LeadAssignmentService::class);
        $lead = $draft->lead;

        if ($responsible = $assignments->current($lead)) {
            return $this->usableForProspecting($responsible);
        }

        foreach ([$this->conversationOf($draft)?->whatsappChannel, $draft->whatsappChannel] as $channel) {
            if ($channel && (int) $channel->empresa_id === (int) $draft->empresa_id && $channel->canSend()) {
                $this->usableForProspecting($channel);

                return $claim ? $this->usableForProspecting($assignments->claim($lead, $channel)) : $channel;
            }
        }

        // Prefer a free day, then balance pending and reserved work by each number's daily capacity.
        $channels = $draft->empresa->whatsappChannels()->prospecting()->orderBy('id')->get();
        $available = $channels->reject(fn (WhatsAppChannel $channel) =>
            $channel->isUnlinked() || $channel->isProspectingPaused()
        );
        $channel = $available->sortBy(function (WhatsAppChannel $channel) use ($draft) {
            $slot = $this->scheduler->nextSlot($channel, $draft->lead->horario_funcionamento, avoidWindows: ApproachProfile::avoidWindows($draft->lead));
            $pending = OutreachDraft::where('whatsapp_channel_id', $channel->id)
                ->whereIn('status', ['generating', 'draft'])->count();

            return [
                $slot->setTimezone($draft->empresa->timezone ?: config('app.timezone'))->toDateString(),
                ($this->scheduler->usedToday($channel) + $pending) / max(1, $channel->limite_diario_prospeccao),
                $slot->getTimestamp(),
                $channel->id,
            ];
        })->first();

        if ($channel) {
            return $claim ? $this->usableForProspecting($assignments->claim($lead, $channel)) : $channel;
        }
        if ($channels->isNotEmpty() && $channels->every->isUnlinked()) {
            throw new OutreachException('channel_disconnected');
        }
        if ($channels->contains(fn ($channel) => $channel->isProspectingPaused())) {
            throw new OutreachException('channel_paused');
        }

        throw new OutreachException('no_channel');
    }

    /** @throws OutreachException */
    private function usableForProspecting(WhatsAppChannel $channel): WhatsAppChannel
    {
        if (!$channel->isCommercial()) {
            throw new OutreachException('official_channel');
        }
        if (!$channel->canSend()) {
            throw new OutreachException('channel_unavailable');
        }
        if ($channel->isProspectingPaused()) {
            throw new OutreachException('channel_paused');
        }
        $this->assertLinked($channel);

        return $channel;
    }

    /**
     * Null when free text goes: always on a linked device, inside the 24h session on the official
     * API. Outside it, the first approved template of the empresa whose variables this lead and
     * message fill.
     *
     * @return array{template: WhatsAppTemplate, variables: array<string, string>}|null
     * @throws OutreachException
     */
    private function templateFor(OutreachDraft $draft, WhatsAppChannel $channel): ?array
    {
        if (!$channel->hasSessionWindow() || $this->conversationOf($draft, $channel)?->isSessionOpen()) {
            return null;
        }

        $templates = $draft->empresa->whatsappTemplates()->usable()->orderBy('id')->get();
        if ($templates->isEmpty()) {
            throw new OutreachException('session_closed');
        }

        return WhatsAppTemplate::firstFilled($templates, $draft->lead, (string) $draft->texto_final)
            ?? throw new OutreachException('template_incomplete');
    }

    private function conversationOf(OutreachDraft $draft, ?WhatsAppChannel $channel = null): ?Conversation
    {
        return Conversation::forAutomation()->where('empresa_id', $draft->empresa_id)
            ->where('telefone_e164', $draft->lead->telefone_e164)
            ->when($channel, fn ($query) => $query->where('whatsapp_channel_id', $channel->id))
            ->latest('last_message_at')->first();
    }

    /**
     * The team's reply only passed the owner's contact on: the person it pointed to is approached
     * now, with a cold cadence of their own (FollowUpCadence stops at "respondeu").
     */
    private function approachReferred(OutreachDraft $draft): void
    {
        if ($draft->indicacao && $draft->lead->status === 'respondeu') {
            $draft->lead->update(['status' => 'abordado']);
        }
    }

    /** @throws OutreachException */
    private function assertStatus(OutreachDraft $draft, string $status): void
    {
        if ($draft->status !== $status) {
            throw new OutreachException('not_pending');
        }
    }

    /** The channel and template only for API sends: the A/B by template and the channel's health read them. */
    private function recordAttempt(OutreachDraft $draft, string $canal, string $mensagem, ?WhatsAppChannel $channel = null, ?WhatsAppTemplate $template = null): OutreachAttempt
    {
        return OutreachAttempt::create([
            'empresa_id'           => $draft->empresa_id,
            'lead_id'              => $draft->lead_id,
            'telefone_e164'        => $draft->lead?->telefone_e164,
            'outreach_draft_id'    => $draft->id,
            'canal'                => $canal,
            'whatsapp_channel_id'  => $channel?->id,
            'whatsapp_template_id' => $template?->id,
            'mensagem'             => $mensagem,
            'variante'             => $draft->variante_escolhida,
            'etapa'                => $draft->etapa,
            'segmento'             => AngleExperiment::segmentOf($draft->lead),
            // What the approach rested on (consent or legitimate interest), for the record.
            'base_legal'           => app(ContactPermissionService::class)->prospectingBasis($draft->empresa_id, $draft->lead?->telefone_e164),
        ]);
    }

    /** @return array<string, mixed>|null the draft fields, or null when no message passed review */
    private function writeFirst(OutreachDraft $draft): ?array
    {
        $autoSelect = (bool) $draft->empresa->prospeccao_envio_automatico;
        $angleHint = $autoSelect ? $this->experiment->performanceHint($draft->empresa_id) : null;
        $written = $this->writer->firstMessage($draft->lead, $this->writingChannel($draft), autoSelect: $autoSelect, angleHint: $angleHint);
        if ($written === null) {
            return null;
        }

        $angulo = count($written['variantes']) === 1
            ? $written['variantes'][0]['angulo']
            : $this->experiment->suggest($draft->empresa_id, array_column($written['variantes'], 'angulo'), !empty($draft->lead->ai_insights['gancho']),
                AngleExperiment::segmentOf($draft->lead));

        return [
            'variantes'          => $written['variantes'],
            'variante_escolhida' => $angulo,
            'texto_final'        => collect($written['variantes'])->firstWhere('angulo', $angulo)['mensagem'],
            'dor_hipotese'       => $written['dor_hipotese'],
        ];
    }

    /** @return array<string, mixed>|null */
    private function writeFollowUp(OutreachDraft $draft): ?array
    {
        $objetivo = $this->cadence->goalOf($draft);
        // Since the last first message: a contact reached through a referral never saw what went to the company.
        $since = $draft->lead->outreachAttempts()->where('etapa', 0)->max('id') ?? 0;
        $historico = $draft->lead->outreachAttempts()->where('id', '>=', $since)->orderBy('id')->pluck('mensagem')->all();
        $dorHipotese = $this->firstMessageSent($draft->lead_id)?->dor_hipotese;

        $text = $this->writer->followUp($draft->lead, $objetivo, $historico, $dorHipotese, $this->writingChannel($draft));
        if ($text === null) {
            return null;
        }

        return [
            'variantes'          => [['angulo' => $objetivo, 'mensagem' => $text, 'gancho_usado' => null]],
            'variante_escolhida' => $objetivo,
            'texto_final'        => $text,
            'dor_hipotese'       => $dorHipotese,
        ];
    }

    /** @return array<string, mixed>|null */
    private function writeReferral(OutreachDraft $draft): ?array
    {
        // The pain found for the company holds for the person its team pointed to.
        $dorHipotese = $this->firstMessageSent($draft->lead_id)?->dor_hipotese;

        $text = $this->writer->referralMessage($draft->lead, $dorHipotese, $this->writingChannel($draft));
        if ($text === null) {
            return null;
        }

        // Not an A/B angle (AngleExperiment counts only AIService::ANGULOS).
        return [
            'variantes'          => [['angulo' => self::REFERRAL_ANGLE, 'mensagem' => $text, 'gancho_usado' => null]],
            'variante_escolhida' => self::REFERRAL_ANGLE,
            'texto_final'        => $text,
            'dor_hipotese'       => $dorHipotese,
        ];
    }

    private function firstMessageSent(int $leadId): ?OutreachDraft
    {
        return OutreachDraft::where('lead_id', $leadId)->where('etapa', 0)->where('status', 'sent')->latest('id')->first();
    }
}
