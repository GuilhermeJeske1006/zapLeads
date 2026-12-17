<?php

namespace App\Services\Agenda\Google;

use App\Models\CalendarConnection;
use App\Models\Empresa;
use App\Models\Seller;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Busy times of a connected Google calendar, the same way SellerCalendar reads iCal: reused for a
 * few minutes, read again when booking; a calendar that can't be read offers no time (null).
 */
class GoogleCalendarBusy
{
    private const STALE_MINUTES = 60;

    public function __construct(private readonly GoogleCalendarClient $client) {}

    /**
     * @return list<array{int, int}>|null [] without a connection; null when it can't be read now
     */
    public function busy(Empresa $empresa, ?Seller $seller, CarbonImmutable $until, bool $fresh = false): ?array
    {
        $connection = CalendarConnection::for($empresa, $seller);
        if ($connection === null) {
            return [];
        }

        $key = "google-busy:{$connection->id}";
        $cached = Cache::get($key);
        $age = $cached ? now()->getTimestamp() - $cached['at'] : null;
        $usable = fn (int $minutes) => $age !== null && $age <= $minutes * 60 && $cached['until'] >= $until->getTimestamp();
        if (!$fresh && $usable(max(1, (int) config('services.google_calendar.freebusy_minutes', 5)))) {
            return $cached['busy'];
        }

        try {
            $busy = $this->client->freeBusy($connection, CarbonImmutable::now()->subHour(), $until);
        } catch (CalendarException $e) {
            Log::warning('Google calendar busy times could not be read', ['connection_id' => $connection->id, 'reason' => $e->reason]);
            if ($connection->status !== CalendarConnection::REVOGADO) {
                $connection->update(['status' => CalendarConnection::ERRO, 'ultimo_erro' => mb_substr($e->reason, 0, 60)]);
            }

            return !$fresh && $usable(self::STALE_MINUTES) ? $cached['busy'] : null;
        }

        $connection->update(['status' => CalendarConnection::ATIVO, 'ultimo_erro' => null, 'freebusy_em' => now()]);
        // Times only: nothing about what the events are is kept.
        Cache::put($key, ['at' => now()->getTimestamp(), 'until' => $until->getTimestamp(), 'busy' => $busy], now()->addMinutes(self::STALE_MINUTES));

        return $busy;
    }

    public static function forget(CalendarConnection $connection): void
    {
        Cache::forget("google-busy:{$connection->id}");
    }
}
