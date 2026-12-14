<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Document extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_INDEXED = 'indexed';
    public const STATUS_DELETED = 'deleted';

    protected $fillable = [
        'empresa_id', 'knowledge_base_id', 'titulo', 'source_ref', 'content',
        'content_hash', 'status', 'indexed_at', 'expires_at',
    ];

    protected $casts = [
        'indexed_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function knowledgeBase(): BelongsTo
    {
        return $this->belongsTo(KnowledgeBase::class);
    }

    public function chunks(): HasMany
    {
        return $this->hasMany(DocumentChunk::class);
    }
}
