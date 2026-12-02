<?php

namespace App\Jobs;

use App\Models\Conversation;
use App\Models\Message;
use App\Services\AIService;
use App\Services\Prospecting\OutreachService;
use App\Services\Prospecting\ReplyPlaybook;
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

    public function handle(AIService $ai, WhatsAppService $whatsApp, OutreachService $outreach): void
    {
        $empresa = $this->conversation->empresa;

        // The contact may have opted out since the message that triggered this.
        if (!$empresa?->bot_ativo || $this->conversation->status === 'blocked') {
            return;
        }

        // A prospect: the conversation skill leads, and may tell us a meeting was agreed.
        if ($playbook = ReplyPlaybook::for($this->conversation)) {
            $reply = $ai->conduzirProspeccao($this->conversation, $playbook);

            // Recorded even if no text goes out: the contact already said yes.
            if ($reply && $reply['reuniao_quando'] !== null) {
                $outreach->bookMeeting($playbook['lead'], $reply['reuniao_quando']);
            }

            $aiResponse = $reply['mensagem'] ?? '';

            // Asked for a person, or the contact is left unanswered (failed or rejected reply).
            $unanswered = $aiResponse === '' && ($reply['etapa'] ?? null) !== 'automatica';
            if ($unanswered || ($reply['etapa'] ?? null) === 'humano') {
                $outreach->askForHuman($this->conversation, $playbook['lead']);
            }
        } else {
            $aiResponse = $ai->gerarMensagem($this->conversation, $this->incomingText);
        }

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

            $message->update(['provider_message_id' => $result['data']['id'] ?: null]);
            $message->advanceStatus(WhatsAppService::localStatus($result['data']['status']));
        } else {
            $message->advanceStatus('failed', $result['code'] ?? null);
        }
    }
}
