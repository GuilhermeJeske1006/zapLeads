<?php

namespace App\Services\Prospecting;

use App\Models\Conversation;
use App\Models\VeddiCliente;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Meeting;
use App\Models\OpportunityTask;
use App\Models\OutreachDraft;
use App\Models\ScheduledCallback;
use App\Models\SequenceEnrollment;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** Projects existing automation into one next action, persisting only work that needs a person. */
class OpportunityFollowUp
{
    public function next(Lead $lead): array
    {
        if ($lead->isOptedOut() || in_array($lead->status, ['descartado', 'convertido'], true)) {
            return $this->action('closed', null, 'none', 'lead:'.$lead->id.':closed');
        }
        $manual = OpportunityTask::where('empresa_id', $lead->empresa_id)->where('lead_id', $lead->id)
            ->where('kind', 'manual_follow_up')->where('status', 'open')->orderBy('due_at')->first();
        if ($manual) {
            return $this->action('manual_follow_up', $manual->due_at, 'human', $manual->source_key);
        }
        // Without a phone there is no conversation to match: a null would pick any hidden number's.
        $conversation = $lead->telefone_e164
            ? $lead->empresa->conversations()->where('telefone_e164', $lead->telefone_e164)->first()
            : null;
        if ($conversation && !$conversation->botMayReply()) {
            $kind = $conversation->status === 'blocked' ? 'validate_contact' : 'human_review';

            return $this->action($kind, ($conversation->human_requested_at ?? $conversation->last_inbound_at ?? $conversation->created_at)
                ->copy()->addHours(config('prospecting.human_response_hours')), 'human', 'conversation:'.$conversation->id.':'.$conversation->automation_mode);
        }
        $callback = ScheduledCallback::where('empresa_id', $lead->empresa_id)->where('lead_id', $lead->id)
            ->whereIn('status', ScheduledCallback::ACTIVE)->latest('id')->first();
        if ($callback) {
            $waiting = $callback->status === 'awaiting_details';

            return $this->action($waiting ? 'clarify_callback' : 'callback', $callback->due_at ?? $callback->created_at->copy()
                ->addHours(config('prospecting.human_response_hours')), $waiting ? 'human' : 'bot', 'callback:'.$callback->id);
        }
        $meeting = $lead->meetings()->where('status', Meeting::SCHEDULED)->orderBy('starts_at')->first();
        if ($meeting) {
            $past = $meeting->ends_at->lte(now());

            return $this->action($past ? 'record_meeting_result' : 'meeting', $past
                ? $meeting->ends_at->copy()->addHours(config('prospecting.post_meeting_hours')) : $meeting->starts_at,
                $past ? 'human' : 'bot', 'meeting:'.$meeting->id);
        }
        if (VeddiCliente::registered($lead)) {
            return $this->action('closed', null, 'none', 'lead:'.$lead->id.':registered');
        }
        if ($conversation?->etapa_bot === 'cadastro') {
            $since = $conversation->last_inbound_at ?? $conversation->updated_at;

            return $this->action('check_registration', $since->copy()->addDay(), 'human',
                'registration:'.$conversation->id.':'.$since->timestamp);
        }
        $last = $lead->meetings()->latest('starts_at')->first();
        if ($last && in_array($last->status, [Meeting::NO_SHOW, Meeting::CANCELLED, Meeting::DONE], true)
            && !in_array($lead->status, ['proposta'], true)) {
            return $this->action($last->status === Meeting::NO_SHOW ? 'no_show_follow_up' : 'meeting_follow_up',
                $last->updated_at->copy()->addHours(config('prospecting.post_meeting_hours')), 'human', 'meeting:'.$last->id.':'.$last->status);
        }
        if ($lead->status === 'respondeu' && in_array($conversation?->etapa_bot, ['encerrada', 'automatica', 'retorno'], true)) {
            return match ($conversation->etapa_bot) {
                'encerrada' => $this->action('closed', null, 'none', 'lead:'.$lead->id.':closed'),
                'retorno' => $this->action('clarify_callback', now(), 'human', 'clarify:'.$conversation->id),
                default => $this->action('validate_contact', now(), 'human', 'automatic:'.$conversation->id),
            };
        }
        if (in_array($lead->status, ['proposta', 'respondeu', 'reuniao'], true)) {
            $proposal = $lead->status === 'proposta';
            $since = $proposal ? $lead->milestones()->where('stage', 'proposta')->value('reached_at') : $conversation?->last_inbound_at;
            $due = \Carbon\Carbon::parse($since ?? $lead->updated_at)->addHours(config($proposal
                ? 'prospecting.proposal_follow_up_hours' : 'prospecting.human_response_hours'));
            $kind = $proposal ? 'proposal_follow_up' : 'qualify_interest';
            $bot = $this->botMayFollowUp($lead, $conversation);
            // A new reply changes the key: the old take-up is cancelled, never sent after the answer.
            $key = 'lead:'.$lead->id.':'.$lead->status.($bot ? ':'.$conversation->last_inbound_at?->timestamp : '');

            return $this->action($kind, $due, $bot ? 'bot' : 'human', $key)
                + ($bot ? ['payload' => ['conversation_id' => $conversation->id, 'last_inbound_at' => $conversation->last_inbound_at?->toIso8601String()]] : []);
        }
        $draft = $lead->outreachDrafts()->whereIn('status', OutreachDraft::PENDING)->latest('id')->first();
        if ($draft) {
            return $this->action($draft->status === 'draft' ? 'review_message' : 'outreach',
                $draft->scheduled_for ?? $draft->created_at, $draft->status === 'draft' ? 'human' : 'bot', 'draft:'.$draft->id);
        }
        $enrollment = SequenceEnrollment::where('lead_id', $lead->id)->where('status', 'active')->whereNotNull('next_send_at')->first();
        if ($enrollment) {
            return $this->action('cadence', $enrollment->next_send_at, 'bot', 'sequence:'.$enrollment->id);
        }
        if ($review = $this->finishedSequence($lead, $conversation)) {
            return $review;
        }
        $reason = app(ContactEligibility::class)->reason($lead, $conversation);
        $kind = match ($reason) {
            'permission_required' => 'collect_permission',
            'contact_stale' => 'revalidate_contact',
            null => $lead->isQualified() ? 'ready' : 'research',
            default => 'validate_contact',
        };

        return $this->action($kind, $lead->created_at, 'human', 'lead:'.$lead->id.':'.$kind) + ['reason' => $reason];
    }

    /**
     * A playbook's sequence ran out without an answer: one internal look on day 30, when the lead
     * may still be contacted. No message, and the sequence never starts over.
     */
    private function finishedSequence(Lead $lead, ?Conversation $conversation): ?array
    {
        if ($lead->status !== 'abordado' || !app(FollowUpCadence::class)->playbookFor($lead)
            || !SequenceEnrollment::where('lead_id', $lead->id)->where('status', 'completed')
                ->whereHas('sequence', fn ($q) => $q->where('trigger', FollowUpCadence::TRIGGER))->exists()) {
            return null;
        }
        $first = $lead->outreachAttempts()->where('etapa', 0)->latest('id')->first();
        if (!$first || app(ContactEligibility::class)->reason($lead, $conversation) !== null) {
            return $this->action('closed', null, 'none', 'lead:'.$lead->id.':closed');
        }

        return $this->action('d30_review', $first->created_at->copy()->addDays(30), 'human', 'd30:'.$first->id);
    }

    public function reconcile(Empresa $empresa): void
    {
        $empresa->leads()->whereIn('source', ['internet', 'manual'])->eachById(function (Lead $lead) use ($empresa) {
            DB::transaction(function () use ($lead, $empresa) {
                $lead = Lead::whereKey($lead->id)->lockForUpdate()->firstOrFail();
                // States that change with time alone (no answer after a take-up) are stored here too.
                app(LeadJourney::class)->touch($lead->id);
                $next = $this->next($lead);
                OpportunityTask::where('empresa_id', $empresa->id)->where('lead_id', $lead->id)->where('status', 'open')
                    ->where('source_key', '!=', $next['key'])->update(['status' => 'cancelled', 'completed_at' => now()]);
                $botTask = $next['owner'] === 'bot' && in_array($next['kind'], NextActionRunner::KINDS, true);
                if ($next['owner'] === 'human' || $botTask) {
                    $task = OpportunityTask::firstOrCreate(['empresa_id' => $empresa->id, 'source_key' => $next['key']], [
                        'lead_id' => $lead->id, 'kind' => $next['kind'], 'assigned_to' => $empresa->user_id,
                        'due_at' => $next['due_at'] ?? now(),
                        'dono' => $botTask ? OpportunityTask::DONO_BOT : OpportunityTask::DONO_HUMANO,
                        'payload' => $next['payload'] ?? null,
                    ]);
                    // A changed source can become relevant again; explicit completion remains respected.
                    if ($task->status === 'cancelled') {
                        $task->update(['status' => 'open', 'completed_at' => null, 'due_at' => $next['due_at'] ?? now()]);
                    }
                }
            });
        });
    }

    /**
     * The bot may take a quiet conversation up itself: it answered last, it is still in charge, the
     * number is a commercial one that can send and the contact's permission holds. Anything else is
     * an exception for a person.
     */
    private function botMayFollowUp(Lead $lead, ?\App\Models\Conversation $conversation): bool
    {
        if (!$conversation?->last_inbound_at || !$conversation->botMayReply() || !$lead->empresa?->bot_ativo
            || ProspectingPlaybook::forConversation($conversation)) {
            return false;
        }
        $channel = $conversation->whatsappChannel;
        if (!$channel || $channel->isOfficial() || !$channel->canSend() || $channel->isUnlinked()) {
            return false;
        }
        if ($conversation->messages()->latest('id')->value('sender') !== 'user') {
            return false;
        }

        return !app(ContactPermissionService::class)->blocks($lead->empresa_id, (string) $conversation->telefone_e164);
    }

    private function action(string $kind, ?CarbonInterface $due, string $owner, string $key): array
    {
        return ['kind' => $kind, 'due_at' => $due, 'owner' => $owner, 'key' => $key];
    }
}
