<?php

namespace App\Console\Commands;

use App\Jobs\AutoRespondJob;
use App\Jobs\DeliverAutomatedReplyJob;
use App\Models\Message;
use App\Services\Autopilot\IncidentService;
use Illuminate\Console\Command;

class RecoverAutomatedReplies extends Command
{
    protected $signature = 'automated-replies:recover';

    protected $description = 'Recoloca respostas pendentes na fila e registra envios sem confirmação para revisão';

    public function handle(IncidentService $incidents): int
    {
        $stale = now()->subMinutes(5);

        Message::where('automation_reply_state', DeliverAutomatedReplyJob::QUEUED)
            ->where('status', 'sending')->where('updated_at', '<', $stale)->lazyById()->each(function (Message $message) use ($stale) {
                if (Message::whereKey($message->id)->where('automation_reply_state', DeliverAutomatedReplyJob::QUEUED)
                    ->where('updated_at', '<', $stale)->update(['updated_at' => now()])) {
                    DeliverAutomatedReplyJob::dispatch($message->id);
                }
            });

        Message::where('automation_reply_state', DeliverAutomatedReplyJob::SENDING)
            ->where('status', 'sending')->where('updated_at', '<', $stale)->lazyById()
            ->each(fn (Message $message) => DeliverAutomatedReplyJob::flagUncertain($message));

        Message::whereIn('automation_reply_state', [DeliverAutomatedReplyJob::SENDING, DeliverAutomatedReplyJob::AMBIGUOUS])
            ->whereIn('status', ['sent', 'delivered', 'read'])->lazyById()->each(function (Message $message) use ($incidents) {
                $message->update(['automation_reply_state' => DeliverAutomatedReplyJob::FINISHED, 'error_code' => null]);
                $incidents->resolve($message->conversation->empresa, "reply_delivery:{$message->id}");
            });

        Message::where('automation_reply_state', AutoRespondJob::PROCESSING)
            ->where('updated_at', '<', $stale)->lazyById()->each(function (Message $message) use ($stale, $incidents) {
                $hasReply = Message::where('reply_to_message_id', $message->id)->exists();
                $updated = Message::whereKey($message->id)->where('automation_reply_state', AutoRespondJob::PROCESSING)
                    ->where('updated_at', '<', $stale)
                    ->update(['automation_reply_state' => $hasReply ? AutoRespondJob::PROCESSED : AutoRespondJob::UNCERTAIN]);
                if ($updated && !$hasReply) {
                    $incidents->open($message->conversation->empresa, "reply_processing:{$message->id}", [
                        'message_id' => $message->id, 'conversation_id' => $message->conversation_id,
                    ]);
                }
            });

        return self::SUCCESS;
    }
}
