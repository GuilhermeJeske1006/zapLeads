<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A meeting with a lead at a set time. starts_at/ends_at are stored in the app timezone. */
class Meeting extends Model
{
    public const SCHEDULED = 'scheduled';
    public const CANCELLED = 'cancelled';
    public const DONE = 'done';
    public const NO_SHOW = 'no_show';

    protected $fillable = [
        'empresa_id', 'lead_id', 'conversation_id', 'seller_id', 'starts_at', 'ends_at',
        'slot_key', 'status', 'origem', 'reminder_sent_at', 'cancelled_by_owner',
    ];

    /** The database defaults, so a model just created reads them too. */
    protected $attributes = [
        'status' => self::SCHEDULED,
        'origem' => 'bot',
    ];

    protected $casts = [
        'starts_at'        => 'datetime',
        'ends_at'          => 'datetime',
        'reminder_sent_at' => 'datetime',
        'cancelled_by_owner' => 'boolean',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class);
    }

    public function scopeScheduled(Builder $query): void
    {
        $query->where('status', self::SCHEDULED);
    }
}
