<?php

namespace App\Http\Controllers;

use App\Events\MessageStatusUpdated;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsAppChannel;
use App\Services\InboundMessageService;
use App\Services\WhatsApp\WhatsAppCloudProvider;
use App\Services\WhatsApp\WuzapiEventHandler;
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
     * WuzAPI events of one instance, signed with its key (ValidateWuzapiSignature, which found the
     * channel). Deliveries may repeat: a message or receipt is handled once; a failure forgets it
     * so WuzAPI's retry runs it again.
     */
    public function wuzapi(Request $request, WuzapiEventHandler $handler): Response
    {
        $channel = $request->attributes->get('wuzapi.channel');
        $payload = (array) $request->attributes->get('wuzapi.payload', []);

        $key = WuzapiEventHandler::dedupeKey($channel, $payload);
        if ($key !== null && !Cache::add($key, 1, now()->addWeek())) {
            return response('', 204);
        }

        try {
            $handler->handle($channel, $payload);
        } catch (\Throwable $e) {
            if ($key !== null) {
                Cache::forget($key);
            }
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

    /**
     * Meta WhatsApp Cloud API webhook verification challenge (GET).
     */
    public function whatsappCloudVerify(Request $request): Response
    {
        $expectedToken = trim((string) config('services.whatsapp_cloud.verify_token'));
        $mode = (string) ($request->query('hub_mode') ?? $request->query('hub.mode') ?? '');
        $token = (string) ($request->query('hub_verify_token') ?? $request->query('hub.verify_token') ?? '');
        $challenge = (string) ($request->query('hub_challenge') ?? $request->query('hub.challenge') ?? '');

        if ($expectedToken === '' || $mode !== 'subscribe' || !hash_equals($expectedToken, $token)) {
            return response('Forbidden', 403);
        }

        return response($challenge, 200)->header('Content-Type', 'text/plain');
    }

    /**
     * Meta WhatsApp Cloud API inbound messages and delivery receipts (POST).
     * Authenticated via X-Hub-Signature-256 HMAC and tenant-resolved strictly by phone_number_id.
     */
    public function whatsappCloud(Request $request): Response
    {
        $appSecret = (string) config('services.whatsapp_cloud.app_secret', '');
        $rawBody = (string) $request->getContent();
        $signature = $request->header('X-Hub-Signature-256');

        if (!WhatsAppCloudProvider::verifyWebhookSignature($rawBody, $signature, $appSecret)) {
            return response('', 403);
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            return response('', 400);
        }

        $normalized = WhatsAppCloudProvider::normalizeWebhook($payload);

        foreach ($normalized['messages'] as $msg) {
            $phoneNumberId = $msg['phone_number_id'];
            $providerMsgId = $msg['provider_message_id'];

            if ($providerMsgId !== '') {
                $dedupeKey = "wacloud:msg:{$phoneNumberId}:{$providerMsgId}";
                if (!Cache::add($dedupeKey, 1, now()->addWeek())) {
                    continue;
                }
            }

            $channel = WhatsAppChannel::where('provider', WhatsAppChannel::PROVIDER_CLOUD)
                ->where('provider_account_id', $phoneNumberId)
                ->where('ativo', true)
                ->with('empresa')
                ->first();

            if (!$channel) {
                Log::warning('WhatsApp Cloud inbound for unknown phone_number_id, dropping', ['phone_number_id' => $phoneNumberId]);
                continue;
            }

            $phone = Phone::canonical($msg['from'], $channel->empresa?->country ?? 'BR');
            if ($phone === null || $msg['text'] === null || trim($msg['text']) === '') {
                continue;
            }

            $this->inbound->store(
                $channel,
                $phone,
                $msg['text'],
                $providerMsgId !== '' ? $providerMsgId : null,
                $msg['profile_name'],
            );
        }

        foreach ($normalized['statuses'] as $st) {
            if ($st['provider_message_id'] === '') {
                continue;
            }

            $channel = WhatsAppChannel::where('provider', WhatsAppChannel::PROVIDER_CLOUD)
                ->where('provider_account_id', $st['phone_number_id'])
                ->first();

            if (!$channel) {
                continue;
            }

            $this->handleStatusCallback($st['provider_message_id'], $st['status'], $st['error_code'], (int) $channel->empresa_id);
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

    private function handleStatusCallback(string $messageSid, string $status, ?string $errorCode, ?int $empresaId = null): void
    {
        $normalized = strtolower($status);
        if (!in_array($normalized, ['sent', 'delivered', 'read', 'failed', 'undelivered'])) {
            return;
        }

        $finalStatus = $normalized === 'undelivered' ? 'failed' : $normalized;

        $query = Message::where('provider_message_id', $messageSid);
        if ($empresaId !== null) {
            $query->whereHas('conversation', fn ($q) => $q->where('empresa_id', $empresaId));
        }
        $message = $query->first();
        if (!$message) return;

        // E.g. 63016: free text outside the 24h session, which needs a template.
        $message->update(array_filter([
            'status'     => $finalStatus,
            'error_code' => $errorCode ?: null,
        ]));
        broadcast(new MessageStatusUpdated($message));
    }
}
