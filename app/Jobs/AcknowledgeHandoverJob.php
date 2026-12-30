<?php

namespace App\Jobs;

use App\Models\Message;
use App\Services\Prospecting\ProspectingHandoff;
use App\Services\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** The contact wrote again while waiting for the person they were passed to. */
class AcknowledgeHandoverJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $messageId) {}

    public function handle(ProspectingHandoff $handoff, TenantContext $tenants): void
    {
        $message = Message::find($this->messageId);
        $empresa = $message?->conversation?->empresa;
        if (!$empresa || $message->conversation->whatsappChannel?->isManual()) {
            return;
        }

        $tenants->runAs($empresa, fn () => $handoff->acknowledgeWaiting($message));
    }
}
