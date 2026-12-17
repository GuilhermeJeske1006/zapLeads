<?php

namespace App\Services\Agenda;

use App\Models\Meeting;
use App\Models\MeetingReminderLog;
use App\Services\LeadMessenger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * WhatsApp reminders before a meeting (meetings:remind, every 15 min): one in the day before, at a
 * decent hour in the empresa's timezone, and one about an hour before, with the Meet link when the
 * calendar gave one. Each is claimed once per meeting version ("meeting:{id}:v{versao}:{24h|1h}"),
 * so a moved meeting is reminded again and two runs never send the same one.
 */
class MeetingReminder
{
    private const SEND_BETWEEN = [8, 20];

    /** Lead time => [from, to] minutes before the start, minimum age of the booking in minutes. */
    private const LEADS = [
        '24h' => [60, 24 * 60, 120],
        '1h'  => [30, 75, 30],
    ];

    /** No "starting soon" right after the day-before reminder. */
    private const QUIET_MINUTES = 180;

    public function __construct(
        private readonly LeadMessenger $messenger,
        private readonly AvailabilityService $availability,
    ) {}

    /** @return int reminders queued */
    public function sendDue(): int
    {
        $sent = 0;
        foreach (self::LEADS as $lead => [$from, $to, $age]) {
            $due = Meeting::scheduled()
                ->whereBetween('starts_at', [now()->addMinutes($from), now()->addMinutes($to)])
                ->where('created_at', '<', now()->subMinutes($age))
                ->when($lead === '24h', fn (Builder $q) => $q->whereNull('reminder_sent_at'))
                ->with(['lead', 'empresa', 'conversation'])
                ->get();

            foreach ($due as $meeting) {
                $sent += (int) $this->remind($meeting, $lead);
            }
        }

        return $sent;
    }

    private function remind(Meeting $meeting, string $lead): bool
    {
        $empresa = $meeting->empresa;
        $contact = $meeting->lead;
        if (!$contact || !$empresa || $empresa->operacao_pausada_at) {
            return false;
        }
        $hour = CarbonImmutable::now($empresa->timezone ?: config('app.timezone'))->hour;
        if ($lead === '24h' && ($hour < self::SEND_BETWEEN[0] || $hour >= self::SEND_BETWEEN[1])) {
            return false;
        }
        if ($lead === '1h' && MeetingReminderLog::where('meeting_id', $meeting->id)->where('created_at', '>', now()->subMinutes(self::QUIET_MINUTES))->exists()) {
            return false;
        }

        // Claimed before sending, so overlapping runs can't send it twice.
        $key = "meeting:{$meeting->id}:v" . max(1, (int) $meeting->versao) . ":{$lead}";
        if (MeetingReminderLog::insertOrIgnore(['meeting_id' => $meeting->id, 'chave' => $key, 'created_at' => now(), 'updated_at' => now()]) === 0) {
            return false;
        }
        if ($lead === '24h') {
            Meeting::whereKey($meeting->id)->update(['reminder_sent_at' => now()]);
        }

        $locale = $empresa->locale ?: 'pt_BR';
        $text = __($lead === '1h' ? 'messages.meeting_reminder_soon' : 'messages.meeting_reminder', [
            'empresa' => (string) $empresa->nome,
            'quando'  => $this->availability->label($empresa, $meeting->starts_at),
            'hora'    => $meeting->starts_at->copy()->setTimezone($empresa->timezone ?: config('app.timezone'))->format('H:i'),
        ], $locale);
        if ($meeting->conferencia_url) {
            $text .= ' ' . __('messages.meeting_reminder_link', ['link' => $meeting->conferencia_url], $locale);
        }

        $outcome = $this->messenger->send($contact, $text, conversation: $meeting->conversation, beforeDispatch: fn ($message) => $message->update(['meeting_id' => $meeting->id]), purpose: 'meeting_reminder');
        MeetingReminderLog::where('chave', $key)->update(['resultado' => mb_substr((string) $outcome, 0, 20)]);
        if ($outcome === LeadMessenger::NO_CHANNEL) {
            // The number may be linked again before the meeting.
            MeetingReminderLog::where('chave', $key)->delete();
            if ($lead === '24h') {
                Meeting::whereKey($meeting->id)->update(['reminder_sent_at' => null]);
            }
        }

        return in_array($outcome, [LeadMessenger::SENT, LeadMessenger::TEMPLATE], true);
    }
}
