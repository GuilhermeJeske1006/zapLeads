<?php

namespace App\Notifications;

use App\Models\Lead;
use App\Models\Meeting;
use App\Services\Agenda\AvailabilityService;
use App\Services\Agenda\IcsCalendar;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Tells the empresa's owner the bot got a prospect to a point that needs a person: a meeting was
 * agreed (its time still to be confirmed) or the conversation has to be taken over.
 */
class ProspectNeedsYou extends Notification implements ShouldQueue
{
    use Queueable;

    public const MEETING = 'meeting';

    public const HUMAN = 'human';

    /** A time is booked on the agenda (MeetingService), nothing left to confirm. */
    public const SCHEDULED = 'scheduled';

    public const CANCELLED = 'cancelled';

    /** The contact asked for no more messages with a meeting still booked: the owner decides. */
    public const OPT_OUT_MEETING = 'opt_out_meeting';

    public function __construct(
        public readonly Lead $lead,
        public readonly string $motivo,
        public readonly ?int $meetingId = null,
        /** The time the meeting had before it was moved. */
        public readonly ?string $antes = null,
        public readonly ?int $conversationId = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $booked = $this->meetingId ? Meeting::with('lead', 'empresa')->find($this->meetingId) : null;
        $quando = $booked
            ? app(AvailabilityService::class)->label($booked->empresa, $booked->starts_at)
            : (string) $this->lead->reuniao_quando;
        $dados = ['nome' => self::plain($this->lead->nome), 'quando' => self::plain($quando)];
        $meeting = $this->motivo !== self::HUMAN;

        $mail = (new MailMessage)
            ->subject(__("messages.prospect_{$this->motivo}_mail_subject", $dados))
            ->greeting(__('messages.mail_greeting', ['nome' => $notifiable->name]))
            ->line(__("messages.prospect_{$this->motivo}_mail_line", $dados))
            ->line(__('messages.prospect_mail_phone', ['telefone' => self::plain((string) ($this->lead->telefone_e164 ?? $this->lead->telefone))]))
            ->action(
                __($meeting ? 'messages.prospect_mail_open_lead' : 'messages.prospect_mail_open_chat'),
                $meeting
                    ? route('leads.index', ['busca' => $this->lead->nome])
                    : ($this->conversationId ? route('chat.index', ['conversation' => $this->conversationId]) : route('chat.index')),
            )
            ->salutation(__('messages.mail_salutation', ['app' => config('app.name')]));

        if ($this->motivo === self::SCHEDULED) {
            $brief = [
                'source' => $this->lead->external_source ?: $this->lead->source,
                'summary' => $this->lead->dossie['resumo'] ?? null,
                'hypothesis' => $this->lead->ai_insights['dor_provavel'] ?? null,
            ];
            foreach (array_filter($brief, fn ($value) => is_scalar($value) && trim((string) $value) !== '') as $key => $value) {
                $mail->line(__('operations.brief_'.$key).': '.self::plain((string) $value));
            }
            $recent = \App\Models\Message::whereHas('conversation', fn ($q) => $q->where('empresa_id', $this->lead->empresa_id)->where('lead_id', $this->lead->id))
                ->where('sender', 'lead')->whereNotNull('message')->latest('id')->limit(3)->pluck('message')->reverse();
            foreach ($recent as $text) {
                $mail->line(__('operations.brief_recent').': '.self::plain($text));
            }
        }

        if ($booked?->seller) {
            $mail->line(__('sellers.owner_mail_line', ['vendedor' => self::plain($booked->seller->nome)]));
        }

        // The old invite has no cancellation of its own: the owner removes it by hand.
        if ($this->antes !== null) {
            $mail->line(__('messages.prospect_scheduled_mail_moved', ['quando' => self::plain($this->antes)]));
        }

        if ($booked && $this->motivo === self::SCHEDULED) {
            $mail->attachData(app(IcsCalendar::class)->render([$booked]), 'reuniao.ics', ['mime' => 'text/calendar']);
        }

        return $mail;
    }

    /**
     * Names and times come from third parties and the mail is rendered as Markdown: no links or
     * formatting of theirs may end up in an e-mail we send.
     */
    public static function plain(string $text): string
    {
        $text = preg_replace(['~\b(?:https?://|www\.)\S+~iu', '~[\[\]()<>*_`#|\\\\]~u', '~\s+~u'], ['', '', ' '], $text);

        return Str::limit(trim($text), 120);
    }
}
