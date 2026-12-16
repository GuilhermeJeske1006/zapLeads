<?php

namespace App\Jobs;

use App\Services\Agency\ProjectDeployment;
use App\Services\Operations\KillSwitchService;
use App\Models\Lead;
use App\Services\Enrichment\LeadEnrichmentService;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** One lead through the enrichment cascade, on the "enrichment" queue. */
class EnrichLeadJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;
    public int $backoff = 30;
    // Up to 5 page reads of 8 s plus Place Details, CNPJ and an optional web search.
    public int $timeout = 120;

    /** Not promoted: jobs queued before this property existed still unserialize with the default. */
    public bool $free = false;

    /**
     * $companyOnly: the user picked the company; only its registry data and the contacts again.
     * $free: only the steps that cost nothing, without Claude.
     */
    public function __construct(
        public readonly int $leadId,
        public readonly ?int $searchId = null,
        public readonly bool $companyOnly = false,
        bool $free = false,
    ) {
        $this->free = $free;
        $this->onQueue('enrichment');
    }

    public function handle(LeadEnrichmentService $enrichment): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        if ($lead = Lead::find($this->leadId)) {
            if (!app(ProjectDeployment::class)->permitsAutomation($lead->empresa, KillSwitchService::SCOPE_PROSPECTING)) {
                return;
            }
            $enrichment->enrich($lead, $this->searchId, $this->companyOnly, $this->free);
        }
    }

    public function failed(?Throwable $e): void
    {
        Lead::whereKey($this->leadId)->update(['enrichment_status' => 'failed']);
    }
}
