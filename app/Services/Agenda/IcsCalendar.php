<?php

namespace App\Services\Agenda;

use App\Models\Meeting;
use Carbon\CarbonImmutable;

/** Meetings as iCalendar (RFC 5545), for the e-mail attachment and the subscription feed. */
class IcsCalendar
{
    /**
     * @param  iterable<Meeting>  $meetings  with their lead
     * @param  ?string  $attendee  e-mail the file is an invitation (or its cancellation) for
     */
    public function render(iterable $meetings, ?string $name = null, ?string $attendee = null): string
    {
        $meetings = collect($meetings);
        $cancelling = $attendee !== null && $meetings->every(fn (Meeting $m) => $m->status === Meeting::CANCELLED);
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//' . self::escape((string) config('app.name')) . '//Agenda//PT',
            'CALSCALE:GREGORIAN',
            'METHOD:' . ($attendee === null ? 'PUBLISH' : ($cancelling ? 'CANCEL' : 'REQUEST')),
        ];
        if ($name !== null) {
            $lines[] = 'X-WR-CALNAME:' . self::escape($name);
        }

        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost';

        foreach ($meetings as $meeting) {
            $lead = $meeting->lead;
            $phone = $lead?->telefone_e164 ?? $lead?->telefone;

            array_push(
                $lines,
                'BEGIN:VEVENT',
                "UID:meeting-{$meeting->id}@{$host}",
                'DTSTAMP:' . self::utc($meeting->updated_at ?? now()),
                'DTSTART:' . self::utc($meeting->starts_at),
                'DTEND:' . self::utc($meeting->ends_at),
                'SUMMARY:' . self::escape(__('messages.meeting_ics_summary', ['nome' => (string) $lead?->nome]) . ($attendee === null && $meeting->seller ? " ({$meeting->seller->nome})" : '')),
                'DESCRIPTION:' . self::escape(trim(__('messages.meeting_ics_phone', ['telefone' => (string) $phone]))),
                'STATUS:' . ($meeting->status === Meeting::CANCELLED ? 'CANCELLED' : 'CONFIRMED'),
            );
            // An address that breaks the line would start a property of its own.
            if ($attendee !== null && filter_var($attendee, FILTER_VALIDATE_EMAIL)) {
                array_push(
                    $lines,
                    'SEQUENCE:' . ($cancelling ? 1 : 0),
                    'ORGANIZER:mailto:' . config('mail.from.address'),
                    "ATTENDEE;RSVP=FALSE:mailto:{$attendee}",
                );
            }
            $lines[] = 'END:VEVENT';
        }

        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(self::fold(...), $lines)) . "\r\n";
    }

    private static function utc(\DateTimeInterface $at): string
    {
        return CarbonImmutable::instance($at)->setTimezone('UTC')->format('Ymd\THis\Z');
    }

    /** Lead names come from third parties: a line break in one must not start a new property. */
    private static function escape(string $text): string
    {
        $text = preg_replace('/[\x00-\x09\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $text);

        return str_replace(['\\', "\r\n", "\r", "\n", ';', ','], ['\\\\', '\\n', '\\n', '\\n', '\;', '\,'], $text);
    }

    /** Lines longer than 75 octets continue on the next one, after a space, never inside a character. */
    private static function fold(string $line): string
    {
        $parts = [];
        $limit = 75;
        while (strlen($line) > $limit) {
            $part = mb_strcut($line, 0, $limit, 'UTF-8');
            $parts[] = $part;
            $line = substr($line, strlen($part));
            $limit = 74;
        }
        $parts[] = $line;

        return implode("\r\n ", $parts);
    }
}
