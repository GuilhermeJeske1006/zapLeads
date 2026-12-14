<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Human approval request bound to the exact SHA-256 payload hash of a critical tool action. */
class ApprovalRequest extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_EXECUTED = 'executed';

    protected $fillable = [
        'empresa_id',
        'tool_run_id',
        'tool_id',
        'agent_id',
        'conversation_id',
        'payload_hash',
        'payload_snapshot',
        'status',
        'expires_at',
        'decided_by_user_id',
        'decided_at',
        'decision_note',
    ];

    protected $casts = [
        'payload_snapshot' => 'array',
        'expires_at' => 'datetime',
        'decided_at' => 'datetime',
    ];

    public function tool(): BelongsTo
    {
        return $this->belongsTo(Tool::class);
    }

    public function toolRun(): BelongsTo
    {
        return $this->belongsTo(ToolRun::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function matchesPayloadHash(string $hash): bool
    {
        return hash_equals($this->payload_hash, $hash);
    }
}
