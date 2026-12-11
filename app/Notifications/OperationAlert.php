<?php

namespace App\Notifications;

use App\Models\AutomationIncident;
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
        return (new MailMessage)
            ->subject(__('operations.alert_subject'))
            ->line(__("operations.incident_{$kind}"))
            ->action(__('operations.open_panel'), route('piloto.index'));
    }
}
