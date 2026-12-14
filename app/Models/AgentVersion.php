<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One version of an agent's configuration. A draft may change; once published its config is
 * frozen (a change is a new version), so every run can say exactly what it answered with.
 */
class AgentVersion extends Model
{
    public const DRAFT = 'draft';
    public const PUBLISHED = 'published';
    public const ARCHIVED = 'archived';

    protected $fillable = ['agent_id', 'empresa_id', 'versao', 'status', 'config', 'published_at'];

    protected $casts = [
        'config' => 'array',
        'versao' => 'integer',
        'published_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (AgentVersion $version) {
            $wasFrozen = $version->getOriginal('status') !== self::DRAFT;
            if ($wasFrozen && $version->isDirty(['config', 'agent_id', 'empresa_id', 'versao'])) {
                throw new LogicException('A published agent version cannot change: create a new version.');
            }
        });
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }
}
