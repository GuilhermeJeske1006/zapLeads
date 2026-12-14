<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Records a structured supervisor -> specialist delegation inside the same tenant. */
class AgentDelegation extends Model
{
    public const STATUS_SUCCEEDED = 'succeeded';
    public const STATUS_FAILED = 'failed';
    public const STATUS_BLOCKED_CYCLE = 'blocked_cycle';
    public const STATUS_BLOCKED_DEPTH = 'blocked_depth';
    public const STATUS_BLOCKED_UNAUTHORIZED = 'blocked_unauthorized';
    public const STATUS_BLOCKED_TIMEOUT = 'blocked_timeout';
    public const STATUS_BLOCKED_BUDGET = 'blocked_budget';

    protected $fillable = [
        'empresa_id',
        'parent_run_id',
        'child_run_id',
        'supervisor_agent_id',
        'delegate_agent_id',
        'correlation_id',
        'depth',
        'task_payload',
        'result_payload',
        'status',
        'erro',
        'latencia_ms',
    ];

    protected $casts = [
        'depth' => 'integer',
        'task_payload' => 'array',
        'result_payload' => 'array',
        'latencia_ms' => 'integer',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function parentRun(): BelongsTo
    {
        return $this->belongsTo(AgentRun::class, 'parent_run_id');
    }

    public function childRun(): BelongsTo
    {
        return $this->belongsTo(AgentRun::class, 'child_run_id');
    }

    public function supervisorAgent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'supervisor_agent_id');
    }

    public function delegateAgent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'delegate_agent_id');
    }
}
