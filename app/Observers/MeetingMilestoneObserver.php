<?php

namespace App\Observers;

use App\Models\LeadMilestone;
use App\Models\Meeting;

class MeetingMilestoneObserver
{
    public function saved(Meeting $meeting): void
    {
        $lead = $meeting->lead()->first();
        if (!$lead || (int) $lead->empresa_id !== (int) $meeting->empresa_id) {
            return;
        }
        LeadMilestone::record($lead, 'reuniao', $meeting->created_at);
        LeadMilestone::record($lead, 'interesse', $meeting->created_at);
        if ($meeting->status === Meeting::DONE) {
            LeadMilestone::record($lead, 'compareceu');
        }
    }
}
