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
use App\Support\VCard;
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
        $channel?->touchWebhook();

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
        // Ids and status only: the payload carries the contact's phone, name and message (LGPD).
        Log::info('Twilio Webhook received', array_intersect_key($payload, array_flip(['MessageSid', 'MessageStatus', 'SmsStatus', 'ErrorCode'])));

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
            // Deliveries repeat: handled once; a failure forgets it so Meta's retry runs it again.
            $key = $msg['provider_message_id'] !== ''
                ? "wacloud:msg:{$msg['phone_number_id']}:{$msg['provider_message_id']}"
                : null;
            if ($key !== null && !Cache::add($key, 1, now()->addWeek())) {
                continue;
            }

            try {
                $this->cloudMessage($msg);
            } catch (\Throwable $e) {
                if ($key !== null) {
                    Cache::forget($key);
                }
                throw $e;
            }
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

            $channel->touchWebhook();
            $this->handleStatusCallback($st['provider_message_id'], $st['status'], $st['error_code'], $channel);
        }

        return response('', 204);
    }

    /** @param array<string, mixed> $msg one of WhatsAppCloudProvider::normalizeWebhook()'s messages */
    private function cloudMessage(array $msg): void
    {
        $channel = WhatsAppChannel::where('provider', WhatsAppChannel::PROVIDER_CLOUD)
            ->where('provider_account_id', $msg['phone_number_id'])
            ->where('ativo', true)
            ->with('empresa')
            ->first();

        if (!$channel) {
            Log::warning('WhatsApp Cloud inbound for unknown phone_number_id, dropping', ['phone_number_id' => $msg['phone_number_id']]);
            return;
        }

        $region = $channel->empresa?->country ?? 'BR';
        $contact = Phone::isLid($msg['from']) ? $msg['from'] : Phone::canonical($msg['from'], $region);
        if ($contact === null) {
            return;
        }

        $locale = $channel->empresa?->locale ?: 'pt_BR';
        $cards = array_filter(array_map(
            fn (array $card) => VCard::line($card['nome'], $card['telefones'], $region, $locale),
            $msg['contacts'],
        ));
        $text = $cards ? implode("\n", $cards) : ($msg['text'] ?? __("messages.inbound_media_{$msg['media']}", [], $locale));

        // The audio itself is downloaded in the job: Meta only sends its id.
        $audio = in_array($msg['media'], ['audio', 'voice'], true) && $msg['media_id'] !== null
            ? ['base64' => null, 'media_id' => $msg['media_id'], 'channel_id' => $channel->id, 'mime' => $msg['mime'] ?? 'audio/ogg', 'seconds' => 0]
            : null;

        $this->inbound->store(
            $channel,
            $contact,
            $text,
            $msg['provider_message_id'] !== '' ? $msg['provider_message_id'] : null,
            $msg['profile_name'],
            $audio,
            $msg['user_id'],
        );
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

    private function handleStatusCallback(string $messageSid, string $status, ?string $errorCode, ?WhatsAppChannel $channel = null): void
    {
        // "played": the contact heard a voice note.
        $finalStatus = match (strtolower($status)) {
            'sent', 'delivered', 'read', 'failed' => strtolower($status),
            'played'                              => 'read',
            'undelivered'                         => 'failed',
            default                               => null,
        };
        if ($finalStatus === null) {
            return;
        }

        $query = Message::where('provider_message_id', $messageSid);
        if ($channel !== null) {
            $query->onChannel($channel);
        }
        $message = $query->first();
        if (!$message) return;

        // E.g. 63016 (Twilio) / 131047 (Meta): free text outside the 24h session, which needs a
        // template. Callbacks arrive out of order: a status never goes back.
        if ($message->advanceStatus($finalStatus, $errorCode ?: null)) {
            broadcast(new MessageStatusUpdated($message));
        }
    }
}
