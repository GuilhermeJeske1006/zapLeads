<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentChunk extends Model
{
    protected $fillable = [
        'empresa_id', 'knowledge_base_id', 'document_id', 'chunk_index',
        'content', 'tokens_normalized', 'source_ref',
    ];

    protected $casts = ['chunk_index' => 'integer'];

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
