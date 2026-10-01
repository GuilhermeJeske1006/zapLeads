<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects webhook calls not signed with our wuapi endpoint secret. Without it anyone could post
 * fake inbound messages: create conversations, force opt-outs or make the bot reply from a
 * tenant's number. There is no switch to skip it: tests sign their payloads.
 */
class ValidateWuapiSignature
{
    /** Older signatures are refused, so a captured request can't be replayed later. */
    public const TOLERANCE_SECONDS = 300;

    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('services.wuapi.webhook_secret');
        $header = (string) $request->header('Wuapi-Signature', '');

        if ($secret === '' || !self::verify($request->getContent(), $header, $secret, now()->getTimestamp())) {
            Log::warning('wuapi webhook rejected: invalid signature', [
                'event_id' => $request->header('Wuapi-Event-Id'),
                'ip'       => $request->ip(),
            ]);
            abort(400);
        }

        return $next($request);
    }

    /** "t=<unix>,v1=<hex>": v1 is the HMAC-SHA256 of "<t>.<raw body>" with the endpoint secret. */
    public static function verify(string $body, string $header, string $secret, int $now): bool
    {
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't') {
                $timestamp = $value;
            } elseif ($key === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        if (!ctype_digit((string) $timestamp) || $signatures === [] || abs($now - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        $expected = hash_hmac('sha256', "{$timestamp}.{$body}", $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }
}
