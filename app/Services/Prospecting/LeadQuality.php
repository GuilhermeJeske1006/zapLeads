<?php

namespace App\Services\Prospecting;

use App\Models\Lead;

class LeadQuality
{
    public function summary(Lead $lead, bool $manual = false): array
    {
        $reason = app(ContactEligibility::class)->reason($lead, manual: $manual);
        $interested = $lead->milestones()->where('stage', 'interesse')->exists();

        return [
            'fit' => $lead->ai_insights['match_score'] ?? null,
            'contact_confidence' => $lead->contact_confidence,
            'interest' => $interested ? 'confirmed' : 'unknown',
            'eligible' => $reason === null,
            'reason' => $reason,
            'evidence_at' => $lead->enriched_at,
            'classification' => match (true) {
                $lead->isOptedOut() || $lead->status === 'descartado' => 'excluded',
                $reason !== null => 'needs_validation',
                $interested => 'interested',
                $lead->isQualified() => 'fit',
                default => 'research',
            },
        ];
    }
}
