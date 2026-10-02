<?php

namespace App\Http\Middleware;

use App\Models\WhatsAppChannel;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects webhook calls not signed by the WuzAPI instance they claim to come from. Each instance
 * signs with its own key (x-hmac-signature: hex HMAC-SHA256 of the raw body); without it anyone
 * could post fake inbound messages, force opt-outs or make the bot reply from a tenant's number.
 * The channel found here goes on to the controller.
 */
class ValidateWuzapiSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        [$instanceId, $payload] = self::parse($request);

        $channel = $instanceId !== ''
            ? WhatsAppChannel::where('provider', WhatsAppChannel::PROVIDER_WUZAPI)->where('provider_account_id', $instanceId)->first()
            : null;
        $key = (string) $channel?->webhook_hmac_key;
        $signature = strtolower(trim((string) $request->header('x-hmac-signature', '')));

        if ($key === '' || $signature === '' || !hash_equals(hash_hmac('sha256', $request->getContent(), $key), $signature)) {
            Log::warning('WuzAPI webhook rejected: unknown instance or invalid signature', ['instance_id' => $instanceId, 'ip' => $request->ip()]);
            abort(400);
        }

        $request->attributes->set('wuzapi.channel', $channel);
        $request->attributes->set('wuzapi.payload', $payload);

        return $next($request);
    }

    /**
     * WEBHOOK_FORMAT=json posts the event itself; the default (form) posts it as jsonData.
     *
     * @return array{string, array<string, mixed>} the instance id and the event
     */
    public static function parse(Request $request): array
    {
        if ($request->isJson()) {
            $payload = json_decode($request->getContent(), true);
            $payload = is_array($payload) ? $payload : [];

            return [(string) ($payload['userID'] ?? ''), $payload];
        }

        $payload = json_decode((string) $request->input('jsonData', ''), true);

        return [(string) $request->input('userID', ''), is_array($payload) ? $payload : []];
    }
}
