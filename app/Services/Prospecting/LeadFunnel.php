<?php

namespace App\Services\Prospecting;

use App\Models\Lead;

/** A move in the funnel made by someone or something that decided it (not by a message arriving). */
class LeadFunnel
{
    public function __construct(
        private readonly FollowUpCadence $cadence,
    ) {}

    /** Past "abordado" the cold cadence has nothing left to do. */
    public function move(Lead $lead, string $status): void
    {
        if (!array_key_exists($status, Lead::STATUSES)) {
            return;
        }

        $lead->update(['status' => $status]);

        if (in_array($status, FollowUpCadence::FINAL_STATUSES, true)) {
            $this->cadence->stop($lead, 'stopped');
        }
    }
}
