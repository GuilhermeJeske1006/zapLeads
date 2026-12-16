<?php

namespace App\Jobs;

use App\Models\Message;
use App\Services\InboundMessageService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Transcription (voice notes), opt-out check and bot for an inbound message, so the webhook never
 * waits on them. Encrypted: a voice note travels in the payload and is never written anywhere else.
 */
class ProcessInboundMessageJob implements ShouldQueue, ShouldBeEncrypted
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // A lost opt-out is worse than a confirmation sent twice.
    public int $tries = 3;
    public int $backoff = 10;
    public int $timeout = 120;

    public function __construct(
        public readonly int $messageId,
        /** @var array{base64: ?string, mime: string, seconds: int, media_id?: string, channel_id?: int}|null */
        public readonly ?array $audio = null,
        public readonly bool $dispatchAutoReply = true,
    ) {}

    public function handle(InboundMessageService $inbound): void
    {
        if ($message = Message::find($this->messageId)) {
            // First, so that an opt-out said out loud is honoured like a written one.
            if ($this->audio) {
                $inbound->transcribe($message, $this->audio);
            }

            $inbound->process($message, $this->dispatchAutoReply);
        }
    }
}
