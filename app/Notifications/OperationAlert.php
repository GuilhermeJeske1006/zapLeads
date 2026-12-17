<?php

namespace App\Notifications;

use App\Models\AutomationIncident;
use App\Models\Conversation;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Synchronous on purpose: a stalled queue must not hide its own alert. */
class OperationAlert extends Notification
{
    public function __construct(public readonly AutomationIncident $incident) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $kind = explode(':', $this->incident->key, 2)[0];
        $mail = (new MailMessage)
            ->subject(__('operations.alert_subject', ['app' => config('app.name', 'FA labs')]))
            ->line(__("operations.incident_{$kind}"));

        $conversationId = (int) ($this->incident->details['conversation_id'] ?? 0);
        if ($kind === 'human' && $conversationId > 0) {
            $conversation = Conversation::with('lead')
                ->where('empresa_id', $this->incident->empresa_id)
                ->find($conversationId);
            if ($conversation) {
                $name = ProspectNeedsYou::plain((string) ($conversation->lead?->nome ?: $conversation->display_name));
                $phone = ProspectNeedsYou::plain((string) ($conversation->telefone_e164 ?: $conversation->telefone));
                $mail->line(__('operations.incident_human_contact', ['nome' => $name, 'telefone' => $phone]));
            }

            return $mail->action(__('messages.prospect_mail_open_chat'), route('chat.index', ['conversation' => $conversationId]));
        }

        return $mail->action(__('operations.open_panel'), route('piloto.index'));
    }
}
