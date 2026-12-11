<?php

namespace App\Notifications;

use App\Models\Meeting;
use App\Services\Agenda\AvailabilityService;
use App\Services\Agenda\IcsCalendar;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/** The calendar invitation (or its cancellation) for the seller who takes a meeting. */
class SellerMeetingInvite extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $meetingId,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** The lead may have been deleted while this waited in the queue. */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        return Meeting::whereKey($this->meetingId)->exists();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $meeting = Meeting::with('lead', 'empresa', 'seller')->findOrFail($this->meetingId);
        $cancelled = $meeting->status === Meeting::CANCELLED;
        $key = $cancelled ? 'cancel' : 'invite';
        $dados = [
            'nome'   => self::plain((string) $meeting->lead?->nome),
            'quando' => app(AvailabilityService::class)->label($meeting->empresa, $meeting->starts_at),
        ];
        $address = (string) $meeting->seller?->email;

        return (new MailMessage)
            ->subject(__("sellers.{$key}_subject", $dados))
            ->greeting(__('messages.mail_greeting', ['nome' => self::plain((string) $meeting->seller?->nome)]))
            ->line(__("sellers.{$key}_line", $dados))
            ->line(__('messages.prospect_mail_phone', ['telefone' => self::plain((string) ($meeting->lead?->telefone_e164 ?? $meeting->lead?->telefone))]))
            ->salutation(__('messages.mail_salutation', ['app' => config('app.name')]))
            ->attachData(
                app(IcsCalendar::class)->render([$meeting], attendee: $address),
                'reuniao.ics',
                ['mime' => 'text/calendar; method=' . ($cancelled ? 'CANCEL' : 'REQUEST')],
            );
    }

    /** Names come from third parties and the mail is rendered as Markdown. */
    private static function plain(string $text): string
    {
        $text = preg_replace(['~\b(?:https?://|www\.)\S+~iu', '~[\[\]()<>*_`#|\\\\]~u', '~\s+~u'], ['', '', ' '], $text);

        return Str::limit(trim($text), 120);
    }
}
