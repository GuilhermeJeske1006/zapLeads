<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One way to reach a lead, with where it was found (origem/origens/evidencia), whether it is on
 * WhatsApp (tem_whatsapp, business_name: checked) and how likely it is to be the owner's WhatsApp
 * (confianca 0-100, ContactScorer; 100 once the owner is confirmed by their WhatsApp profile name).
 */
class LeadContact extends Model
{
    /** Below this (enrichment.minimo), the lead has no WhatsApp worth messaging: call, or try from the user's own phone. */
    public static function minWhatsAppConfidence(): int
    {
        return (int) config('enrichment.minimo', 20);
    }

    protected $fillable = [
        'lead_id',
        'empresa_id',
        'tipo',
        'valor',
        'valor_e164',
        'line_type',
        'origem',
        'confianca',
        'provavel_decisor',
        'is_primary',
        'evidencia',
        'verificado_em',
        'origens',
        'tem_whatsapp',
        'business_name',
        'dono_confirmado_em',
        'indicacao_contexto',
    ];

    protected $casts = [
        'confianca'          => 'integer',
        'provavel_decisor'   => 'boolean',
        'is_primary'         => 'boolean',
        'verificado_em'      => 'datetime',
        'origens'            => 'array',
        'tem_whatsapp'       => 'boolean',
        'dono_confirmado_em' => 'datetime',
        'indicacao_contexto' => 'array',
    ];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function isPhone(): bool
    {
        return in_array($this->tipo, ['whatsapp', 'telefone'], true);
    }
}
