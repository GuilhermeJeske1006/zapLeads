<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OpportunityTask extends Model
{
    protected $fillable = ['empresa_id', 'lead_id', 'assigned_to', 'kind', 'source_key', 'status', 'due_at', 'completed_at', 'resolution'];

    protected $casts = ['due_at' => 'datetime', 'completed_at' => 'datetime'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
