<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One answer attempt of the agent engine: which version answered, how it went and how long it took. */
class AgentRun extends Model
{
    protected $fillable = [
        'empresa_id', 'agent_id', 'agent_version_id', 'parent_run_id', 'depth',
        'conversation_id', 'message_id', 'correlation_id', 'root_correlation_id',
        'status', 'modelo', 'handoff', 'erro', 'latencia_ms', 'custo_usd',
    ];

    protected $casts = [
        'depth' => 'integer',
        'handoff' => 'boolean',
        'latencia_ms' => 'integer',
        'custo_usd' => 'float',
    ];
}
