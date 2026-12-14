<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Per-tenant monthly usage franchises/limits, separate implantation billing state, and kill switch. */
class TenantQuota extends Model
{
    public const IMPLANTATION_STATUSES = ['none', 'pending', 'invoiced', 'paid', 'waived'];

    protected $fillable = [
        'empresa_id',
        'monthly_agent_runs_limit',
        'monthly_delegations_limit',
        'monthly_cost_usd_limit',
        'implantation_fee_cents',
        'implantation_status',
        'implantation_notes',
        'kill_switch_active',
        'kill_switch_reason',
        'kill_switch_at',
    ];

    protected $casts = [
        'monthly_agent_runs_limit' => 'integer',
        'monthly_delegations_limit' => 'integer',
        'monthly_cost_usd_limit' => 'float',
        'implantation_fee_cents' => 'integer',
        'kill_switch_active' => 'boolean',
        'kill_switch_at' => 'datetime',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }
}
