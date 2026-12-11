<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Someone of the empresa who takes meetings, with the calendar that says when they are busy. */
class Seller extends Model
{
    protected $fillable = ['empresa_id', 'nome', 'email', 'calendar_url', 'ativo', 'calendar_synced_at', 'calendar_error'];

    protected $attributes = ['ativo' => true];

    protected $hidden = ['calendar_url'];

    protected $casts = [
        'calendar_url'       => 'encrypted',
        'ativo'              => 'boolean',
        'calendar_synced_at' => 'datetime',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function meetings(): HasMany
    {
        return $this->hasMany(Meeting::class);
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('ativo', true);
    }
}
