<?php

namespace App\Services\Agenda;

use Carbon\CarbonImmutable;
use DateInterval;
use DateTimeZone;
use UnexpectedValueException;

/**
 * The busy periods of an iCalendar (RFC 5545) feed within a window: what Google Calendar, Outlook
 * and iCloud publish, recurring events included. Only times are returned, never what the events
 * are. A feed or a recurrence rule it can't read exactly throws: a guess could double book.
 */
class IcsBusyReader
{
    private const WEEKDAYS = ['MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7];

    private const RULE_PARTS = ['FREQ', 'INTERVAL', 'COUNT', 'UNTIL', 'BYDAY', 'BYMONTHDAY', 'BYMONTH', 'BYSETPOS', 'WKST'];

    /** Guards against a series that starts absurdly far in the past. */
    private const MAX_DAYS_WALKED = 40000;

    /**
     * @param  string  $timezone  for all-day events and times written without a zone
     * @param  ?string  $owner  e-mail of the calendar's person: events they declined don't count
     * @return list<array{CarbonImmutable, CarbonImmutable}> [start, end) in UTC
     */
    public function busy(string $ics, CarbonImmutable $from, CarbonImmutable $to, string $timezone, ?string $owner = null): array
    {
        $events = $this->events($ics);
        $zone = new DateTimeZone($timezone);

        // Occurrences replaced by an event of their own (moved or cancelled).
        $replaced = [];
        foreach ($events as $event) {
            if (isset($event['RECURRENCE-ID'])) {
                [$params, $value] = $event['RECURRENCE-ID'][0];
                if (isset($params['RANGE'])) {
                    throw new UnexpectedValueException('RECURRENCE-ID with RANGE');
                }
                $replaced[$this->value($event, 'UID')][$this->time($params, $value, $zone)->getTimestamp()] = true;
            }
        }

        $busy = [];
        foreach ($events as $event) {
            $uid = $this->value($event, 'UID');
            // Our own meetings: the database is the source of truth for them.
            if (preg_match('/^meeting-\d+@/', (string) $uid) || !isset($event['DTSTART'])) {
                continue;
            }
            if (
                strtoupper((string) $this->value($event, 'STATUS')) === 'CANCELLED'
                || strtoupper((string) $this->value($event, 'TRANSP')) === 'TRANSPARENT'
                || $this->declined($event, $owner)
            ) {
                continue;
            }

            [$params, $value] = $event['DTSTART'][0];
            $start = $this->time($params, $value, $zone);
            $length = $this->length($event, $start, $zone);
            if ($length <= 0) {
                continue;
            }

            if (isset($event['RRULE']) && !isset($event['RECURRENCE-ID'])) {
                $starts = $this->occurrences($event['RRULE'][0][1], $start, $from->subSeconds($length), $to, $zone);
            } else {
                $starts = [$start];
            }
            foreach ($event['RDATE'] ?? [] as [$rParams, $list]) {
                foreach (explode(',', $list) as $item) {
                    $starts[] = $this->time($rParams, $item, $zone);
                }
            }

            $skipped = isset($event['RECURRENCE-ID']) ? [] : ($replaced[$uid] ?? []);
            foreach ($event['EXDATE'] ?? [] as [$exParams, $list]) {
                foreach (explode(',', $list) as $item) {
                    $skipped[$this->time($exParams, $item, $zone)->getTimestamp()] = true;
                }
            }

            foreach ($starts as $occurrence) {
                if (isset($skipped[$occurrence->getTimestamp()])) {
                    continue;
                }
                $end = $occurrence->addSeconds($length);
                if ($occurrence->lt($to) && $end->gt($from)) {
                    $busy[] = [$occurrence->utc(), $end->utc()];
                }
            }
        }

        return $busy;
    }

    /**
     * Each VEVENT as property => list of [parameters, value]. Alarms inside it are ignored.
     *
     * @return list<array<string, list<array{array<string, string>, string}>>>
     */
    private function events(string $ics): array
    {
        $text = preg_replace("/\r?\n[ \t]/", '', $ics);
        if (!str_contains($text, 'BEGIN:VCALENDAR') || !str_contains($text, 'END:VCALENDAR')) {
            throw new UnexpectedValueException('Not a complete iCalendar file');
        }

        $events = [];
        $event = null;
        $nested = 0;
        foreach (preg_split("/\r?\n/", $text) as $line) {
            if ($line === 'BEGIN:VEVENT') {
                $event = [];
            } elseif ($line === 'END:VEVENT') {
                if ($event !== null) {
                    $events[] = $event;
                }
                $event = null;
            } elseif ($event === null) {
                continue;
            } elseif (str_starts_with($line, 'BEGIN:')) {
                $nested++;
            } elseif (str_starts_with($line, 'END:')) {
                $nested--;
            } elseif ($nested === 0 && preg_match('/^([A-Za-z0-9-]+)((?:;[^=;:]+=(?:"[^"]*"|[^;:]*))*):(.*)$/', $line, $m)) {
                preg_match_all('/;([^=;:]+)=("[^"]*"|[^;:]*)/', $m[2], $pairs, PREG_SET_ORDER);
                $params = [];
                foreach ($pairs as $pair) {
                    $params[strtoupper($pair[1])] = trim($pair[2], '"');
                }
                $event[strtoupper($m[1])][] = [$params, trim($m[3])];
            }
        }

        return $events;
    }

    private function value(array $event, string $name): ?string
    {
        return $event[$name][0][1] ?? null;
    }

    private function declined(array $event, ?string $owner): bool
    {
        if (!$owner) {
            return false;
        }

        foreach ($event['ATTENDEE'] ?? [] as [$params, $value]) {
            if (strcasecmp($value, "mailto:{$owner}") === 0 && strtoupper($params['PARTSTAT'] ?? '') === 'DECLINED') {
                return true;
            }
        }

        return false;
    }

    private function time(array $params, string $value, DateTimeZone $default): CarbonImmutable
    {
        if (!preg_match('/^(\d{4})(\d{2})(\d{2})(?:T(\d{2})(\d{2})(\d{2})(Z)?)?$/', trim($value), $m)) {
            throw new UnexpectedValueException("Unreadable date: {$value}");
        }

        $zone = $default;
        if (($m[7] ?? '') === 'Z') {
            $zone = new DateTimeZone('UTC');
        } elseif (isset($params['TZID'])) {
            $zone = $this->zone($params['TZID']);
        }

        return CarbonImmutable::create((int) $m[1], (int) $m[2], (int) $m[3], (int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0), $zone);
    }

    private function zone(string $id): DateTimeZone
    {
        try {
            return new DateTimeZone($id);
        } catch (\Exception) {
            // Outlook writes Windows names ("E. South America Standard Time").
            $iana = class_exists(\IntlTimeZone::class) ? \IntlTimeZone::getIDForWindowsID($id) : false;
            if (!$iana) {
                throw new UnexpectedValueException("Unknown time zone: {$id}");
            }

            return new DateTimeZone($iana);
        }
    }

    /** Seconds the event lasts. */
    private function length(array $event, CarbonImmutable $start, DateTimeZone $zone): int
    {
        if (isset($event['DTEND'])) {
            [$params, $value] = $event['DTEND'][0];

            return $this->time($params, $value, $zone)->getTimestamp() - $start->getTimestamp();
        }

        if ($duration = $this->value($event, 'DURATION')) {
            return $start->add(new DateInterval(ltrim($duration, '+')))->getTimestamp() - $start->getTimestamp();
        }

        // An all-day event without an end takes its day.
        return strlen($event['DTSTART'][0][1]) === 8 ? 86400 : 0;
    }

    /**
     * Starts of a recurring event up to $to, walking day by day and keeping the days the rule
     * matches. COUNT is counted from the first one; without it the walk begins near $from.
     *
     * @return list<CarbonImmutable>
     */
    private function occurrences(string $rrule, CarbonImmutable $start, CarbonImmutable $from, CarbonImmutable $to, DateTimeZone $zone): array
    {
        $rule = [];
        foreach (explode(';', strtoupper(trim($rrule, ';'))) as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $rule[$key] = $value;
        }

        $freq = $rule['FREQ'] ?? '';
        if (array_diff(array_keys($rule), self::RULE_PARTS) !== [] || !in_array($freq, ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true)) {
            throw new UnexpectedValueException("Unsupported recurrence: {$rrule}");
        }

        $interval = max(1, (int) ($rule['INTERVAL'] ?? 1));
        $count = isset($rule['COUNT']) ? (int) $rule['COUNT'] : null;
        $until = isset($rule['UNTIL']) ? $this->time([], $rule['UNTIL'], $start->getTimezone()) : null;
        // A date-only UNTIL includes that whole day.
        if ($until && strlen($rule['UNTIL']) === 8) {
            $until = $until->endOfDay();
        }
        $wkst = self::WEEKDAYS[$rule['WKST'] ?? 'MO'] ?? 1;
        $months = isset($rule['BYMONTH']) ? array_map('intval', explode(',', $rule['BYMONTH'])) : null;
        $monthDays = isset($rule['BYMONTHDAY']) ? array_map('intval', explode(',', $rule['BYMONTHDAY'])) : null;
        $positions = isset($rule['BYSETPOS']) ? array_map('intval', explode(',', $rule['BYSETPOS'])) : null;
        $days = null;
        foreach (isset($rule['BYDAY']) ? explode(',', $rule['BYDAY']) : [] as $item) {
            if (!preg_match('/^([+-]?\d+)?(MO|TU|WE|TH|FR|SA|SU)$/', $item, $m)) {
                throw new UnexpectedValueException("Unsupported recurrence: {$rrule}");
            }
            $days[] = [(int) $m[1], self::WEEKDAYS[$m[2]]];
        }

        $byMonth = in_array($freq, ['MONTHLY', 'YEARLY'], true);
        $ordinal = array_filter($days ?? [], fn (array $d) => $d[0] !== 0) !== [];
        if (
            ($positions !== null && !$byMonth)
            || ($ordinal && !$byMonth)
            // An ordinal weekday of the whole year.
            || ($ordinal && $freq === 'YEARLY' && $months === null)
        ) {
            throw new UnexpectedValueException("Unsupported recurrence: {$rrule}");
        }

        if ($freq === 'WEEKLY') {
            $days ??= [[0, $start->dayOfWeekIso]];
        }
        if ($freq === 'MONTHLY' && $days === null) {
            $monthDays ??= [$start->day];
        }
        if ($freq === 'YEARLY') {
            if ($days === null) {
                $months ??= [$start->month];
                $monthDays ??= [$start->day];
            } else {
                $months ??= range(1, 12);
            }
        }

        $matches = function (CarbonImmutable $day) use ($days, $monthDays): bool {
            if ($monthDays !== null && !in_array($day->day, $monthDays, true) && !in_array($day->day - $day->daysInMonth - 1, $monthDays, true)) {
                return false;
            }
            if ($days === null) {
                return true;
            }
            foreach ($days as [$nth, $weekday]) {
                if (
                    $day->dayOfWeekIso === $weekday
                    && ($nth === 0
                        || ($nth > 0 && intdiv($day->day - 1, 7) + 1 === $nth)
                        || ($nth < 0 && intdiv($day->daysInMonth - $day->day, 7) + 1 === -$nth))
                ) {
                    return true;
                }
            }

            return false;
        };

        $first = $start->startOfDay();
        $weekStart = fn (CarbonImmutable $d) => $d->subDays(($d->dayOfWeekIso - $wkst + 7) % 7);
        $firstWeek = $weekStart($first);

        $day = $first;
        if ($count === null && $from->gt($start)) {
            $day = $from->setTimezone($start->getTimezone())->startOfDay()->subDay();
            $day = $day->lt($first) ? $first : $day;
        }

        $starts = [];
        $found = 0;
        $sets = [];
        for ($walked = 0; $walked < self::MAX_DAYS_WALKED; $walked++, $day = $day->addDay()) {
            $at = $day->setTime($start->hour, $start->minute, $start->second);
            // The first instance is the event itself, whether or not the rule describes it.
            $isFirst = $day->equalTo($first);
            if ($at->gt($to) || ($until && $at->gt($until)) || ($count !== null && $found >= $count)) {
                return $starts;
            }

            $inPeriod = match ($freq) {
                'DAILY'   => (int) round($first->diffInDays($day)) % $interval === 0,
                'WEEKLY'  => intdiv((int) round($firstWeek->diffInDays($weekStart($day))), 7) % $interval === 0,
                'MONTHLY' => (($day->year - $first->year) * 12 + $day->month - $first->month) % $interval === 0,
                'YEARLY'  => ($day->year - $first->year) % $interval === 0,
            };
            $hit = $inPeriod && ($months === null || in_array($day->month, $months, true)) && $matches($day);

            if ($hit && $positions !== null) {
                $key = $day->format('Y-m');
                if (!isset($sets[$key])) {
                    $set = [];
                    for ($d = $day->startOfMonth(); $d->month === $day->month; $d = $d->addDay()) {
                        if ($matches($d)) {
                            $set[] = $d->day;
                        }
                    }
                    $sets[$key] = array_map(fn (int $p) => $set[$p > 0 ? $p - 1 : count($set) + $p] ?? 0, $positions);
                }
                $hit = in_array($day->day, $sets[$key], true);
            }

            if ($hit || $isFirst) {
                $found++;
                $starts[] = $at;
            }
        }

        throw new UnexpectedValueException("Recurrence too long: {$rrule}");
    }
}
