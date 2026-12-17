<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OpportunityTask extends Model
{
    public const DONO_BOT = 'bot';
    public const DONO_HUMANO = 'humano';

    protected $fillable = [
        'empresa_id', 'lead_id', 'assigned_to', 'kind', 'source_key', 'status', 'due_at', 'completed_at', 'resolution',
        'dono', 'payload', 'tentativas', 'bloqueado_ate', 'versao',
    ];

    protected $attributes = ['dono' => self::DONO_HUMANO];

    protected $casts = [
        'due_at' => 'datetime', 'completed_at' => 'datetime', 'bloqueado_ate' => 'datetime',
        'payload' => 'array', 'tentativas' => 'integer', 'versao' => 'integer',
    ];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
