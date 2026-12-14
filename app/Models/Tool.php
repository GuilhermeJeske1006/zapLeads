<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** Typed tool definition bound to an empresa, with strict schema, risk level and timeout. */
class Tool extends Model
{
    public const HANDLER_HTTP = 'http';
    public const HANDLER_INTERNAL = 'internal';

    public const RISK_READ_ONLY = 'read_only';
    public const RISK_WRITE_SAFE = 'write_safe';
    public const RISK_WRITE_CRITICAL = 'write_critical';

    public const RISKS = [
        self::RISK_READ_ONLY,
        self::RISK_WRITE_SAFE,
        self::RISK_WRITE_CRITICAL,
    ];

    protected $fillable = [
        'empresa_id',
        'integration_id',
        'name',
        'description',
        'handler_type',
        'operation',
        'input_schema',
        'risk',
        'requires_approval',
        'timeout_seconds',
        'ativo',
    ];

    protected $casts = [
        'operation' => 'array',
        'input_schema' => 'array',
        'requires_approval' => 'boolean',
        'timeout_seconds' => 'integer',
        'ativo' => 'boolean',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }

    public function agents(): BelongsToMany
    {
        return $this->belongsToMany(Agent::class, 'agent_tools')
            ->withPivot(['empresa_id', 'ativo'])
            ->withTimestamps();
    }

    public function isWrite(): bool
    {
        return $this->risk !== self::RISK_READ_ONLY;
    }

    public function needsApproval(): bool
    {
        return $this->requires_approval || $this->risk === self::RISK_WRITE_CRITICAL;
    }
}
