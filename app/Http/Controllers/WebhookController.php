<?php

namespace App\Http\Controllers;

use App\Events\MessageStatusUpdated;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsAppChannel;
use App\Services\InboundMessageService;
use App\Services\WhatsApp\WuapiEventHandler;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class WebhookController extends Controller
{
    public function __construct(
        private readonly InboundMessageService $inbound,
    ) {}

    /**
     * wuapi events, signed (ValidateWuapiSignature). Deliveries repeat and arrive out of order:
     * each event id is handled once; a failure forgets it so wuapi's retry runs it again.
     */
    public function wuapi(Request $request, WuapiEventHandler $handler): Response
    {
        $id = (string) $request->json('id', '');
        $type = (string) $request->json('type', '');
        $object = $request->json('data.object');

        if ($id === '' || !is_array($object)) {
            Log::warning('wuapi webhook without id or object', ['type' => $type]);
            return response('', 204);
        }

        $key = "wuapi-evt:{$id}";
        if (!Cache::add($key, 1, now()->addDay())) {
            return response('', 204);
        }

        try {
            $handler->handle($type, $object);
        } catch (\Throwable $e) {
            Cache::forget($key);
            throw $e;
        }

        return response('', 204);
    }

    public function twilio(Request $request): Response
    {
        $payload = $request->all();
        Log::info('Twilio Webhook received', $payload);

        $status     = $payload['MessageStatus'] ?? $payload['SmsStatus'] ?? null;
        $messageSid = $payload['MessageSid'] ?? null;

        if ($messageSid && $status && !isset($payload['Body'])) {
            $this->handleStatusCallback($messageSid, $status, $payload['ErrorCode'] ?? null);
            return response('', 204);
        }

        if (isset($payload['Body'])) {
            $this->handleIncomingMessage($payload);
        }

        return response('', 204);
    }

    private function handleIncomingMessage(array $payload): void
    {
        $rawFrom    = $payload['From'] ?? null;  // "whatsapp:+5511999999999"
        $toNumber   = $payload['To'] ?? null;    // "whatsapp:+5511000000000" (empresa's number)
        $text       = $payload['Body'] ?? null;
        $messageSid = $payload['MessageSid'] ?? null;
        $profileName = $payload['ProfileName'] ?? null;

        if (!$rawFrom || $text === null) {
            return;
        }

        // Twilio sends E.164; canonical() also restores the 9th digit Brazilian mobiles arrive without.
        $phone = Phone::canonical($rawFrom);
        if ($phone === null) {
            return;
        }

        $channel = $this->resolveInboundChannel($toNumber, $phone);

        if (!$channel) {
            Log::warning('Twilio inbound to a number without channel, dropping', ['to' => $toNumber]);
            return;
        }

        // Opt-out (which may ask the AI) and the bot run in the background: Twilio waits on this answer.
        $this->inbound->store($channel, $phone, $text, $messageSid, $profileName);
    }

    /**
     * Inbound messages belong to the empresa that owns the receiving number. Never guess a
     * tenant: a number without channel is dropped instead of landing in another inbox.
     */
    private function resolveInboundChannel(?string $toNumber, string $phone): ?WhatsAppChannel
    {
        if (!$toNumber) {
            return null;
        }

        // Channels keep the number plain; Twilio sends "whatsapp:+55...".
        $channels = WhatsAppChannel::where('numero', Phone::withoutPrefix($toNumber))->with('empresa')->get();

        if ($channels->pluck('empresa_id')->unique()->count() <= 1) {
            return $channels->first();
        }

        // Several empresas registered the same number (e.g. the Twilio sandbox in dev):
        // route to the one already talking to this contact, or drop.
        $empresaId = Conversation::whereIn('empresa_id', $channels->pluck('empresa_id'))
            ->where('telefone_e164', $phone)
            ->orderByDesc('last_message_at')
            ->value('empresa_id');

        return $empresaId ? $channels->firstWhere('empresa_id', $empresaId) : null;
    }

    private function handleStatusCallback(string $messageSid, string $status, ?string $errorCode): void
    {
        $normalized = strtolower($status);
        if (!in_array($normalized, ['sent', 'delivered', 'read', 'failed', 'undelivered'])) {
            return;
        }

        $finalStatus = $normalized === 'undelivered' ? 'failed' : $normalized;

        $message = Message::where('provider_message_id', $messageSid)->first();
        if (!$message) return;

        // E.g. 63016: free text outside the 24h session, which needs a template.
        $message->update(array_filter([
            'status'     => $finalStatus,
            'error_code' => $errorCode ?: null,
        ]));
        broadcast(new MessageStatusUpdated($message));
    }
}
