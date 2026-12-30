<?php

namespace App\Services\Prospecting;

use App\Models\Conversation;
use App\Models\Lead;

class LeadQuality
{
    /**
     * Whether the lead's number is the one it was approached or talked with: follow-ups go to
     * leads.telefone at send time, so new data must not move it to a number never written to.
     */
    public static function messaged(Lead $lead): bool
    {
        return ($lead->status ?? 'novo') !== 'novo'
            || $lead->outreachAttempts()->exists()
            || $lead->conversations()->exists()
            || $lead->outreachDrafts()->whereIn('status', ['approved', 'sent'])->exists();
    }

    /** Numbers that asked to stop: no screen offers a link to write to them. @return list<string> */
    public static function blockedPhones(int $empresaId): array
    {
        return Conversation::where('empresa_id', $empresaId)->where('status', 'blocked')
            ->whereNotNull('telefone_e164')->pluck('telefone_e164')
            ->merge(Lead::where('empresa_id', $empresaId)->whereNotNull('opted_out_at')
                ->whereNotNull('telefone_e164')->pluck('telefone_e164'))
            ->unique()->values()->all();
    }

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
