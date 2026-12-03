<?php

namespace App\Services\Agenda;

use App\Models\Empresa;
use App\Models\Meeting;
use Carbon\CarbonImmutable;

/**
 * The times a meeting can be booked: the empresa's weekdays and hours (in its timezone), cut in
 * slots of the meeting's length, minus what is already booked and what is too soon.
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

    /** @return list<CarbonImmutable> free start times, soonest first, in the empresa's timezone */
    public function freeSlots(Empresa $empresa): array
    {
        $tz = $empresa->timezone ?: config('app.timezone');
        $now = CarbonImmutable::now($tz);
        $earliest = $now->addHours((int) $empresa->agenda_antecedencia_horas);
        $length = max(10, (int) $empresa->agenda_duracao);
        $days = array_map('intval', $empresa->agenda_dias ?? self::DEFAULT_DAYS);

        $booked = Meeting::scheduled()
            ->where('empresa_id', $empresa->id)
            ->where('ends_at', '>', now())
            ->get(['starts_at', 'ends_at']);

        $slots = [];
        for ($offset = 0; $offset <= (int) $empresa->agenda_horizonte_dias; $offset++) {
            $day = $now->startOfDay()->addDays($offset);
            if (!in_array($day->dayOfWeekIso, $days, true)) {
                continue;
            }

            $close = $day->setTimeFromTimeString($empresa->agenda_fim);
            for ($start = $day->setTimeFromTimeString($empresa->agenda_inicio); $start->addMinutes($length)->lte($close); $start = $start->addMinutes($length)) {
                $end = $start->addMinutes($length);
                if ($start->lt($earliest) || $booked->contains(fn (Meeting $m) => $m->starts_at->lt($end) && $m->ends_at->gt($start))) {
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
