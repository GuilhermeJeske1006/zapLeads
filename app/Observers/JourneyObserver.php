<?php

namespace App\Observers;

use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Meeting;
use App\Models\OpportunityTask;
use App\Models\OutreachDraft;
use App\Models\ScheduledCallback;
use App\Models\SequenceEnrollment;
use App\Services\Prospecting\LeadJourney;
use Illuminate\Database\Eloquent\Model;

/** Re-reads the journey of the lead behind a change that can move it (once per transaction). */
class JourneyObserver
{
    /** Lead columns the journey reads; enrichment saves the lead many times without moving it. */
    private const LEAD_FIELDS = ['status', 'opted_out_at', 'canal_responsavel_id', 'telefone_e164', 'cnpj_match_status'];

    private const CONVERSATION_FIELDS = ['status', 'automation_mode', 'etapa_bot', 'last_inbound_at', 'lead_id'];

    public function saved(Model $model): void
    {
        $leadId = match (true) {
            $model instanceof Lead => in_array($model->source, ['internet', 'manual'], true)
                && ($model->wasRecentlyCreated || $model->wasChanged(self::LEAD_FIELDS)) ? $model->id : null,
            $model instanceof Conversation => $model->wasChanged(self::CONVERSATION_FIELDS) || $model->wasRecentlyCreated ? $model->lead_id : null,
            $model instanceof Meeting, $model instanceof OutreachDraft, $model instanceof ScheduledCallback,
            $model instanceof OpportunityTask, $model instanceof SequenceEnrollment => $model->lead_id,
            default => null,
        };

        app(LeadJourney::class)->touch($leadId ? (int) $leadId : null);
    }
}
