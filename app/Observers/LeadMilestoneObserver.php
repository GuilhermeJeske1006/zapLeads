<?php

namespace App\Observers;

use App\Models\Lead;
use App\Models\LeadMilestone;
use App\Models\Meeting;

class LeadMilestoneObserver
{
    public function saved(Lead $lead): void
    {
        if (!$lead->wasRecentlyCreated && !$lead->wasChanged('status')) {
            return;
        }
        $stages = match ($lead->status) {
            'abordado' => ['abordados'],
            'respondeu' => ['abordados', 'responderam'],
            'reuniao' => ['abordados', 'responderam', 'reuniao'],
            'proposta' => ['abordados', 'responderam', 'proposta'],
            'convertido' => ['abordados', 'responderam', 'convertidos'],
            default => [],
        };
        foreach ($stages as $stage) {
            LeadMilestone::record($lead, $stage);
        }
    }
}
