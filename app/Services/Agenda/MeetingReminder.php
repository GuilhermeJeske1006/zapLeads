<?php

namespace App\Services\Agenda;

use App\Models\Meeting;
use App\Services\LeadMessenger;
use Carbon\CarbonImmutable;

/**
 * One WhatsApp reminder in the day before a meeting, at a decent hour in the empresa's timezone
 * (meetings:remind). A meeting booked less than two hours ago doesn't need one.
 */
class MeetingReminder
{
    private const HOURS_BEFORE = 24;

    private const SEND_BETWEEN = [8, 20];

    public function __construct(
        private readonly LeadMessenger $messenger,
        private readonly AvailabilityService $availability,
    ) {}

    /** @return int reminders queued */
    public function sendDue(): int
    {
        $sent = 0;

        $due = Meeting::scheduled()
            ->whereNull('reminder_sent_at')
            ->whereBetween('starts_at', [now()->addHour(), now()->addHours(self::HOURS_BEFORE)])
            ->where('created_at', '<', now()->subHours(2))
            ->with(['lead', 'empresa', 'conversation'])
            ->get();

        foreach ($due as $meeting) {
            $empresa = $meeting->empresa;
            $lead = $meeting->lead;
            $hour = CarbonImmutable::now($empresa->timezone ?: config('app.timezone'))->hour;
            if (!$lead || $empresa->operacao_pausada_at || $hour < self::SEND_BETWEEN[0] || $hour >= self::SEND_BETWEEN[1]) {
                continue;
            }

            // Claimed before sending, so overlapping runs can't send it twice.
            if (Meeting::whereKey($meeting->id)->whereNull('reminder_sent_at')->update(['reminder_sent_at' => now()]) === 0) {
                continue;
            }
            $meeting->reminder_sent_at = now();
            $meeting->syncOriginalAttribute('reminder_sent_at');

            $text = __('messages.meeting_reminder', [
                'empresa' => (string) $empresa->nome,
                'quando'  => $this->availability->label($empresa, $meeting->starts_at),
            ], $empresa->locale ?: 'pt_BR');

            $outcome = $this->messenger->send($lead, $text, conversation: $meeting->conversation, beforeDispatch: fn ($message) => $message->update(['meeting_id' => $meeting->id]), purpose: 'meeting_reminder');
            if (in_array($outcome, [LeadMessenger::SENT, LeadMessenger::TEMPLATE], true)) {
                $sent++;
            } elseif ($outcome === LeadMessenger::NO_CHANNEL) {
                // The number may be linked again before the meeting.
                $meeting->update(['reminder_sent_at' => null]);
            }
        }

        return $sent;
    }
}
