<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Workflow extends Model
{
    public const TRIGGERS = ['message.received', 'lead.created', 'schedule.due', 'manual'];

    protected $fillable = ['empresa_id', 'nome', 'descricao', 'slug', 'trigger_type', 'ativo', 'published_version_id'];

    protected $casts = ['ativo' => 'boolean'];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(WorkflowVersion::class);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(WorkflowRun::class);
    }

    public function publishedVersion(): ?WorkflowVersion
    {
        if ($this->published_version_id === null) {
            return null;
        }

        return WorkflowVersion::whereKey($this->published_version_id)
            ->where('workflow_id', $this->id)
            ->where('empresa_id', $this->empresa_id)
            ->where('status', WorkflowVersion::PUBLISHED)
            ->first();
    }
}
