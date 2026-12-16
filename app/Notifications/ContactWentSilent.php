<?php

namespace App\Notifications;

use App\Models\Conversation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells the owner and the sellers that a contact stopped answering the bot. */
class ContactWentSilent extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $conversationId,
        public readonly int $minutos,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $conversation = Conversation::with('lead')->findOrFail($this->conversationId);
        $dados = [
            'nome'    => ProspectNeedsYou::plain((string) ($conversation->lead?->nome ?? $conversation->display_name)),
            'minutos' => $this->minutos,
        ];

        $mail = (new MailMessage)
            ->subject(__('silence.mail_subject', $dados))
            ->line(__('silence.mail_line', $dados))
            ->line(__('messages.prospect_mail_phone', ['telefone' => ProspectNeedsYou::plain((string) ($conversation->telefone_e164 ?? $conversation->telefone))]));

        $last = $conversation->messages()->where('sender', 'lead')->latest('id')->value('message');
        if ($last !== null) {
            $mail->line(__('silence.mail_last', ['texto' => ProspectNeedsYou::plain($last)]));
        }

        // Sellers have no account: only the owner can open the chat.
        if (isset($notifiable->name)) {
            $mail->greeting(__('messages.mail_greeting', ['nome' => $notifiable->name]))
                ->action(__('messages.prospect_mail_open_chat'), route('chat.index', ['conversation' => $this->conversationId]));
        }

        return $mail->salutation(__('messages.mail_salutation', ['app' => config('app.name')]));
    }
}
