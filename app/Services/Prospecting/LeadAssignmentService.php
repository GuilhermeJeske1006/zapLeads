<?php

namespace App\Services\Prospecting;

use App\Models\Lead;
use App\Models\LeadAssignment;
use App\Models\WhatsAppChannel;
use Illuminate\Support\Facades\DB;

/**
 * Which commercial number is responsible for a lead. The first claim wins (compare-and-set on
 * leads.canal_responsavel_id, the same on SQLite and Postgres); whoever loses reads the winner.
 * Only a recorded transfer changes it: a number that is down delays the work, it never hands the
 * contact to another number.
 */
class LeadAssignmentService
{
    /** The responsible number, if any and still the empresa's. */
    public function current(Lead $lead): ?WhatsAppChannel
    {
        $id = Lead::whereKey($lead->id)->value('canal_responsavel_id');

        return $id ? WhatsAppChannel::where('empresa_id', $lead->empresa_id)->find($id) : null;
    }

    /**
     * Makes $channel responsible unless another number already is; returns the one that is.
     *
     * @throws OutreachException when $channel is the official number
     */
    public function claim(Lead $lead, WhatsAppChannel $channel, string $motivo = LeadAssignment::INICIAL): WhatsAppChannel
    {
        if ((int) $channel->empresa_id !== (int) $lead->empresa_id) {
            throw new OutreachException('recipient_mismatch');
        }
        if (!$channel->isCommercial()) {
            throw new OutreachException('official_channel');
        }

        $won = Lead::whereKey($lead->id)->whereNull('canal_responsavel_id')
            ->update(['canal_responsavel_id' => $channel->id, 'atribuido_em' => now()]) === 1;

        if ($won) {
            $this->record($lead, $channel, $motivo);
            $lead->forceFill(['canal_responsavel_id' => $channel->id]);

            return $channel;
        }

        $current = $this->current($lead);
        $lead->forceFill(['canal_responsavel_id' => $current?->id]);

        return $current ?? $channel;
    }

    /** A person moves the lead to another commercial number. */
    public function transfer(Lead $lead, WhatsAppChannel $channel, ?int $actorId = null): void
    {
        if ((int) $channel->empresa_id !== (int) $lead->empresa_id || !$channel->isCommercial()) {
            throw new OutreachException('official_channel');
        }

        DB::transaction(function () use ($lead, $channel, $actorId) {
            LeadAssignment::where('lead_id', $lead->id)->whereNull('encerrado_em')->update(['encerrado_em' => now()]);
            Lead::whereKey($lead->id)->update(['canal_responsavel_id' => $channel->id, 'atribuido_em' => now()]);
            $this->record($lead, $channel, LeadAssignment::TRANSFERENCIA, $actorId);
        });
        $lead->forceFill(['canal_responsavel_id' => $channel->id]);
    }

    private function record(Lead $lead, WhatsAppChannel $channel, string $motivo, ?int $actorId = null): void
    {
        LeadAssignment::create([
            'empresa_id' => $lead->empresa_id,
            'lead_id' => $lead->id,
            'whatsapp_channel_id' => $channel->id,
            'agent_id' => $channel->agent_id,
            'motivo' => $motivo,
            'recorded_by' => $actorId,
        ]);
    }
}
