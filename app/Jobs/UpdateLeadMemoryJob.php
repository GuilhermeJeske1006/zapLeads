<?php

namespace App\Jobs;

use App\Models\Lead;
use App\Services\Prospecting\LeadMemory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Rewrites a lead's memory with what its conversations said since (one at a time per lead). */
class UpdateLeadMemoryJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = 120;
    public int $uniqueFor = 300;

    public function __construct(public readonly int $leadId) {}

    public function uniqueId(): string
    {
        return (string) $this->leadId;
    }

    public function handle(LeadMemory $memory): void
    {
        if ($lead = Lead::find($this->leadId)) {
            $memory->remember($lead);
        }
    }
}
