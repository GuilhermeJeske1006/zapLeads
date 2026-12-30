<?php

namespace App\Notifications;

use App\Models\HandoffCase;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Nobody took a handover case in time (HandoffService::escalateDue). */
class HandoffUnattended extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly HandoffCase $case,
        public readonly string $reason,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $conversation = $this->case->conversation;
        $contact = ProspectNeedsYou::plain((string) ($this->case->lead?->nome ?: $conversation?->display_name));
        $phone = ProspectNeedsYou::plain((string) ($conversation?->telefone_e164 ?: $conversation?->telefone));

        return (new MailMessage)
            ->subject(__('handoff.unattended_mail_subject', ['protocolo' => $this->case->protocolo]))
            ->greeting(__('messages.mail_greeting', ['nome' => $notifiable->name]))
            ->line($this->reason)
            ->line(__('handoff.unattended_mail_contact', ['contato' => trim("{$contact} {$phone}")]))
            ->action(__('handoff.unattended_mail_button'), url('/atendimento/casos'))
            ->salutation(__('messages.mail_salutation', ['app' => config('app.name')]));
    }
}
