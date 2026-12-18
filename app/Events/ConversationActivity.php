<?php

namespace App\Events;

use App\Models\Conversation;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Something was said to a contact (bot, automation, the panel or the phone): the chat of every
 * user of the empresa refreshes that conversation in its list. Carries ids only. Sent at once,
 * not queued (one per message would double the queue's work); after the commit, and a broadcaster
 * that is down only logs.
 */
class ConversationActivity implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(
        public int $conversationId,
    ) {}

    public static function announce(int $conversationId): void
    {
        DB::afterCommit(function () use ($conversationId) {
            try {
                // event() sends here; broadcast() would send from PendingBroadcast's destructor.
                event(new self($conversationId));
            } catch (\Throwable $e) {
                Log::warning('Conversation activity broadcast failed', ['conversation_id' => $conversationId, 'error' => $e->getMessage()]);
            }
        });
    }

    public function broadcastOn(): array
    {
        $empresaId = Conversation::whereKey($this->conversationId)->value('empresa_id');

        return $empresaId ? [new PrivateChannel("empresa.{$empresaId}.chat")] : [];
    }

    public function broadcastAs(): string
    {
        return 'conversation.activity';
    }

    public function broadcastWith(): array
    {
        return ['conversation_id' => $this->conversationId];
    }
}
