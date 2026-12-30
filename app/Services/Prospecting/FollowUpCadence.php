<?php

namespace App\Services\Prospecting;

use App\Jobs\DraftFollowUpJob;
use App\Jobs\GenerateOutreachDraftJob;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\OutreachAttempt;
use App\Models\OutreachDraft;
use App\Models\Sequence;
use App\Models\SequenceEnrollment;
use Illuminate\Support\Facades\Log;

/**
 * The cold cadence after the first message: D2 value, D5 another angle, D10 goodbye (off unless
 * config('prospecting.cadence') turns it on), each counted
 * from when the previous message actually went out. A due step becomes a draft in the review queue
 * like any prospect message (nothing goes out unreviewed). Any reply, opt-out or a lead marked
 * interested, converted or discarded ends it.
 *
 * With a ProspectingPlaybook the D10 goodbye is on, days count from the first message (D2, D5,
 * D10, at least a day apart) and a number gets one sequence only.
 */
class FollowUpCadence
{
    public const TRIGGER = 'prospecting';

    /** ordem => goal and wait after the previous message. */
    public const STEPS = [
        1 => ['objetivo' => 'valor', 'delay_hours' => 48, 'mensagem' => 'D2: valor (um insight curto ou um caso real, sem cobrar resposta)'],
        2 => ['objetivo' => 'novo_angulo', 'delay_hours' => 72, 'mensagem' => 'D5: outra pergunta, por um ângulo diferente'],
        3 => ['objetivo' => 'encerramento', 'delay_hours' => 120, 'mensagem' => 'D10: dica prática sem cobrar resposta'],
    ];

    /** Lead statuses that end the cadence: the conversation moved on, or the user gave up on the lead. */
    public const FINAL_STATUSES = ['respondeu', 'reuniao', 'proposta', 'convertido', 'descartado'];

    /** A playbook's follow-up pushed late by review still leaves this long after the previous one. */
    private const PLAYBOOK_MIN_GAP_HOURS = 24;

    /** The empresa's "Prospecção fria" sequence, created with the default steps the first time. */
    public function sequenceFor(Empresa $empresa): Sequence
    {
        $sequence = Sequence::firstOrCreate(
            ['empresa_id' => $empresa->id, 'trigger' => self::TRIGGER],
            ['nome' => 'Prospecção fria', 'status' => 'active'],
        );

        if ($sequence->wasRecentlyCreated) {
            foreach (self::STEPS as $ordem => $step) {
                $sequence->steps()->create(['ordem' => $ordem, 'tipo' => 'ai', ...$step]);
            }
        }

        return $sequence;
    }

    /** A prospect message went out (API or the user's own WhatsApp): the next step is scheduled from now. */
    public function onSent(OutreachDraft $draft): void
    {
        if ($draft->etapa === 0) {
            $sequence = $this->sequenceFor($draft->empresa);
            if ($sequence->status !== 'active') {
                return;
            }
            // A second first message to someone already approached does not start the sequence over
            // (a referred contact is another person; a send that failed left no attempt).
            if (!$draft->indicacao && ProspectingPlaybook::for($draft->empresa, $draft->whatsappChannel)
                && OutreachAttempt::where('lead_id', $draft->lead_id)->where('etapa', 0)
                    ->where('outreach_draft_id', '!=', $draft->id)->exists()) {
                return;
            }

            $enrollment = SequenceEnrollment::updateOrCreate(
                ['sequence_id' => $sequence->id, 'lead_id' => $draft->lead_id],
                ['current_step' => 0, 'status' => 'active', 'next_send_at' => now()],
            );
        } else {
            $enrollment = $draft->enrollment;
        }

        if ($enrollment?->status === 'active') {
            $this->scheduleAfter($enrollment, $draft->etapa);
        }
    }

    /** The user skipped a follow-up: the cadence moves on to the next step. */
    public function onSkipped(OutreachDraft $draft): void
    {
        if ($draft->isFollowUp() && $draft->enrollment?->status === 'active') {
            $this->scheduleAfter($draft->enrollment, $draft->etapa);
        }
    }

    /**
     * DraftFollowUpJob: the step is due. Puts the follow-up in the review queue, unless the cadence
     * ended or moved on since it was scheduled.
     */
    public function due(SequenceEnrollment $enrollment, int $step): ?OutreachDraft
    {
        if ($enrollment->status !== 'active' || $enrollment->current_step !== $step) {
            return null;
        }
        $lead = $enrollment->lead;
        $playbook = $this->playbookFor($lead);

        // Turned off after it was scheduled: the cadence moves past it.
        if (!self::enabled($step, $playbook)) {
            $this->scheduleAfter($enrollment, $step);

            return null;
        }
        // Scheduled for an earlier run of the cadence (it starts over for a referred contact).
        if ($enrollment->next_send_at?->isFuture()) {
            return null;
        }

        if ($lead->empresa?->operacao_pausada_at) {
            return null;
        }
        if ($lead->isOptedOut()) {
            $enrollment->update(['status' => 'opted_out']);
            return null;
        }
        if (in_array($lead->status, self::FINAL_STATUSES, true)) {
            $enrollment->update(['status' => 'stopped']);
            return null;
        }

        $pending = OutreachDraft::where('lead_id', $lead->id)->whereIn('status', OutreachDraft::PENDING)->exists();
        if ($pending) {
            return null;
        }

        // A follow-up is not a first message: not to a number that never got one, nor after one that never arrived.
        $block = match (true) {
            !$this->sameRecipient($lead) => 'recipient_changed',
            $this->previousNeverArrived($lead) => 'previous_undelivered',
            default => null,
        };
        if ($block) {
            $enrollment->update(['status' => 'stopped']);
            Log::info('Follow-up cadence stopped', ['lead_id' => $lead->id, 'reason' => $block]);

            return null;
        }

        // The job ran again after this step's draft left the queue (failed, skipped).
        if ($playbook && OutreachDraft::where('sequence_enrollment_id', $enrollment->id)->where('etapa', $step)
            ->where('created_at', '>=', $enrollment->next_send_at)->exists()) {
            return null;
        }

        $previous = OutreachDraft::where('lead_id', $lead->id)->where('status', 'sent')->latest('id')->first();

        $draft = OutreachDraft::create([
            'empresa_id'             => $lead->empresa_id,
            'lead_id'                => $lead->id,
            'whatsapp_channel_id'    => $previous?->whatsapp_channel_id,
            'etapa'                  => $step,
            'sequence_enrollment_id' => $enrollment->id,
            'status'                 => 'generating',
        ]);

        GenerateOutreachDraftJob::dispatch($draft->id);

        return $draft;
    }

    /** Whether the number the lead has now is the one written to since the last first message. */
    public function sameRecipient(Lead $lead): bool
    {
        $first = $lead->outreachAttempts()->where('etapa', 0)->max('id') ?? 0;
        $phones = $lead->outreachAttempts()->where('id', '>=', $first)->pluck('telefone_e164');

        // Attempts from before the number was recorded say nothing.
        return $phones->isEmpty()
            || $phones->contains(fn (?string $phone) => $phone === null || $phone === $lead->telefone_e164);
    }

    /**
     * The last API message has no delivery receipt while other messages of the same number got
     * theirs since. With no receipt at all (webhook down) nothing can be told, so the cadence goes on.
     */
    private function previousNeverArrived(Lead $lead): bool
    {
        $last = $lead->outreachAttempts()->latest('id')->first();
        $message = $last?->canal === 'api'
            ? Message::where('outreach_draft_id', $last->outreach_draft_id)->first()
            : null;

        return $message && $message->whatsapp_channel_id
            && !in_array($message->status, ['delivered', 'read'], true)
            && Message::where('whatsapp_channel_id', $message->whatsapp_channel_id)->whereKeyNot($message->id)
                // An inbound message is stored as "delivered": it says nothing about receipts.
                ->where('sender', '!=', 'lead')->whereIn('status', ['delivered', 'read'])->where('updated_at', '>=', $message->created_at)->exists();
    }

    /** Ends the lead's cadence and drops follow-ups still waiting for review. */
    public function stop(Lead $lead, string $status = 'replied'): void
    {
        SequenceEnrollment::where('lead_id', $lead->id)
            ->where('status', 'active')
            ->whereHas('sequence', fn ($q) => $q->where('trigger', self::TRIGGER))
            ->update(['status' => $status]);

        // Failed ones too: "try again" would send a cold follow-up to someone who answered.
        OutreachDraft::where('lead_id', $lead->id)
            ->where('etapa', '>', 0)
            ->whereIn('status', [...OutreachDraft::PENDING, 'failed'])
            ->update(['status' => 'skipped']);
    }

    /** The goal of a follow-up draft's step (valor, novo_angulo, encerramento). */
    public function goalOf(OutreachDraft $draft): string
    {
        $step = $draft->enrollment?->sequence?->steps->firstWhere('ordem', $draft->etapa);

        return $step?->objetivo ?? self::STEPS[$draft->etapa]['objetivo'] ?? 'novo_angulo';
    }

    /**
     * A step is on unless config('prospecting.cadence') turns it off (D10 starts off). A
     * playbook decides its own goodbye (step 3).
     */
    public static function enabled(int $ordem, ?ProspectingPlaybook $playbook = null): bool
    {
        if ($playbook && $ordem === 3) {
            return $playbook->lastGoodbye;
        }

        return (bool) config("prospecting.cadence.{$ordem}.ativo", true);
    }

    /** The playbook of the number the lead was last written from. */
    public function playbookFor(Lead $lead): ?ProspectingPlaybook
    {
        $last = OutreachDraft::where('lead_id', $lead->id)->where('status', 'sent')->latest('id')->first();

        return ProspectingPlaybook::for($lead->empresa, $last?->whatsappChannel);
    }

    private function scheduleAfter(SequenceEnrollment $enrollment, int $doneStep): void
    {
        $playbook = $this->playbookFor($enrollment->lead);
        $next = $enrollment->sequence->steps->sortBy('ordem')
            ->first(fn ($step) => $step->ordem > $doneStep && self::enabled((int) $step->ordem, $playbook));

        if (!$next) {
            $enrollment->update(['status' => 'completed', 'current_step' => $doneStep]);
            return;
        }

        $at = now()->addHours($next->delay_hours);
        $first = $playbook ? OutreachDraft::where('lead_id', $enrollment->lead_id)->where('etapa', 0)
            ->where('status', 'sent')->latest('id')->first()?->sent_at : null;
        if ($first) {
            $planned = $first->copy()->addHours((int) $enrollment->sequence->steps
                ->where('ordem', '<=', $next->ordem)->sum('delay_hours'));
            $floor = now()->addHours(self::PLAYBOOK_MIN_GAP_HOURS);
            $at = $planned->gt($floor) ? $planned : $floor;
        }
        $enrollment->update(['current_step' => $next->ordem, 'next_send_at' => $at]);

        DraftFollowUpJob::dispatch($enrollment->id, $next->ordem)->delay($at);
    }
}
