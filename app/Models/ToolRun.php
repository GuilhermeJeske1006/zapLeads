<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Redacted execution record for a single tool invocation, with idempotency and payload hash. */
class ToolRun extends Model
{
    public const STATUS_RUNNING = 'running';
    public const STATUS_SUCCEEDED = 'succeeded';
    public const STATUS_BLOCKED = 'blocked';
    public const STATUS_WAITING_APPROVAL = 'waiting_approval';
    public const STATUS_FAILED = 'failed';
    public const STATUS_AMBIGUOUS = 'ambiguous';

    protected $fillable = [
        'empresa_id',
        'agent_id',
        'agent_run_id',
        'tool_id',
        'conversation_id',
        'tool_name',
        'idempotency_key',
        'payload_hash',
        'input_redacted',
        'output_redacted',
        'status',
        'erro',
        'http_status',
        'latencia_ms',
    ];

    protected $casts = [
        'input_redacted' => 'array',
        'output_redacted' => 'array',
        'http_status' => 'integer',
        'latencia_ms' => 'integer',
    ];

    public function tool(): BelongsTo
    {
        return $this->belongsTo(Tool::class);
    }

    public function approvalRequest(): HasOne
    {
        return $this->hasOne(ApprovalRequest::class);
    }
}
