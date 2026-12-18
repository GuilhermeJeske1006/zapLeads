<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A restaurant that is a Veddi customer: its own company and branches on Veddi's side
 * (external_company_id), separate from the acquisition lead. Its stage is derived from the
 * confirmed milestones, so events arriving out of order never move it back.
 */
class VeddiCliente extends Model
{
    protected $table = 'veddi_clientes';

    public const ETAPA_DESCONHECIDA = 'desconhecido';
    public const ETAPA_TRIAL = 'trial';
    public const ETAPA_ATIVO = 'ativo';
    public const ETAPA_CANCELADO = 'cancelado';

    protected $fillable = [
        'empresa_id', 'external_company_id', 'lead_id', 'nome', 'contato_nome', 'telefone_e164',
        'filiais', 'modulos', 'etapa', 'ultimo_evento_em',
    ];

    protected $casts = [
        'filiais' => 'array',
        'modulos' => 'array',
        'ultimo_evento_em' => 'datetime',
    ];

    public static function registered(Lead $lead): bool
    {
        return self::where('empresa_id', $lead->empresa_id)->where('lead_id', $lead->id)
            ->whereIn('etapa', [self::ETAPA_TRIAL, self::ETAPA_ATIVO, self::ETAPA_CANCELADO])->exists();
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function milestones(): HasMany
    {
        return $this->hasMany(CustomerMilestone::class);
    }

    public function hasMilestone(string $marco): bool
    {
        return $this->milestones()->where('marco', $marco)->exists();
    }
}
