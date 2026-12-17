<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessIntegrationEventJob;
use App\Models\Empresa;
use App\Models\IntegrationEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Veddi events (POST /webhook/veddi/{token}). Signed like Veddi's own webhooks:
 * X-Veddi-Signature = "sha256=" + HMAC-SHA256(secret, "{X-Veddi-Timestamp}.{raw body}"), timestamp
 * within 5 minutes (replay). Envelope {id, event, api_version, company_id, created_at, data}.
 * The event is stored once per id in the inbox and processed on the queue; a repeat is answered 200.
 */
class VeddiWebhookController extends Controller
{
    public const TOLERANCE_SECONDS = 300;
    private const MAX_BYTES = 262144;

    public function __invoke(Request $request, string $token): JsonResponse
    {
        $empresa = strlen($token) === 40 ? Empresa::where('veddi_webhook_token', $token)->first() : null;
        $secret = $empresa?->veddi_webhook_secret;
        if (!$empresa || !is_string($secret) || $secret === '') {
            return response()->json(['error' => 'not_found'], 404);
        }

        $body = $request->getContent();
        if (strlen($body) > self::MAX_BYTES) {
            return response()->json(['error' => 'too_large'], 413);
        }

        $timestamp = (string) $request->header('X-Veddi-Timestamp', '');
        $signature = (string) $request->header('X-Veddi-Signature', '');
        $expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
        if (!ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::TOLERANCE_SECONDS
            || !hash_equals($expected, $signature)) {
            self::countRejected();
            Log::warning('Veddi webhook rejected: bad signature or timestamp', ['empresa_id' => $empresa->id]);

            return response()->json(['error' => 'invalid_signature'], 401);
        }

        $envelope = json_decode($body, true);
        $event = is_array($envelope) ? (string) ($envelope['event'] ?? '') : '';
        if (!preg_match('/^[a-z_]{2,30}(\.[a-z_]{2,30}){0,2}$/', $event)) {
            return response()->json(['error' => 'invalid_event'], 422);
        }
        if ($event === 'ping') {
            return response()->json(['ok' => true]);
        }

        $eventId = (string) ($envelope['id'] ?? $request->header('X-Veddi-Delivery', ''));
        if ($eventId === '' || strlen($eventId) > 120) {
            return response()->json(['error' => 'missing_event_id'], 422);
        }
        $data = is_array($envelope['data'] ?? null) ? $envelope['data'] : [];
        $company = $envelope['company_id'] ?? null;

        try {
            $stored = IntegrationEvent::create([
                'empresa_id' => $empresa->id,
                'provedor' => 'veddi',
                'event_id' => $eventId,
                'evento' => $event,
                'schema_version' => mb_substr((string) ($envelope['api_version'] ?? $data['schema_version'] ?? ''), 0, 20) ?: null,
                'external_company_id' => is_scalar($company) && (string) $company !== '' ? mb_substr((string) $company, 0, 80) : null,
                'occurred_at' => self::time($data['occurred_at'] ?? $envelope['created_at'] ?? null),
                'payload' => $data,
                'status' => IntegrationEvent::RECEIVED,
            ]);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['ok' => true, 'duplicate' => true]);
        }

        ProcessIntegrationEventJob::dispatch($stored->id);

        return response()->json(['ok' => true], 202);
    }

    /** Rejected deliveries in the last 24h, for the health report. */
    public static function rejectedRecently(): int
    {
        return (int) Cache::get('veddi:webhook:rejected', 0);
    }

    private static function countRejected(): void
    {
        Cache::add('veddi:webhook:rejected', 0, now()->addDay());
        Cache::increment('veddi:webhook:rejected');
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            $time = CarbonImmutable::parse($value);
        } catch (\Throwable) {
            return null;
        }

        // A clock far in the future would pin a milestone forever.
        return $time->gt(now()->addDay()) ? null : $time;
    }
}
