<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A partner of the lead's company, as the registry lists it (no CPF), with where it came from. */
class LeadSocio extends Model
{
    protected $table = 'lead_socios';

    protected $fillable = [
        'lead_id',
        'empresa_id',
        'nome',
        'tipo',
        'qualificacao_codigo',
        'qualificacao',
        'faixa_etaria',
        'data_entrada',
        'origem',
    ];

    protected $casts = [
        'qualificacao_codigo' => 'integer',
        'faixa_etaria'        => 'integer',
        'data_entrada'        => 'date',
    ];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
