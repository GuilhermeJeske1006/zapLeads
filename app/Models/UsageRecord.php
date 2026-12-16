<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Idempotent usage ledger record. Keeps implantation billing strictly separated from subscriptions. */
class UsageRecord extends Model
{
    public const UPDATED_AT = null;

    public const BILLING_SUBSCRIPTION = 'subscription';
    public const BILLING_IMPLANTATION = 'implantation';
    public const BILLING_OVERAGE = 'overage';

    public const BILLING_TYPES = [
        self::BILLING_SUBSCRIPTION,
        self::BILLING_IMPLANTATION,
        self::BILLING_OVERAGE,
    ];

    public const METRIC_AGENT_RUN = 'agent_run';
    public const METRIC_LEGACY_REPLY = 'legacy_reply';
    public const METRIC_DELEGATION = 'delegation';
    public const METRIC_TOOL_CALL = 'tool_call';
    public const METRIC_WORKFLOW_RUN = 'workflow_run';
    public const METRIC_IMPLANTATION_FEE = 'implantation_fee';

    protected $fillable = [
        'empresa_id',
        'idempotency_key',
        'billing_type',
        'metric',
        'quantity',
        'unit_cost_usd',
        'total_cost_usd',
        'agent_id',
        'model',
        'correlation_id',
        'metadata',
        'period_key',
        'created_at',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'unit_cost_usd' => 'float',
        'total_cost_usd' => 'float',
        'metadata' => 'array',
        'created_at' => 'datetime',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }
}
