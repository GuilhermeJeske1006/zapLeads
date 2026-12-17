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

    public const TIPO_GERAL = 'geral';
    /** The only kind of document a price may be quoted from, and only while valid. */
    public const TIPO_PRECO = 'preco';
    public const TIPOS = [self::TIPO_GERAL, self::TIPO_PRECO];

    protected $fillable = [
        'empresa_id', 'knowledge_base_id', 'titulo', 'source_ref', 'content',
        'content_hash', 'status', 'indexed_at', 'expires_at', 'tipo', 'revisado_em', 'valido_ate', 'responsavel',
    ];

    protected $casts = [
        'indexed_at' => 'datetime',
        'expires_at' => 'datetime',
        'revisado_em' => 'datetime',
        'valido_ate' => 'datetime',
    ];

    /** Indexed, not expired and, when it has a validity, still within it. */
    public function scopeCurrent($query)
    {
        return self::whereCurrentOn($query);
    }

    /** The same filter on any builder that joins documents (e.g. chunk search). */
    public static function whereCurrentOn($query)
    {
        return $query->where('documents.status', self::STATUS_INDEXED)
            ->where(fn ($q) => $q->whereNull('documents.expires_at')->orWhere('documents.expires_at', '>', now()))
            ->where(fn ($q) => $q->whereNull('documents.valido_ate')->orWhere('documents.valido_ate', '>', now()));
    }

    public function knowledgeBase(): BelongsTo
    {
        return $this->belongsTo(KnowledgeBase::class);
    }

    public function chunks(): HasMany
    {
        return $this->hasMany(DocumentChunk::class);
    }
}
