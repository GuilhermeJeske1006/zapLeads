<?php

namespace App\Services\Agenda;

use App\Models\Empresa;
use App\Models\Meeting;
use App\Models\Seller;
use App\Services\Agenda\Google\GoogleCalendarBusy;
use Carbon\CarbonImmutable;

/**
 * The times a meeting can be booked: the empresa's weekdays and hours (in its timezone), cut in
 * slots of the meeting's length, minus what is already booked and what is too soon. With sellers,
 * a time is free while at least one of them has neither a meeting nor a calendar event in it.
 */
class AvailabilityService
{
    /** ISO weekdays used until the empresa picks its own. */
    public const DEFAULT_DAYS = [1, 2, 3, 4, 5];

    /** Most days with free times the AI is shown, to bound the prompt. */
    private const PROMPT_DAYS = 30;

    private const WEEKDAYS = [
        'pt_BR' => [1 => 'segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado', 'domingo'],
        'es'    => [1 => 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado', 'domingo'],
    ];

    public function __construct(
        private readonly SellerCalendar $calendar,
        private readonly GoogleCalendarBusy $google,
    ) {}

    /** @return list<CarbonImmutable> free start times, soonest first, in the empresa's timezone */
    public function freeSlots(Empresa $empresa): array
    {
        $sellers = $empresa->sellers()->active()->get();
        if ($sellers->isEmpty()) {
            // The empresa's own Google calendar, when connected: unreadable means no time is offered.
            $external = $this->google->busy($empresa, null, $this->until($empresa));
            if ($external === null) {
                return [];
            }
            $booked = $this->booked($empresa)->map(fn (Meeting $m) => [$m->starts_at->getTimestamp(), $m->ends_at->getTimestamp()])->all();
            $booked = [...$booked, ...$external];

            return $this->openSlots($empresa, fn (int $start, int $end) => !self::overlaps($booked, $start, $end));
        }

        $busy = $this->busyBySeller($empresa, $sellers);

        return $this->openSlots($empresa, function (int $start, int $end) use ($busy) {
            foreach ($busy as $periods) {
                if (!self::overlaps($periods, $start, $end)) {
                    return true;
                }
            }

            return false;
        });
    }

    /** Without sellers: the empresa's own connected calendar, read again now, is free at $start. */
    public function ownCalendarFree(Empresa $empresa, \DateTimeInterface $start): bool
    {
        $busy = $this->google->busy($empresa, null, $this->until($empresa), fresh: true);
        $from = $start->getTimestamp();

        return $busy !== null && !self::overlaps($busy, $from, $from + $this->length($empresa) * 60);
    }

    /**
     * The sellers who can take a meeting at $start, their calendars read again now.
     *
     * @return list<Seller>
     */
    public function freeSellers(Empresa $empresa, \DateTimeInterface $start): array
    {
        $sellers = $empresa->sellers()->active()->get();
        $from = $start->getTimestamp();
        $to = $from + $this->length($empresa) * 60;
        $busy = $this->busyBySeller($empresa, $sellers, fresh: true);

        return $sellers
            ->filter(fn (Seller $s) => isset($busy[$s->id]) && !self::overlaps($busy[$s->id], $from, $to))
            ->values()
            ->all();
    }

    /**
     * Busy periods of each seller: their meetings (and those with no seller, which could be
     * anyone's) plus their calendar. A seller whose calendar is unknown is left out.
     *
     * @return array<int, list<array{int, int}>>
     */
    private function busyBySeller(Empresa $empresa, \Illuminate\Support\Collection $sellers, bool $fresh = false): array
    {
        $tz = $empresa->timezone ?: config('app.timezone');
        $until = $this->until($empresa);
        $booked = $this->booked($empresa);

        $busy = [];
        foreach ($sellers as $seller) {
            $external = $this->calendar->busy($seller, $tz, $until, $fresh);
            $google = $this->google->busy($empresa, $seller, $until, $fresh);
            if ($external === null || $google === null) {
                continue;
            }
            $external = [...$external, ...$google];
            $own = $booked->filter(fn (Meeting $m) => $m->seller_id === null || $m->seller_id === $seller->id)
                ->map(fn (Meeting $m) => [$m->starts_at->getTimestamp(), $m->ends_at->getTimestamp()])
                ->values()->all();
            $busy[$seller->id] = [...$own, ...$external];
        }

        return $busy;
    }

    private function until(Empresa $empresa): CarbonImmutable
    {
        return CarbonImmutable::now($empresa->timezone ?: config('app.timezone'))->addDays((int) $empresa->agenda_horizonte_dias + 1)->endOfDay();
    }

    private function booked(Empresa $empresa): \Illuminate\Support\Collection
    {
        return Meeting::scheduled()
            ->where('empresa_id', $empresa->id)
            ->where('ends_at', '>', now())
            ->get(['starts_at', 'ends_at', 'seller_id']);
    }

    /** @param  list<array{int, int}>  $periods */
    private static function overlaps(array $periods, int $start, int $end): bool
    {
        foreach ($periods as [$from, $to]) {
            if ($from < $end && $to > $start) {
                return true;
            }
        }

        return false;
    }

    private function length(Empresa $empresa): int
    {
        return max(10, (int) $empresa->agenda_duracao);
    }

    /**
     * @param  \Closure(int, int): bool  $isFree  given the slot's start and end timestamps
     * @return list<CarbonImmutable>
     */
    private function openSlots(Empresa $empresa, \Closure $isFree): array
    {
        $tz = $empresa->timezone ?: config('app.timezone');
        $now = CarbonImmutable::now($tz);
        $earliest = $now->addHours((int) $empresa->agenda_antecedencia_horas);
        $length = $this->length($empresa);
        $days = array_map('intval', $empresa->agenda_dias ?? self::DEFAULT_DAYS);

        $slots = [];
        for ($offset = 0; $offset <= (int) $empresa->agenda_horizonte_dias; $offset++) {
            $day = $now->startOfDay()->addDays($offset);
            if (!in_array($day->dayOfWeekIso, $days, true)) {
                continue;
            }

            $close = $day->setTimeFromTimeString($empresa->agenda_fim);
            for ($start = $day->setTimeFromTimeString($empresa->agenda_inicio); $start->addMinutes($length)->lte($close); $start = $start->addMinutes($length)) {
                $end = $start->addMinutes($length);
                if ($start->lt($earliest) || !$isFree($start->getTimestamp(), $end->getTimestamp())) {
                    continue;
                }
                $slots[] = $start;
            }
        }

        return $slots;
    }

    /** The free slot written as "AAAA-MM-DD HH:MM" (empresa's timezone), or null if it isn't free. */
    public function find(Empresa $empresa, string $value): ?CarbonImmutable
    {
        foreach ($this->freeSlots($empresa) as $slot) {
            if ($slot->format('Y-m-d H:i') === trim($value)) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * The days with free times, one line per day, for the conversation's system prompt.
     *
     * @param  list<CarbonImmutable>  $slots  freeSlots()
     */
    public function describe(Empresa $empresa, array $slots): string
    {
        $byDay = [];
        foreach ($slots as $slot) {
            $byDay[$slot->format('Y-m-d')][] = $slot;
        }

        $lines = [];
        foreach (array_slice($byDay, 0, self::PROMPT_DAYS, true) as $date => $times) {
            $lines[] = sprintf(
                '%s (%s, %s): %s',
                $date,
                self::weekday($empresa, $times[0]),
                $times[0]->format('d/m'),
                self::ranges($times, max(10, (int) $empresa->agenda_duracao)),
            );
        }
        if (count($byDay) > self::PROMPT_DAYS) {
            $lines[] = 'Datas depois destas existem, mas quem combina é uma pessoa (etapa humano).';
        }

        return implode("\n", $lines);
    }

    /**
     * "09:00 a 11:30, 14:00": three or more starts one meeting apart become a range.
     *
     * @param  list<CarbonImmutable>  $times  one day's, in order
     */
    private static function ranges(array $times, int $minutes): string
    {
        $runs = [];
        foreach ($times as $time) {
            $last = array_key_last($runs);
            if ($last !== null && end($runs[$last])->addMinutes($minutes)->equalTo($time)) {
                $runs[$last][] = $time;
            } else {
                $runs[] = [$time];
            }
        }

        return implode(', ', array_map(
            fn (array $run) => count($run) < 3
                ? implode(', ', array_map(fn (CarbonImmutable $t) => $t->format('H:i'), $run))
                : $run[0]->format('H:i') . ' a ' . end($run)->format('H:i'),
            $runs,
        ));
    }

    /** "quinta, 03/12 às 15:00", in the empresa's language and timezone. */
    public function label(Empresa $empresa, \DateTimeInterface $at): string
    {
        $local = CarbonImmutable::instance($at)->setTimezone($empresa->timezone ?: config('app.timezone'));
        $glue = str_starts_with((string) $empresa->locale, 'es') ? ' a las ' : ' às ';

        return self::weekday($empresa, $local) . ', ' . $local->format('d/m') . $glue . $local->format('H:i');
    }

    /**
     * $message without the dates and times that are really free (or booked): a message may quote
     * them, while any other number still has to come from the data (OutreachMessageValidator).
     *
     * @param  list<\DateTimeInterface>  $times  in the empresa's timezone
     */
    public static function withoutTimes(string $message, array $times): string
    {
        $clock = $dates = [];
        foreach ($times as $time) {
            $clock[$time->format('G:i')] = true;
            $dates[$time->format('j/n')] = true;
            $dates[(string) (int) $time->format('j')] = true;
        }

        // 03/12, 3/12, 03/12/2026
        $message = preg_replace_callback(
            '~\b(\d{1,2})/(\d{1,2})(?:/\d{2,4})?\b~u',
            fn ($m) => isset($dates[(int) $m[1] . '/' . (int) $m[2]]) ? ' ' : $m[0],
            $message,
        );
        // dia 3, día 3
        $message = preg_replace_callback(
            '~\b(d[ií]a)\s+(\d{1,2})\b~iu',
            fn ($m) => isset($dates[(string) (int) $m[2]]) ? $m[1] : $m[0],
            $message,
        );
        // 15:00, 15h, 15h30, 15 hs, 15 horas
        $message = preg_replace_callback(
            '~\b(\d{1,2})\s?(?::(\d{2})|(?:horas|hrs|hs|h)(\d{2})?)(?![\p{L}\d])~iu',
            function ($m) use ($clock) {
                $minutes = ($m[2] ?? '') !== '' ? $m[2] : (($m[3] ?? '') !== '' ? $m[3] : '00');

                return isset($clock[(int) $m[1] . ':' . $minutes]) ? ' ' : $m[0];
            },
            $message,
        );

        // às 15, a las 15
        return preg_replace_callback(
            '~(?<![\p{L}])(às|as|a las)\s+(\d{1,2})(?![\d:h%])~iu',
            fn ($m) => isset($clock[(int) $m[2] . ':00']) ? $m[1] : $m[0],
            $message,
        );
    }

    private static function weekday(Empresa $empresa, \DateTimeInterface $at): string
    {
        $lang = str_starts_with((string) $empresa->locale, 'es') ? 'es' : 'pt_BR';

        return self::WEEKDAYS[$lang][(int) $at->format('N')];
    }
}
