<?php

namespace App\Services\Prospecting;

use App\Models\VeddiCliente;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Message;
use App\Models\OpportunityTask;
use App\Services\Costs\UsageMeter;
use App\Services\LeadMessenger;
use App\Services\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Runs the next actions that belong to the bot (journey:run): one take-up of a conversation the
 * contact left quiet, for an interested lead or a proposal. Each task is revalidated right before
 * it runs (new reply, permission, channel, takeover, hours) under the same per-lead lock the bot's
 * replies use, so a take-up never crosses an answer. What can't run goes back to a person.
 */
class NextActionRunner
{
    public const KINDS = ['qualify_interest', 'proposal_follow_up'];

    public const MAX_ATTEMPTS = 3;

    private const RETRY_MINUTES = 30;

    /** Taking a conversation up only at a decent hour in the empresa's timezone. */
    private const SEND_BETWEEN = [9, 19];

    /** Reasons that will not pass by waiting: the task goes to a person. */
    private const FOR_A_PERSON = [
        'permission_required', 'opted_out', 'human_takeover', 'identity_ambiguous', 'recipient_mismatch',
        'invalid_phone', 'official_channel', 'no_template', 'contact_stale',
    ];

    public function __construct(
        private readonly ContactEligibility $eligibility,
        private readonly LeadMessenger $messenger,
        private readonly TenantContext $tenants,
    ) {}

    /** @return int take-ups queued */
    public function runDue(): int
    {
        $sent = 0;
        OpportunityTask::where('dono', OpportunityTask::DONO_BOT)->where('status', 'open')
            ->whereIn('kind', self::KINDS)->where('due_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('bloqueado_ate')->orWhere('bloqueado_ate', '<=', now()))
            ->orderBy('due_at')->chunkById(100, function ($tasks) use (&$sent) {
                foreach ($tasks as $task) {
                    $sent += $this->run($task->id) === 'sent' ? 1 : 0;
                }
            });

        return $sent;
    }

    /** Runs one task; returns what happened (sent, cancelled:<why>, waiting:<why>, human:<why>, skipped). */
    public function run(int $taskId): string
    {
        $task = OpportunityTask::find($taskId);
        $empresa = $task ? Empresa::find($task->empresa_id) : null;
        if (!$task || !$empresa) {
            return 'skipped';
        }

        return $this->tenants->runAs($empresa, function () use ($task, $empresa) {
            $lock = Cache::lock($this->tenants->cacheKey("auto_respond:lead:{$task->lead_id}"), 120);
            if (!$lock->get()) {
                return 'skipped';
            }
            try {
                return DB::transaction(fn () => $this->runLocked($task->id, $empresa));
            } finally {
                $lock->release();
            }
        });
    }

    private function runLocked(int $taskId, Empresa $empresa): string
    {
        $task = OpportunityTask::whereKey($taskId)->lockForUpdate()->first();
        if (!$task || $task->status !== 'open' || $task->dono !== OpportunityTask::DONO_BOT || $task->due_at->isFuture()) {
            return 'skipped';
        }
        $lead = $task->lead;
        $conversation = Conversation::where('empresa_id', $empresa->id)->find($task->payload['conversation_id'] ?? 0);
        if (!$lead || !$conversation) {
            return $this->cancel($task, 'missing');
        }

        if (VeddiCliente::registered($lead) || in_array($conversation->etapa_bot, ['cadastro', 'encerrada', 'automatica', 'retorno'], true)) {
            return $this->cancel($task, 'new_reply');
        }

        // The contact wrote after the task was planned: the bot answers that instead.
        $planned = $task->payload['last_inbound_at'] ?? null;
        if ($conversation->last_inbound_at?->toIso8601String() !== $planned) {
            return $this->cancel($task, 'new_reply');
        }
        if ($conversation->messages()->latest('id')->value('sender') !== 'user') {
            return $this->cancel($task, 'new_reply');
        }
        if (!$empresa->bot_ativo) {
            return $this->toPerson($task, 'bot_disabled');
        }
        // Turned on after the task was planned: a playbook's only take-ups are its cadence.
        if (ProspectingPlaybook::forConversation($conversation)) {
            return $this->toPerson($task, 'playbook');
        }
        $channel = $conversation->whatsappChannel;
        if ($channel?->isOfficial()) {
            return $this->toPerson($task, 'official_channel');
        }
        if (!$channel || !$channel->canSend() || $channel->isUnlinked()) {
            return $this->wait($task, 'channel_unavailable');
        }

        $reason = $this->eligibility->reason($lead, $conversation);
        if ($reason !== null) {
            return in_array($reason, self::FOR_A_PERSON, true) ? $this->toPerson($task, $reason) : $this->wait($task, $reason);
        }
        if ($next = $this->nextWindow($empresa)) {
            $task->update(['bloqueado_ate' => $next]);

            return 'waiting:outside_hours';
        }

        $text = $this->text($lead, $conversation) ?? __('callbacks.follow_up', [], $empresa->locale ?: 'pt_BR');
        $outcome = $this->messenger->send($lead, $text, conversation: $conversation, purpose: 'journey_follow_up',
            beforeDispatch: function (Message $message) use ($task) {
                $task->update(['payload' => [...($task->payload ?? []), 'message_id' => $message->id]]);
            });

        if (in_array($outcome, [LeadMessenger::SENT, LeadMessenger::TEMPLATE], true)) {
            $task->update(['status' => 'done', 'completed_at' => now(), 'resolution' => 'bot:' . $outcome, 'versao' => $task->versao + 1]);

            return 'sent';
        }

        return in_array($outcome, self::FOR_A_PERSON, true) ? $this->toPerson($task, $outcome) : $this->wait($task, $outcome);
    }

    /** Written from the lead's history when the AI is on; null falls back to the fixed text. */
    private function text($lead, Conversation $conversation): ?string
    {
        if (!config('prospecting.memoria_ia')) {
            return null;
        }
        try {
            return app(UsageMeter::class)->within(
                ['empresa_id' => $lead->empresa_id, 'lead_id' => $lead->id, 'origem' => 'conversa'],
                fn () => app(OutreachWriter::class)->callbackMessage($lead, false, $conversation->whatsappChannel),
            );
        } catch (\Throwable $e) {
            Log::warning('Journey follow-up not written', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** The start of the next sending window, or null when it is open now. */
    private function nextWindow(Empresa $empresa): ?CarbonImmutable
    {
        $tz = $empresa->timezone ?: config('app.timezone');
        $now = CarbonImmutable::now($tz);
        $start = (string) ($empresa->bot_horario_inicio ?: sprintf('%02d:00:00', self::SEND_BETWEEN[0]));
        $end = (string) ($empresa->bot_horario_fim ?: sprintf('%02d:00:00', self::SEND_BETWEEN[1]));
        $time = $now->format('H:i:s');
        if ($time >= $start && $time < $end && !$now->isSunday()) {
            return null;
        }
        $next = $now->setTimeFromTimeString($start);
        if ($time >= $start) {
            $next = $next->addDay();
        }
        while ($next->isSunday()) {
            $next = $next->addDay();
        }

        return $next->setTimezone(config('app.timezone'));
    }

    private function cancel(OpportunityTask $task, string $why): string
    {
        $task->update(['status' => 'cancelled', 'completed_at' => now(), 'resolution' => $why]);

        return 'cancelled:' . $why;
    }

    /** Transient: retried later, and after MAX_ATTEMPTS handed to a person. */
    private function wait(OpportunityTask $task, string $why): string
    {
        $attempts = $task->tentativas + 1;
        if ($attempts >= self::MAX_ATTEMPTS) {
            return $this->toPerson($task, $why, $attempts);
        }
        $task->update(['tentativas' => $attempts, 'bloqueado_ate' => now()->addMinutes(self::RETRY_MINUTES), 'resolution' => $why]);

        return 'waiting:' . $why;
    }

    /** The same task, now a person's, with the reason the bot stopped. */
    private function toPerson(OpportunityTask $task, string $why, ?int $attempts = null): string
    {
        $task->update([
            'dono' => OpportunityTask::DONO_HUMANO, 'resolution' => $why, 'bloqueado_ate' => null,
            'tentativas' => $attempts ?? $task->tentativas, 'versao' => $task->versao + 1,
        ]);

        return 'human:' . $why;
    }
}
