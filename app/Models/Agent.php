<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A digital employee of an empresa. Its behaviour lives in immutable published versions. */
class Agent extends Model
{
    public const TIPO_ATENDIMENTO = 'atendimento';
    public const TIPO_PROSPECCAO = 'prospeccao';
    public const TIPO_ESPECIALISTA = 'especialista';

    protected $fillable = ['empresa_id', 'nome', 'tipo', 'ativo', 'published_version_id'];

    protected $casts = [
        'ativo' => 'boolean',
    ];

    protected $attributes = [
        'tipo' => self::TIPO_ATENDIMENTO,
        'ativo' => true,
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(AgentVersion::class);
    }

    public function tools(): BelongsToMany
    {
        return $this->belongsToMany(Tool::class, 'agent_tools')
            ->withPivot(['empresa_id', 'ativo'])
            ->withTimestamps();
    }

    /** The live version, only when it really belongs to this agent and tenant and is published. */
    public function publishedVersion(): ?AgentVersion
    {
        if ($this->published_version_id === null) {
            return null;
        }

        return AgentVersion::whereKey($this->published_version_id)
            ->where('agent_id', $this->id)
            ->where('empresa_id', $this->empresa_id)
            ->where('status', AgentVersion::PUBLISHED)
            ->first();
    }
}
