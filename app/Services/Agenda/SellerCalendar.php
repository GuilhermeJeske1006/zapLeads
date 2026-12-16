<?php

namespace App\Services\Agenda;

use App\Models\Seller;
use App\Support\Net\SafeHttp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * When a seller is busy elsewhere, from the iCal address of their calendar. Read at most every
 * FRESH_MINUTES (and again when booking); if it can't be read, the last good reading serves for
 * STALE_MINUTES for display. Final booking requires a fresh successful read.
 */
class SellerCalendar
{
    private const FRESH_MINUTES = 5;

    private const STALE_MINUTES = 60;

    /** After a failure, don't hold every request on the same broken address. */
    private const RETRY_MINUTES = 2;

    /** A calendar with years of history is a few MB. */
    private const MAX_BYTES = 8 * 1_048_576;

    public const UNREACHABLE = 'unreachable';

    public const INVALID = 'invalid';

    public function __construct(
        private readonly SafeHttp $http,
        private readonly IcsBusyReader $reader,
    ) {}

    /**
     * @return list<array{int, int}>|null [start, end) timestamps; null when unknown: don't offer
     */
    public function busy(Seller $seller, string $timezone, CarbonImmutable $until, bool $fresh = false): ?array
    {
        if (blank($seller->calendar_url)) {
            return [];
        }

        $key = 'seller-calendar:' . $seller->id . ':' . md5($seller->calendar_url);
        $cached = Cache::get($key);
        $age = $cached ? now()->getTimestamp() - $cached['at'] : null;

        $usable = fn (int $minutes) => $age !== null && $age <= $minutes * 60 && $cached['until'] >= $until->getTimestamp();
        if (!$fresh && $usable(self::FRESH_MINUTES)) {
            return $cached['busy'];
        }
        if (Cache::has("{$key}:failed") && !$fresh) {
            return $usable(self::STALE_MINUTES) ? $cached['busy'] : null;
        }

        [$busy, $error] = $this->read($seller, $timezone, $until);
        $seller->forceFill([
            'calendar_synced_at' => $error === null ? now() : $seller->calendar_synced_at,
            'calendar_error'     => $error,
        ])->save();

        if ($busy === null) {
            Cache::put("{$key}:failed", true, now()->addMinutes(self::RETRY_MINUTES));

            return !$fresh && $usable(self::STALE_MINUTES) ? $cached['busy'] : null;
        }

        Cache::forget("{$key}:failed");
        // Times only: nothing about what the events are is kept.
        Cache::put($key, ['at' => now()->getTimestamp(), 'until' => $until->getTimestamp(), 'busy' => $busy], now()->addMinutes(self::STALE_MINUTES));

        return $busy;
    }

    /** @return array{list<array{int, int}>|null, ?string} the busy periods, or why there are none */
    private function read(Seller $seller, string $timezone, CarbonImmutable $until): array
    {
        $url = preg_replace('~^webcals?://~i', 'https://', trim($seller->calendar_url));
        $response = $this->http->get($url, timeout: 10, maxBytes: self::MAX_BYTES);
        if ($response === null || $response['status'] !== 200) {
            return [null, self::UNREACHABLE];
        }

        try {
            $periods = $this->reader->busy($response['body'], CarbonImmutable::now()->subDay(), $until, $timezone, $seller->email);
        } catch (\Throwable $e) {
            // The address is a secret: only the seller's id goes to the log.
            Log::warning('Seller calendar could not be read', ['seller_id' => $seller->id, 'error' => $e->getMessage()]);

            return [null, self::INVALID];
        }

        return [array_map(fn (array $p) => [$p[0]->getTimestamp(), $p[1]->getTimestamp()], $periods), null];
    }
}
