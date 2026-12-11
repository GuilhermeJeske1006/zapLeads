<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScheduledCallback extends Model
{
    public const ACTIVE = ['awaiting_details', 'scheduled', 'queued'];

    protected $guarded = ['id'];

    protected $casts = ['due_at' => 'immutable_datetime', 'request' => 'array'];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function recipientConversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class, 'recipient_conversation_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
