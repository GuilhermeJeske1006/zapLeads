<?php

namespace App\Services\Autopilot;

use App\Services\Operations\KillSwitchService;
use App\Jobs\DraftFollowUpJob;
use App\Jobs\EnrichLeadJob;
use App\Jobs\FindInternetLeadsJob;
use App\Jobs\GenerateOutreachDraftJob;
use App\Jobs\SendOutreachDraftJob;
use App\Models\AutomationIncident;
use App\Models\AutopilotRun;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\OutreachDraft;
use App\Models\ProspectingSearch;
use App\Models\SequenceEnrollment;
use App\Services\Prospecting\FollowUpCadence;
use App\Services\Prospecting\OutreachException;
use App\Services\Prospecting\OutreachService;
use Illuminate\Support\Facades\Cache;

class AutopilotSupervisor
{
    /** Follow-ups older than this are not brought back: the moment passed. */
    private const FOLLOW_UP_DAYS = 7;

    public function __construct(private readonly IncidentService $incidents) {}

    public function supervise(Empresa $empresa): void
    {
        Cache::lock("operations:supervise:{$empresa->id}", 240)->get(function () use ($empresa) {
            $empresa->refresh();
            if (!app(KillSwitchService::class)->permitsAutomation($empresa, KillSwitchService::SCOPE_PROSPECTING)) {
                return;
            }
            if (!$empresa->piloto_ativo) {
                // What the user approved and what the cadence owes don't depend on the autopilot.
                $this->resolveRecovered($empresa);
                $this->giveUpOldApprovals($empresa);
                $this->recoverGeneratingDrafts($empresa);
                $this->recoverScheduledDrafts($empresa);
                $this->recoverFollowUps($empresa);

                return;
            }

            $this->returnStaleHumanConversations($empresa);

            app(\App\Services\Prospecting\OpportunityFollowUp::class)->reconcile($empresa);
            $overdue = \App\Models\OpportunityTask::where('empresa_id', $empresa->id)->where('status', 'open')->where('due_at', '<', now())->count();
            if ($overdue > 0) {
                $this->incidents->open($empresa, 'overdue', ['count' => $overdue]);
            } else {
                $this->incidents->resolve($empresa, 'overdue');
            }

            $cutoff = now()->subMinutes(config('operations.stale_minutes'));
            $last = AutopilotRun::where('empresa_id', $empresa->id)->whereNotNull('finished_at')->latest('id')->first();
            $since = $last?->finished_at ?? $empresa->piloto_ativado_at ?? $empresa->piloto_ultima_execucao_at ?? $empresa->created_at;
            if ($since->lt($cutoff)) {
                $this->incidents->open($empresa, 'stale', [], 'critical');
            } else {
                $this->incidents->resolve($empresa, 'stale');
            }

            if ($last && in_array($last->status, ['failed', 'blocked', 'interrupted'], true)) {
                $this->incidents->open($empresa, 'round', ['run_id' => $last->id, 'status' => $last->status] + ($last->details ?? []));
            } else {
                $this->incidents->resolve($empresa, 'round');
            }

            AutopilotRun::where('empresa_id', $empresa->id)->where('status', 'running')
                ->where('started_at', '<', $cutoff)->update(['status' => 'interrupted', 'finished_at' => now()]);

            $this->resolveRecovered($empresa);
            $this->recoverSearches($empresa);
            $this->recoverEnrichment($empresa);
            $this->recoverDrafts($empresa);
            foreach (['search' => $empresa->prospectingSearches()->where('status', 'failed'),
                'enrichment' => $empresa->leads()->where('enrichment_status', 'failed'),
                'draft' => $empresa->outreachDrafts()->where('status', 'failed')] as $kind => $query) {
                $query->eachById(fn ($item) => $this->incidents->open($empresa, "{$kind}:{$item->id}", ['failed' => true]));
            }


            foreach ($empresa->conversations()->where('automation_mode', 'awaiting_human')->get() as $conversation) {
                $this->incidents->open($empresa, "human:{$conversation->id}", ['conversation_id' => $conversation->id], 'critical');
            }

            Message::whereHas('conversation', fn ($q) => $q->where('empresa_id', $empresa->id))
                ->where('status', 'sending')->where('created_at', '<', $cutoff)->each(function ($message) use ($empresa) {
                    // Unknown delivery is an exception, never an automatic resend to a real contact.
                    $this->incidents->open($empresa, "delivery:{$message->id}", ['message_id' => $message->id], 'critical');
                });

            AutomationIncident::where('empresa_id', $empresa->id)->whereNull('resolved_at')
                ->orderBy('id')->each(fn ($incident) => $this->incidents->alert($empresa, $incident));
        });
    }

    private function recoverSearches(Empresa $empresa): void
    {
        $stale = now()->subMinutes(config('operations.task_stale_minutes'));
        $empresa->prospectingSearches()->whereIn('status', ['queued', 'running'])->where('updated_at', '<', $stale)
            ->each(function (ProspectingSearch $search) use ($empresa) {
                $this->recover($empresa, "search:{$search->id}", function () use ($search) {
                    $search->update(['status' => 'queued', 'error' => null]);
                    // A point picked on the map isn't in the search's city: the retry searches there again.
                    if ($search->local_label !== null && ($search->filtros['fonte'] ?? null) !== 'receita') {
                        FindInternetLeadsJob::dispatch($search->id, 60, (float) $search->latitude, (float) $search->longitude, $search->local_label);
                    } else {
                        FindInternetLeadsJob::dispatch($search->id);
                    }
                }, fn () => $search->update(['status' => 'failed', 'error' => 'messages.search_failed_generic']));
            });

        $empresa->prospectingSearches()->where('status', 'done')->where('stage', 'enriching')
            ->where('updated_at', '<', $stale)->each(function (ProspectingSearch $search) {
                if (!$search->leads()->whereIn('enrichment_status', ['pending', 'running'])->exists()) {
                    $search->advance('done');
                }
            });
    }

    private function recoverEnrichment(Empresa $empresa): void
    {
        $empresa->leads()->whereIn('enrichment_status', ['pending', 'running'])
            ->where('updated_at', '<', now()->subMinutes(config('operations.task_stale_minutes')))
            ->each(function (Lead $lead) use ($empresa) {
                $this->recover($empresa, "enrichment:{$lead->id}", function () use ($lead) {
                    $lead->update(['enrichment_status' => 'pending']);
                    EnrichLeadJob::dispatch($lead->id, $lead->prospecting_search_id);
                }, fn () => $lead->update(['enrichment_status' => 'failed']));
            });
    }

    private function recoverDrafts(Empresa $empresa): void
    {
        $this->recoverGeneratingDrafts($empresa);
        $this->recoverScheduledDrafts($empresa);
        $this->recoverFollowUps($empresa);
        $this->recoverUnapprovedDrafts($empresa);
        $this->recoverFailedDrafts($empresa);
    }

    private function recoverGeneratingDrafts(Empresa $empresa): void
    {
        $empresa->outreachDrafts()->where('status', 'generating')
            ->where('updated_at', '<', now()->subMinutes(config('operations.task_stale_minutes')))
            ->each(function (OutreachDraft $draft) use ($empresa) {
                $this->recover($empresa, "draft:{$draft->id}", function () use ($draft) {
                    $draft->touch();
                    GenerateOutreachDraftJob::dispatch($draft->id);
                }, fn () => $draft->update(['status' => 'failed', 'erro' => 'generation_failed']));
            });
    }

    private function recoverScheduledDrafts(Empresa $empresa): void
    {
        // Waiting for its number to come back: SendOutreachDraftJob retries on its own, for days, and
        // two recovery attempts here would give it up within hours.
        $empresa->outreachDrafts()->where('status', 'approved')->where('scheduled_for', '<', now()->subMinutes(10))
            ->where(fn ($q) => $q->whereNull('erro')->orWhereNotIn('erro', OutreachException::TRANSIENT)
                ->orWhere('updated_at', '<', now()->subDays(SendOutreachDraftJob::TRANSIENT_DAYS)))
            ->each(function (OutreachDraft $draft) use ($empresa) {
                $this->recover($empresa, "scheduled:{$draft->id}", fn () => SendOutreachDraftJob::dispatch($draft->id),
                    fn () => $draft->update(['status' => 'failed', 'erro' => 'send_failed']));
            });
    }

    /**
     * With the autopilot off nobody was watching the queue: an approval days past its slot goes
     * back to the user instead of leaving now.
     */
    private function giveUpOldApprovals(Empresa $empresa): void
    {
        $empresa->outreachDrafts()->where('status', 'approved')
            ->where('scheduled_for', '<', now()->subDays(SendOutreachDraftJob::TRANSIENT_DAYS))
            ->update(['status' => 'failed', 'erro' => 'stale_approval']);
    }

    /** A follow-up that came due and left no draft: its job was lost, or ran while paused. */
    private function recoverFollowUps(Empresa $empresa): void
    {
        SequenceEnrollment::where('status', 'active')->where('current_step', '>', 0)
            ->whereHas('sequence', fn ($q) => $q->where('empresa_id', $empresa->id)->where('trigger', FollowUpCadence::TRIGGER)->where('status', 'active'))
            ->whereBetween('next_send_at', [now()->subDays(self::FOLLOW_UP_DAYS), now()->subMinutes(config('operations.task_stale_minutes'))])
            ->with('lead')
            ->each(function (SequenceEnrollment $enrollment) use ($empresa) {
                $lead = $enrollment->lead;
                if (!$lead || $lead->isOptedOut() || in_array($lead->status, FollowUpCadence::FINAL_STATUSES, true) || $this->followUpDrafted($enrollment)
                    || $empresa->outreachDrafts()->where('lead_id', $lead->id)->whereIn('status', OutreachDraft::PENDING)->exists()) {
                    return;
                }
                $this->recover($empresa, "followup:{$enrollment->id}",
                    fn () => DraftFollowUpJob::dispatch($enrollment->id, $enrollment->current_step), fn () => null);
            });
    }

    private function followUpDrafted(SequenceEnrollment $enrollment): bool
    {
        return OutreachDraft::where('sequence_enrollment_id', $enrollment->id)->where('etapa', $enrollment->current_step)
            ->where('created_at', '>=', $enrollment->next_send_at)->exists();
    }

    /**
     * When auto-send is enabled, a draft that couldn't be approved earlier (e.g. temporary channel
     * disconnect) is retried automatically once conditions recover.
     */
    private function recoverUnapprovedDrafts(Empresa $empresa): void
    {
        if (!$empresa->prospeccao_envio_automatico && !$empresa->indicacao_envio_automatico) {
            return;
        }

        $cutoff = now()->subMinutes(max(1, (int) config('operations.draft_auto_approve_retry_minutes', 5)));
        $outreach = app(OutreachService::class);

        $empresa->outreachDrafts()
            ->where('status', 'draft')
            ->where('updated_at', '<=', $cutoff)
            ->when(!$empresa->prospeccao_envio_automatico, fn ($q) => $q->where('indicacao', true))
            ->each(function (OutreachDraft $draft) use ($outreach) {
                try {
                    $outreach->approve($draft);
                } catch (OutreachException) {
                    // Still blocked (e.g. channel unlinked/paused); will try again next cycle.
                }
            });
    }

    /**
     * Automatically retries drafts that failed cleanly (generation error, or a confirmed
     * non-delivery with no live outbound message) within the bounded recovery limit.
     */
    private function recoverFailedDrafts(Empresa $empresa): void
    {
        $outreach = app(OutreachService::class);

        $empresa->outreachDrafts()
            ->where('status', 'failed')
            ->whereIn('erro', ['generation_failed', 'send_failed'])
            ->each(function (OutreachDraft $draft) use ($empresa, $outreach) {
                if ($draft->erro === 'send_failed' && Message::where('outreach_draft_id', $draft->id)
                    ->whereIn('status', ['sending', 'unknown', 'sent', 'delivered', 'read'])->exists()) {
                    return;
                }

                $this->recover($empresa, "draft-failed:{$draft->id}", function () use ($draft, $empresa, $outreach) {
                    $outreach->retry($draft);
                    $fresh = $draft->fresh();
                    if ($fresh && $fresh->status === 'draft'
                        && ($empresa->prospeccao_envio_automatico || ($fresh->indicacao && $empresa->indicacao_envio_automatico))) {
                        try {
                            $outreach->approve($fresh);
                        } catch (OutreachException) {
                        }
                    }
                }, fn () => null);
            });
    }

    /** Hands-free option: returns idle human/awaiting_human conversations back to the bot. */
    private function returnStaleHumanConversations(Empresa $empresa): void
    {
        $hours = (int) $empresa->piloto_retorno_bot_horas;
        if ($hours <= 0) {
            return;
        }

        $cutoff = now()->subHours($hours);
        $empresa->conversations()
            ->whereIn('automation_mode', ['human', 'awaiting_human'])
            ->where('status', '!=', 'blocked')
            ->each(function (Conversation $conversation) use ($empresa, $cutoff) {
                $lastActivity = collect([
                    $conversation->human_taken_at,
                    $conversation->human_requested_at,
                    $conversation->last_message_at,
                    $conversation->updated_at,
                ])->filter()->max();

                if ($lastActivity && $lastActivity->lte($cutoff)) {
                    $conversation->returnToBot();
                    $this->incidents->resolve($empresa, "human:{$conversation->id}");
                }
            });
    }

    private function recover(Empresa $empresa, string $key, callable $retry, callable $exhausted): void
    {
        $incident = $this->incidents->open($empresa, $key);
        if ($incident->next_retry_at?->isFuture()) {
            return;
        }
        if ($incident->attempts >= config('operations.max_recovery_attempts')) {
            $exhausted();
            return;
        }
        $incident->update([
            'attempts' => $incident->attempts + 1,
            'next_retry_at' => now()->addMinutes(config('operations.task_stale_minutes') * ($incident->attempts + 1)),
        ]);
        $retry();
    }

    private function resolveRecovered(Empresa $empresa): void
    {
        AutomationIncident::where('empresa_id', $empresa->id)->whereNull('resolved_at')->each(function ($incident) use ($empresa) {
            [$kind, $id] = array_pad(explode(':', $incident->key, 2), 2, null);
            $resolved = match ($kind) {
                'search' => ($s = $empresa->prospectingSearches()->find($id)) === null || $s->status === 'done',
                'enrichment' => ($l = $empresa->leads()->find($id)) === null || !in_array($l->enrichment_status, ['pending', 'running', 'failed']),
                'draft', 'scheduled' => ($d = $empresa->outreachDrafts()->find($id)) === null || in_array($d->status, ['sent', 'skipped', 'draft']),
                'draft-failed' => ($d = $empresa->outreachDrafts()->find($id)) === null || in_array($d->status, ['sent', 'skipped']),
                'channel' => ($ch = $empresa->whatsappChannels()->find($id)) === null || $ch->status === 'ready',
                'followup' => ($e = SequenceEnrollment::find($id)) === null || $e->status !== 'active'
                    || $e->next_send_at?->isFuture() || $this->followUpDrafted($e),
                'human' => ($c = $empresa->conversations()->find($id)) === null || $c->automation_mode !== 'awaiting_human',
                'delivery' => !Message::whereKey($id)->whereHas('conversation', fn ($q) => $q->where('empresa_id', $empresa->id))->where('status', 'sending')->exists(),
                default => false,
            };
            if ($resolved) {
                $incident->update(['resolved_at' => now()]);
            }
        });
    }
}
