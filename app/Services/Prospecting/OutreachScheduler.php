<?php

namespace App\Services\Prospecting;

use App\Models\OutreachDraft;
use App\Models\WhatsAppChannel;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * When the next prospect message may leave a channel: business hours in the empresa's timezone
 * (narrowed to the lead's own opening hours when Google gave them), a daily cap per channel and a
 * random gap between sends, so the number isn't flagged as a bot.
 */
class OutreachScheduler
{
    /** ISO weekday => [open, close]. Saturday morning only, never Sunday. */
    private const HOURS = [
        1 => ['09:00', '18:00'],
        2 => ['09:00', '18:00'],
        3 => ['09:00', '18:00'],
        4 => ['09:00', '18:00'],
        5 => ['09:00', '18:00'],
        6 => ['09:00', '12:00'],
    ];

    /** Fixed-date national holidays, "m-d"; Good Friday moves with Easter. */
    private const BR_HOLIDAYS = ['01-01', '04-21', '05-01', '09-07', '10-12', '11-02', '11-15', '11-20', '12-25'];

    /** Seconds between two sends on the same channel. */
    private const GAP = [45, 120];

    /**
     * The slot for the channel's next send, in the app timezone (what the database stores).
     *
     * @param array{periods?: array}|null $openingHours the lead's leads.horario_funcionamento (Google regularOpeningHours)
     * @param list<array{0: string, 1: string}> $avoidWindows peak-hour blackout ranges ["HH:MM", "HH:MM"] to skip (e.g. restaurant lunch rush)
     */
    public function nextSlot(WhatsAppChannel $channel, ?array $openingHours = null, ?int $excludeDraftId = null, array $avoidWindows = [], int $botDelaySeconds = 0): CarbonImmutable
    {
        $tz = $this->timezone($channel);
        $country = $channel->empresa?->country ?? 'BR';
        $windows = self::subtractWindows(self::windows($openingHours), $avoidWindows);

        $slot = CarbonImmutable::now($tz)->addSeconds($botDelaySeconds);
        $gap = max($botDelaySeconds, $this->gap());
        // Slots already taken, oldest first. A message booked far ahead doesn't push the ones for today behind it.
        $taken = $this->scheduled($channel)
            ->when($excludeDraftId, fn ($q) => $q->whereKeyNot($excludeDraftId))
            ->where('scheduled_for', '>', now()->subSeconds($gap))
            ->orderBy('scheduled_for')
            ->toBase() // the stored strings are in the app timezone
            ->pluck('scheduled_for')
            ->map(fn ($at) => CarbonImmutable::parse($at, config('app.timezone'))->setTimezone($tz));

        // Each full day or taken slot moves forward, so this ends.
        while (true) {
            $slot = $this->intoBusinessHours($slot, $windows, $country);

            if ($this->countOnDay($channel, $slot, $excludeDraftId) >= $this->dailyCap($channel, $slot)) {
                $slot = $slot->addDay()->startOfDay();
                continue;
            }
            $clash = $taken->first(fn (CarbonImmutable $at) => abs($at->getTimestamp() - $slot->getTimestamp()) < $gap);
            if (!$clash) {
                return $slot->setTimezone(config('app.timezone'));
            }

            $slot = $clash->addSeconds($gap);
        }
    }

    /**
     * How many first and follow-up messages the number may send that day: its daily limit, or less
     * while it warms up (config prospecting.warmup, counted in days it has sent or has booked).
     */
    public function dailyCap(WhatsAppChannel $channel, ?CarbonImmutable $day = null): int
    {
        $limit = max(1, (int) $channel->limite_diario_prospeccao);
        $ramp = config('prospecting.warmup', []);
        if (!$ramp) {
            return $limit;
        }

        $day ??= CarbonImmutable::now($this->timezone($channel));
        $sendingDays = (int) $this->scheduled($channel)
            ->where('scheduled_for', '<', $day->startOfDay()->setTimezone(config('app.timezone')))
            ->selectRaw('count(distinct date(scheduled_for)) as dias')
            ->value('dias');

        return isset($ramp[$sendingDays]) ? min($limit, max(1, $ramp[$sendingDays])) : $limit;
    }

    /** National holidays (Brazil only): nobody takes a cold message well on one. */
    public static function isHoliday(CarbonInterface $day, ?string $country = 'BR'): bool
    {
        if (($country ?? 'BR') !== 'BR') {
            return false;
        }
        if (in_array($day->format('m-d'), self::BR_HOLIDAYS, true)) {
            return true;
        }

        // Good Friday, two days before Easter (anonymous Gregorian computus).
        $y = $day->year;
        $a = $y % 19;
        [$b, $c] = [intdiv($y, 100), $y % 100];
        $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
        $n = $h + $l - 7 * intdiv($a + 11 * $h + 22 * $l, 451) + 114;
        $easter = CarbonImmutable::create($y, intdiv($n, 31), $n % 31 + 1);

        return $day->format('Y-m-d') === $easter->subDays(2)->format('Y-m-d');
    }

    /** Sends scheduled today on the channel, for the "18/30" counter. */
    public function usedToday(WhatsAppChannel $channel): int
    {
        return $this->countOnDay($channel, CarbonImmutable::now($this->timezone($channel)));
    }

    /** @param array<int, list<array{string, string}>> $windows ISO weekday => sorted [open, close] */
    private function intoBusinessHours(CarbonImmutable $at, array $windows, ?string $country): CarbonImmutable
    {
        while (true) {
            foreach (self::isHoliday($at, $country) ? [] : $windows[$at->dayOfWeekIso] ?? [] as [$open, $close]) {
                $opensAt = $at->setTimeFromTimeString($open);
                if ($at->lt($opensAt)) {
                    return $opensAt->addSeconds($this->gap());
                }
                if ($at->lt($at->setTimeFromTimeString($close))) {
                    return $at;
                }
            }

            $at = $at->addDay()->startOfDay();
        }
    }

    /**
     * Our business hours, intersected with the lead's opening hours when known. A lead whose hours
     * never meet ours (or open 24h, or unknown) gets our hours as they are.
     *
     * @return array<int, list<array{string, string}>>
     */
    private static function windows(?array $openingHours): array
    {
        $ours = array_map(fn (array $hours) => [$hours], self::HOURS);
        $theirs = self::leadWindows($openingHours['periods'] ?? []);
        if ($theirs === null) {
            return $ours;
        }

        $windows = [];
        foreach ($ours as $day => $dayWindows) {
            foreach ($dayWindows as [$open, $close]) {
                foreach ($theirs[$day] ?? [] as [$leadOpen, $leadClose]) {
                    $from = max($open, $leadOpen);
                    $to = min($close, $leadClose);
                    if ($from < $to) {
                        $windows[$day][] = [$from, $to];
                    }
                }
            }
            if (isset($windows[$day])) {
                sort($windows[$day]);
            }
        }

        return $windows !== [] ? $windows : $ours;
    }

    /**
     * Subtracts peak-hour blackout ranges from each day's allowed windows. Falls back to original
     * windows if subtracting would leave zero valid hours across the entire week.
     *
     * @param  array<int, list<array{string, string}>>  $windows
     * @param  list<array{0: string, 1: string}>  $avoid
     * @return array<int, list<array{string, string}>>
     */
    private static function subtractWindows(array $windows, array $avoid): array
    {
        if ($avoid === []) {
            return $windows;
        }

        $result = [];
        foreach ($windows as $day => $dayWindows) {
            $pieces = $dayWindows;
            foreach ($avoid as $block) {
                $bStart = $block[0] ?? null;
                $bEnd = $block[1] ?? null;
                if (!is_string($bStart) || !is_string($bEnd) || $bStart >= $bEnd) {
                    continue;
                }
                $nextPieces = [];
                foreach ($pieces as [$from, $to]) {
                    if ($bEnd <= $from || $bStart >= $to) {
                        $nextPieces[] = [$from, $to];
                        continue;
                    }
                    if ($bStart > $from) {
                        $nextPieces[] = [$from, $bStart];
                    }
                    if ($bEnd < $to) {
                        $nextPieces[] = [$bEnd, $to];
                    }
                }
                $pieces = $nextPieces;
            }
            if ($pieces !== []) {
                sort($pieces);
                $result[$day] = $pieces;
            }
        }

        return $result !== [] ? $result : $windows;
    }

    /**
     * Google periods ({open: {day 0=Sunday, hour, minute}, close: ...}) as ISO weekday => ["HH:MM", "HH:MM"].
     * Null when there's nothing to narrow by: no periods, or open around the clock (no close).
     *
     * @return array<int, list<array{string, string}>>|null
     */
    private static function leadWindows(array $periods): ?array
    {
        if ($periods === []) {
            return null;
        }

        $windows = [];
        foreach ($periods as $period) {
            if (!isset($period['open']['day'], $period['close'])) {
                return null;
            }

            $day = (int) $period['open']['day'] ?: 7;
            $open = sprintf('%02d:%02d', $period['open']['hour'] ?? 0, $period['open']['minute'] ?? 0);
            // A period that closes after midnight is cut at the end of its opening day.
            $close = ($period['close']['day'] ?? null) === $period['open']['day']
                ? sprintf('%02d:%02d', $period['close']['hour'] ?? 0, $period['close']['minute'] ?? 0)
                : '23:59';

            $windows[$day][] = [$open, $close];
        }

        return $windows;
    }

    private function countOnDay(WhatsAppChannel $channel, CarbonImmutable $day, ?int $excludeDraftId = null): int
    {
        $appTz = config('app.timezone');

        return $this->scheduled($channel)
            ->when($excludeDraftId, fn ($q) => $q->whereKeyNot($excludeDraftId))
            ->whereBetween('scheduled_for', [
                $day->startOfDay()->setTimezone($appTz),
                $day->endOfDay()->setTimezone($appTz),
            ])
            ->count();
    }

    private function scheduled(WhatsAppChannel $channel): Builder
    {
        return OutreachDraft::query()
            ->where('whatsapp_channel_id', $channel->id)
            ->whereIn('status', ['approved', 'sent'])
            ->whereNotNull('scheduled_for');
    }

    private function timezone(WhatsAppChannel $channel): string
    {
        return $channel->empresa?->timezone ?: config('app.timezone');
    }

    private function gap(): int
    {
        return random_int(...self::GAP);
    }
}
