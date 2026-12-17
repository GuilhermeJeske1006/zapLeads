<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class OperationDigest extends Notification
{
    public function __construct(public readonly array $metrics) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject(__('operations.digest_subject', ['app' => config('app.name', 'FA labs')]));
        foreach ($this->metrics as $key => $value) {
            $mail->line(__('operations.metric_'.$key).': '.$value);
        }

        return $mail->action(__('operations.open_panel'), route('piloto.index'));
    }
}
