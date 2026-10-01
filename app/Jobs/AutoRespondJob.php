<?php

namespace App\Jobs;

use App\Models\Conversation;
use App\Models\Message;
use App\Services\AIService;
use App\Services\WhatsAppService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class AutoRespondJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(
        private Conversation $conversation,
        private string $incomingText,
    ) {}

    public function handle(AIService $ai, WhatsAppService $whatsApp): void
    {
        $empresa = $this->conversation->empresa;

        // The contact may have opted out since the message that triggered this.
        if (!$empresa?->bot_ativo || $this->conversation->status === 'blocked') {
            return;
        }

        $aiResponse = $ai->gerarMensagem($this->conversation, $this->incomingText);

        if (empty($aiResponse)) {
            return;
        }

        $message = Message::create([
            'conversation_id' => $this->conversation->id,
            'sender'          => 'user',
            'message'         => $aiResponse,
            'type'            => 'text',
            'status'          => 'sending',
            'ai_generated'    => true,
        ]);

        $channel = $this->conversation->whatsappChannel;

        $result = $whatsApp->sendTextMessage(
            $this->conversation->telefone,
            $aiResponse,
            $this->conversation->empresa_id,
            $channel,
            $message,
        );

        if ($result['success'] ?? false) {
            $this->conversation->lead?->markApproached();

            $message->update(['twilio_message_sid' => $result['data']['sid'] ?: null]);
            $message->advanceStatus(WhatsAppService::localStatus($result['data']['status']));
        } else {
            $message->advanceStatus('failed', $result['code'] ?? null);
        }
    }
}
