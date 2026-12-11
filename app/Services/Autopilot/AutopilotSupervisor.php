<?php

namespace App\Services\Autopilot;

use App\Jobs\EnrichLeadJob;
use App\Jobs\FindInternetLeadsJob;
use App\Jobs\GenerateOutreachDraftJob;
use App\Jobs\SendOutreachDraftJob;
use App\Models\AutomationIncident;
use App\Models\AutopilotRun;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\OutreachDraft;
use App\Models\ProspectingSearch;
use Illuminate\Support\Facades\Cache;

class AutopilotSupervisor
{
    public function __construct(private readonly IncidentService $incidents) {}

    public function supervise(Empresa $empresa): void
    {
        Cache::lock("operations:supervise:{$empresa->id}", 240)->get(function () use ($empresa) {
            $empresa->refresh();
            if (!$empresa->piloto_ativo || $empresa->operacao_pausada_at) {
                return;
            }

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
                    FindInternetLeadsJob::dispatch($search->id);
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
        $empresa->outreachDrafts()->where('status', 'generating')
            ->where('updated_at', '<', now()->subMinutes(config('operations.task_stale_minutes')))
            ->each(function (OutreachDraft $draft) use ($empresa) {
                $this->recover($empresa, "draft:{$draft->id}", function () use ($draft) {
                    $draft->touch();
                    GenerateOutreachDraftJob::dispatch($draft->id);
                }, fn () => $draft->update(['status' => 'failed', 'erro' => 'generation_failed']));
            });

        $empresa->outreachDrafts()->where('status', 'approved')->where('scheduled_for', '<', now()->subMinutes(10))
            ->each(function (OutreachDraft $draft) use ($empresa) {
                $this->recover($empresa, "scheduled:{$draft->id}", fn () => SendOutreachDraftJob::dispatch($draft->id),
                    fn () => $draft->update(['status' => 'failed', 'erro' => 'send_failed']));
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
