<?php

namespace App\Services\Prospecting;

use App\Models\Conversation;
use App\Models\Lead;
use App\Models\LeadMilestone;
use App\Models\Meeting;
use App\Models\Message;
use App\Models\OpportunityTask;
use App\Models\OutreachDraft;
use App\Models\ScheduledCallback;
use App\Models\SequenceEnrollment;
use App\Services\Operations\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Where a prospect is on the way to a meeting (`leads.jornada_estado`). The state is read from what
 * happened (messages, drafts, meetings, callbacks, takeovers), never typed by hand, so it can't
 * drift from the facts; `sync()` stores it with the reason and the next action, and records each
 * new state once in `lead_milestones` (`j:<estado>`) and every move in `audit_logs`.
 * The funnel `status` stays the user-facing column; this one is for the operation.
 */
class LeadJourney
{
    /** On the way, in order. */
    public const STATES = [
        'pesquisado', 'aguardando_permissao', 'elegivel', 'atribuido', 'contato_iniciado',
        'respondendo', 'qualificado', 'escolhendo_horario', 'agendado',
    ];

    /** Off the way: waiting for something or someone, or finished. */
    public const EXITS = [
        'retorno_programado', 'sem_interesse', 'sem_resposta', 'numero_incorreto',
        'aguardando_humano', 'opt_out', 'falha_tecnica', 'convertido',
    ];

    /**
     * States that facts alone don't leave: an opt-out is only lifted by a person (`reopen()`), and a
     * customer stays one unless they opt out.
     */
    private const LOCKED = [
        'opt_out'    => [],
        'convertido' => ['opt_out'],
    ];

    /** Only prospects have a journey: catalog leads keep their own flow. */
    private const SOURCES = ['internet', 'manual'];

    /** @var array<int, true> leads waiting for the end of the transaction */
    private array $pending = [];

    public function __construct(
        private readonly ContactEligibility $eligibility,
        private readonly OpportunityFollowUp $followUp,
    ) {}

    /** Something about the lead changed: its journey is re-read once the transaction commits. */
    public function touch(?int $leadId): void
    {
        if (!$leadId || isset($this->pending[$leadId])) {
            return;
        }
        $this->pending[$leadId] = true;

        DB::afterCommit(function () use ($leadId) {
            unset($this->pending[$leadId]);
            try {
                if ($lead = Lead::find($leadId)) {
                    $this->sync($lead);
                }
            } catch (\Throwable $e) {
                // The journey is a reading of the facts: failing to store it must never undo them.
                Log::warning('Lead journey not updated', ['lead_id' => $leadId, 'error' => $e->getMessage()]);
            }
        });
    }

    /**
     * Stores the lead's current state, reason and next action. Returns the state, or null for a
     * lead without a journey.
     */
    public function sync(Lead $lead): ?string
    {
        if (!in_array($lead->source, self::SOURCES, true)) {
            return null;
        }

        [$estado, $motivo] = $this->derive($lead);
        $atual = $lead->jornada_estado;

        if ($atual !== null && $atual !== $estado && !$this->allowed($atual, $estado)) {
            $estado = $atual;
            $motivo = $lead->jornada_motivo;
        }

        $next = $this->followUp->next($lead);
        $changes = [
            'jornada_estado' => $estado,
            'jornada_motivo' => $motivo !== null ? mb_substr($motivo, 0, 60) : null,
            'proxima_acao' => $next['kind'],
            'proxima_acao_em' => $next['due_at'],
        ];
        if ($estado !== $atual) {
            $changes['jornada_desde'] = now();
        }

        $dirty = $estado !== $atual || $changes['jornada_motivo'] !== $lead->jornada_motivo
            || $changes['proxima_acao'] !== $lead->proxima_acao
            || $changes['proxima_acao_em']?->toDateTimeString() !== $lead->proxima_acao_em?->toDateTimeString();
        if (!$dirty) {
            return $estado;
        }

        // A plain update: the lead's observers would read the journey again.
        Lead::whereKey($lead->id)->update($changes);
        $lead->forceFill($changes)->syncOriginal();

        if ($estado !== $atual) {
            LeadMilestone::record($lead, 'j:' . $estado);
            app(AuditLogger::class)->record('journey.transition', empresa: $lead->empresa, targetType: 'lead', targetId: $lead->id,
                context: ['de' => $atual, 'para' => $estado, 'motivo' => $changes['jornada_motivo']]);
        }

        return $estado;
    }

    /** A person lifts an opt-out or a closed journey: the facts decide again from here. */
    public function reopen(Lead $lead, ?int $actorId = null): ?string
    {
        $antes = $lead->jornada_estado;
        Lead::whereKey($lead->id)->update(['jornada_estado' => null, 'jornada_motivo' => null]);
        $lead->forceFill(['jornada_estado' => null, 'jornada_motivo' => null])->syncOriginal();
        app(AuditLogger::class)->record('journey.reopened', actor: $actorId ? \App\Models\User::find($actorId) : null,
            empresa: $lead->empresa, targetType: 'lead', targetId: $lead->id, context: ['de' => $antes]);

        return $this->sync($lead);
    }

    public function allowed(?string $from, string $to): bool
    {
        if ($from === null || $from === $to) {
            return true;
        }

        return !array_key_exists($from, self::LOCKED) || in_array($to, self::LOCKED[$from], true);
    }

    /**
     * The state the facts point to, with a short reason (a code, not prose).
     *
     * @return array{0: string, 1: ?string}
     */
    public function derive(Lead $lead): array
    {
        if ($lead->isOptedOut()) {
            return ['opt_out', 'opt_out'];
        }
        if ($lead->status === 'convertido') {
            return ['convertido', 'status'];
        }
        if ($lead->status === 'descartado') {
            return ['sem_interesse', 'descartado'];
        }

        $conversation = $this->conversation($lead);
        if ($conversation?->status === 'blocked') {
            return ['opt_out', 'conversa_bloqueada'];
        }

        $upcoming = $lead->meetings()->where('status', Meeting::SCHEDULED)->where('ends_at', '>', now())->exists();
        if ($upcoming) {
            return ['agendado', 'reuniao_marcada'];
        }
        if ($conversation && !in_array($conversation->automation_mode, ['bot', null], true)) {
            return ['aguardando_humano', $conversation->automation_mode];
        }
        if (ScheduledCallback::where('empresa_id', $lead->empresa_id)->where('lead_id', $lead->id)
            ->whereIn('status', ScheduledCallback::ACTIVE)->exists()) {
            return ['retorno_programado', 'retorno_combinado'];
        }

        $draft = $lead->outreachDrafts()->latest('id')->first();
        if ($draft && $draft->status === 'failed') {
            return ['falha_tecnica', $draft->erro ?: 'envio_falhou'];
        }
        if ($this->deliveryUnknown($conversation)) {
            return ['falha_tecnica', 'delivery_unknown'];
        }

        if (in_array($lead->status, ['respondeu', 'reuniao', 'proposta'], true)) {
            if ($conversation?->etapa_bot === 'convite' && $lead->empresa?->agenda_ativa) {
                return ['escolhendo_horario', 'horarios_oferecidos'];
            }
            if ($this->unansweredFollowUp($lead, $conversation)) {
                return ['sem_resposta', 'retomada_sem_resposta'];
            }
            if (in_array($lead->status, ['reuniao', 'proposta'], true)
                || $lead->milestones()->where('stage', 'interesse')->exists()) {
                return ['qualificado', $lead->status];
            }

            return ['respondendo', 'respondeu'];
        }

        if ($lead->status === 'abordado') {
            $ended = SequenceEnrollment::where('lead_id', $lead->id)->where('status', 'completed')
                ->whereHas('sequence', fn ($q) => $q->where('trigger', FollowUpCadence::TRIGGER))->exists();

            return $ended ? ['sem_resposta', 'cadencia_encerrada'] : ['contato_iniciado', 'primeira_mensagem'];
        }

        $reason = $this->eligibility->reason($lead, $conversation);

        return match (true) {
            $reason === null && $lead->canal_responsavel_id !== null => ['atribuido', 'canal_responsavel'],
            $reason === null => ['elegivel', null],
            $reason === 'permission_required' => ['aguardando_permissao', $reason],
            $reason === 'invalid_phone' => ['numero_incorreto', $reason],
            default => ['pesquisado', $reason],
        };
    }

    private function conversation(Lead $lead): ?Conversation
    {
        return Conversation::where('empresa_id', $lead->empresa_id)
            ->where(fn ($q) => $q->where('lead_id', $lead->id)
                ->when($lead->telefone_e164, fn ($q) => $q->orWhere('telefone_e164', $lead->telefone_e164)))
            ->orderByDesc('last_message_at')->orderByDesc('id')->first();
    }

    /** Our last message may or may not have arrived, and nobody has looked at it yet. */
    private function deliveryUnknown(?Conversation $conversation): bool
    {
        if (!$conversation) {
            return false;
        }
        $last = $conversation->messages()->where('sender', 'user')->latest('id')->first();

        return $last?->status === 'unknown';
    }

    /** The bot already took the conversation up once and the contact still said nothing. */
    private function unansweredFollowUp(Lead $lead, ?Conversation $conversation): bool
    {
        $done = OpportunityTask::where('empresa_id', $lead->empresa_id)->where('lead_id', $lead->id)
            ->where('dono', OpportunityTask::DONO_BOT)->where('status', 'done')->latest('completed_at')->first();
        if (!$done?->completed_at) {
            return false;
        }

        // Given the usual time to answer before calling it silence.
        if ($done->completed_at->gt(now()->subHours((int) config('prospecting.human_response_hours')))) {
            return false;
        }

        return !$conversation?->last_inbound_at || $conversation->last_inbound_at->lt($done->completed_at);
    }
}
