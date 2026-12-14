<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Immutable once published so running workflows keep their exact definition. */
class WorkflowVersion extends Model
{
    public const DRAFT = 'draft';
    public const PUBLISHED = 'published';
    public const ARCHIVED = 'archived';

    protected $fillable = ['workflow_id', 'empresa_id', 'versao', 'status', 'definition', 'published_at'];

    protected $casts = [
        'versao' => 'integer',
        'definition' => 'array',
        'published_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (WorkflowVersion $version) {
            if ($version->getOriginal('status') !== self::DRAFT && $version->isDirty(['definition', 'workflow_id', 'empresa_id', 'versao'])) {
                throw new LogicException('A published workflow version cannot change: create a new version.');
            }
        });
    }

    public function workflow(): BelongsTo
    {
        return $this->belongsTo(Workflow::class);
    }
}
