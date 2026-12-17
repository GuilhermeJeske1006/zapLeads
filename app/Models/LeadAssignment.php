<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** History of which commercial number was responsible for a lead, and why it changed. */
class LeadAssignment extends Model
{
    public const INICIAL = 'inicial';
    public const CONVERSA = 'conversa';
    public const TRANSFERENCIA = 'transferencia';

    protected $fillable = ['empresa_id', 'lead_id', 'whatsapp_channel_id', 'agent_id', 'motivo', 'recorded_by', 'encerrado_em'];

    protected $casts = ['encerrado_em' => 'datetime'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function whatsappChannel(): BelongsTo
    {
        return $this->belongsTo(WhatsAppChannel::class);
    }
}
