<?php

namespace App\Jobs;

use App\Models\Lead;
use App\Models\ProspectingSearch;
use App\Services\Enrichment\LeadEnrichmentService;
use App\Services\Operations\KillSwitchService;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

/** One lead through the enrichment cascade, on the "enrichment" queue. */
class EnrichLeadJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable;

    // Waiting for another job of the same lead takes attempts too; errors are still tried twice.
    public int $tries = 6;
    public int $maxExceptions = 2;
    public int $backoff = 30;
    // Up to 5 page reads of 8 s plus Place Details, CNPJ and an optional web search.
    public int $timeout = 120;

    /** Not promoted: jobs queued before this property existed still unserialize with the default. */
    public bool $free = false;

    /** Not promoted: manual requests from the prospecting page stay active even when automation is paused. */
    public bool $manual = false;

    /**
     * $companyOnly: the user picked the company; only its registry data and the contacts again.
     * $free: only the steps that cost nothing, without Claude.
     * $manual: started explicitly by a person on the UI, independent of automation pause controls.
     */
    public function __construct(
        public readonly int $leadId,
        public readonly ?int $searchId = null,
        public readonly bool $companyOnly = false,
        bool $free = false,
        bool $manual = false,
    ) {
        $this->free = $free;
        $this->manual = $manual;
        $this->onQueue('enrichment');
    }

    /** One run per lead at a time: two would duplicate its partners and pay the same steps twice. */
    public function middleware(): array
    {
        return [(new WithoutOverlapping((string) $this->leadId))->releaseAfter(45)->expireAfter($this->timeout + 30)];
    }

    public function handle(LeadEnrichmentService $enrichment): void
    {
        if ($this->batch()?->cancelled()) {
            $this->abandon();

            return;
        }

        if ($lead = Lead::find($this->leadId)) {
            if (LeadEnrichmentService::isClosed($lead)) {
                $this->abandon();

                return;
            }
            $manual = $this->manual || ($this->searchId !== null && ProspectingSearch::find($this->searchId)?->isManual() === true);
            if (!$manual && !app(KillSwitchService::class)->permitsAutomation($lead->empresa, KillSwitchService::SCOPE_PROSPECTING)) {
                $this->abandon();

                return;
            }
            $enrichment->enrich($lead, $this->searchId, $this->companyOnly, $this->free, $manual);
        }
    }

    /** A job that won't run leaves the lead as it was, not "pending" forever. */
    private function abandon(): void
    {
        $lead = Lead::find($this->leadId);
        if ($lead?->enrichment_status === 'pending') {
            $lead->update(['enrichment_status' => $lead->enriched_at ? ($lead->dossie['enrichment']['status'] ?? 'done') : null]);
        }
    }

    public function failed(?Throwable $e): void
    {
        Lead::whereKey($this->leadId)->update(['enrichment_status' => 'failed']);
    }
}
