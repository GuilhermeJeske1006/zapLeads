<?php

namespace App\Support\Net;

use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;

/**
 * A per-minute cap on calls to someone else's server, shared by every queue worker (it lives in
 * the cache): the public CNPJ APIs and each site we read.
 */
final class Throttle
{
    /**
     * Waits for a free slot (at most $maxWaitSeconds) and takes it. False when none came up: the
     * caller skips the call rather than go over the cap.
     */
    public static function attempt(string $key, int $perMinute, int $maxWaitSeconds = 10): bool
    {
        $key = 'throttle:' . $key;
        $waited = 0;

        while (RateLimiter::tooManyAttempts($key, $perMinute)) {
            $wait = max(1, RateLimiter::availableIn($key));
            if ($waited + $wait > $maxWaitSeconds) {
                return false;
            }
            Sleep::for($wait)->seconds();
            $waited += $wait;
        }

        RateLimiter::hit($key, 60);

        return true;
    }
}
