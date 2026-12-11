<?php

namespace App\Jobs;

use App\Models\Conversation;
use App\Models\Message;
use App\Services\Agenda\AvailabilityService;
use App\Services\Agenda\MeetingService;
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

    /** Bot replies to one conversation in 24h: past this, two bots may be talking to each other. */
    public const DAILY_LIMIT = 15;

    public function __construct(
        private Conversation $conversation,
        private string $incomingText,
        private ?int $messageId = null,
    ) {}

    public function handle(AIService $ai, WhatsAppService $whatsApp, OutreachService $outreach, MeetingService $meetings, AvailabilityService $availability): void
    {
        $this->conversation->refresh()->unsetRelation('empresa');
        $empresa = $this->conversation->empresa;

        // The contact may have opted out since the message that triggered this.
        if (!$empresa?->bot_ativo || !$this->conversation->botMayReply()) {
            return;
        }

        // Messages sent in a burst get one answer, from the job of the last one.
        if ($this->messageId !== null && $this->conversation->messages()->where('sender', 'lead')->where('id', '>', $this->messageId)->exists()) {
            return;
        }

        $playbook = ReplyPlaybook::for($this->conversation);

        $sentToday = $this->conversation->messages()
            ->where('ai_generated', true)
            ->where('created_at', '>', now()->subDay())
            ->count();
        if ($sentToday >= self::DAILY_LIMIT) {
            if ($playbook) {
                $outreach->askForHuman($this->conversation, $playbook['lead']);
            }
            return;
        }

        // Set when this run asks for a person: its own message must not be held back by that.
        $handingOver = false;

        // A prospect: the conversation skill leads, and may tell us a meeting was agreed.
        if ($playbook) {
            $reply = $ai->conduzirProspeccao($this->conversation, $playbook);
            $aiResponse = $reply['mensagem'] ?? '';
            $lead = $playbook['lead'];

            // Recorded even if no text goes out: the contact already said yes.
            if ($reply && $reply['reuniao_inicio'] !== null && $playbook['agenda']) {
                $locale = $empresa->locale ?: 'pt_BR';
                $meeting = $meetings->book($lead, $reply['reuniao_inicio'], $this->conversation);
                if (!$meeting) {
                    // The time is gone or was never free: don't confirm what isn't booked.
                    $aiResponse = __('messages.meeting_time_unavailable', [], $locale);
                    $outreach->askForHuman($this->conversation, $lead);
                    $handingOver = true;
                } elseif ($aiResponse === '') {
                    // Booked, but the AI's text broke a rule: the contact still gets the confirmation.
                    $aiResponse = __('messages.meeting_confirmed', ['quando' => $availability->label($empresa, $meeting->starts_at)], $locale);
                }
            } elseif ($reply && $reply['reuniao_cancelada'] && $playbook['agenda']) {
                $meetings->cancelAll($lead);
            } elseif ($reply && ($reply['etapa'] ?? null) === 'agendada' && !$meetings->upcoming($lead)) {
                if ($reply['reuniao_quando'] !== null) {
                    $outreach->bookMeeting($lead, $reply['reuniao_quando']);
                }
                // With the agenda on, "agreed" without a bookable time must not read as confirmed.
                if ($playbook['agenda']) {
                    $aiResponse = __('messages.meeting_time_unavailable', [], $empresa->locale ?: 'pt_BR');
                    $outreach->askForHuman($this->conversation, $lead);
                    $handingOver = true;
                }
            }

            // Asked for a person, or the contact is left unanswered (failed or rejected reply).
            $unanswered = $aiResponse === '' && ($reply['etapa'] ?? null) !== 'automatica';
            if ($unanswered || ($reply['etapa'] ?? null) === 'humano') {
                $outreach->askForHuman($this->conversation, $lead);
                $handingOver = true;
            }
        } else {
            $aiResponse = $ai->gerarMensagem($this->conversation, $this->incomingText);
        }

        $this->conversation->refresh()->unsetRelation('empresa');
        if (empty($aiResponse) || !$this->conversation->botMayReply($handingOver) || !$this->conversation->empresa?->bot_ativo) {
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
