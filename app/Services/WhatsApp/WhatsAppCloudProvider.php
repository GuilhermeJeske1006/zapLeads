<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppChannel;
use App\Services\WhatsApp\Contracts\WhatsAppProvider;
use App\Support\Phone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Independent adapter for the official WhatsApp Cloud API (Meta Graph API) behind the existing
 * WhatsAppProvider contract. Existing WuzAPI / Twilio channels are never migrated automatically.
 *
 * Channel mapping:
 * - $channel->provider_account_id => Meta Phone Number ID
 * - $channel->provider_token      => Permanent / System User Bearer token
 *
 * A contact who took a WhatsApp username may come without a phone, only with a business-scoped
 * user id: it is kept as "bsuid:<id>" and answered through `recipient` instead of `to`.
 */
class WhatsAppCloudProvider implements WhatsAppProvider
{
    /** Meta's "slow down": app, account, throughput, spam and pair rate limits. Nothing was sent. */
    private const RATE_LIMIT_CODES = ['4', '80007', '130429', '131048', '131056'];

    public function sendText(WhatsAppChannel $channel, string $to, string $text, string $messageId): array
    {
        $data = $this->request($channel, 'POST', $this->endpoint($channel, '/messages'), [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            ...self::recipient($to),
            'type' => 'text',
            'text' => [
                'preview_url' => false,
                'body' => $text,
            ],
        ]);

        $providerId = (string) ($data['messages'][0]['id'] ?? $messageId);

        return ['id' => $providerId, 'status' => 'sent'];
    }

    public function typing(WhatsAppChannel $channel, string $to, bool $on): bool
    {
        // Cloud API has no persistent typing-presence endpoint matching WuzAPI.
        return false;
    }

    /** $url is a public URL Meta downloads, or a data URL, uploaded to Meta first. */
    public function sendMedia(WhatsAppChannel $channel, string $to, string $type, string $url, ?string $caption, string $messageId): array
    {
        if ($type !== 'image') {
            throw new InvalidArgumentException("Unsupported media type {$type}");
        }

        $recipient = self::recipient($to);
        $image = str_starts_with($url, 'data:') ? ['id' => $this->uploadMedia($channel, $url)] : ['link' => $url];
        if ($caption !== null && trim($caption) !== '') {
            $image['caption'] = $caption;
        }

        $data = $this->request($channel, 'POST', $this->endpoint($channel, '/messages'), [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            ...$recipient,
            'type' => 'image',
            'image' => $image,
        ]);

        $providerId = (string) ($data['messages'][0]['id'] ?? $messageId);

        return ['id' => $providerId, 'status' => 'sent'];
    }

    public function getAccount(WhatsAppChannel $channel): array
    {
        $data = $this->request($channel, 'GET', $this->endpoint($channel, ''), [
            'fields' => 'display_phone_number,verified_name,quality_rating',
        ]);

        $displayPhone = isset($data['display_phone_number']) ? preg_replace('/[^\d+]/', '', (string) $data['display_phone_number']) : null;

        return [
            'connected' => true,
            'loggedIn' => true,
            'qrCodeUrl' => null,
            'phone' => $displayPhone ?: null,
        ];
    }

    public function getProfileName(WhatsAppChannel $channel): ?string
    {
        $data = $this->request($channel, 'GET', $this->endpoint($channel, ''), [
            'fields' => 'verified_name',
        ]);
        $name = trim((string) ($data['verified_name'] ?? ''));

        return $name !== '' ? mb_substr($name, 0, 255) : null;
    }

    /**
     * The bytes of a media the contact sent: its id gives a URL (valid for 5 minutes) that takes
     * the same token.
     *
     * @return array{bytes: string, mime: string}
     * @throws WuzapiException when Meta refuses, or the file is larger than $maxBytes
     */
    public function downloadMedia(WhatsAppChannel $channel, string $mediaId, int $maxBytes): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $mediaId)) {
            throw new WuzapiException('WhatsApp Cloud media id is invalid.', 'invalid_media');
        }

        // phone_number_id: Meta refuses media that didn't arrive at this number.
        $media = $this->request($channel, 'GET', $this->graphUrl($mediaId), [
            'phone_number_id' => (string) $channel->provider_account_id,
        ]);

        $url = (string) ($media['url'] ?? '');
        if (!str_starts_with($url, 'https://')) {
            throw new WuzapiException('WhatsApp Cloud media has no download URL.', 'invalid_media');
        }
        if ((int) ($media['file_size'] ?? 0) > $maxBytes) {
            throw new WuzapiException('WhatsApp Cloud media is too large.', 'media_too_large');
        }

        try {
            $response = $this->client($channel)->get($url);
        } catch (ConnectionException $e) {
            throw WuzapiException::connection($e, 'WhatsApp Cloud API');
        }

        if (!$response->successful() || $response->body() === '' || strlen($response->body()) > $maxBytes) {
            throw new WuzapiException('WhatsApp Cloud media could not be downloaded.', 'invalid_media', $response->status());
        }

        return ['bytes' => $response->body(), 'mime' => (string) ($media['mime_type'] ?? $response->header('Content-Type'))];
    }

    public function createAccount(string $name, string $token, string $hmacKey): array
    {
        throw new WuzapiException('WhatsApp Cloud API accounts are provisioned via Meta Business Manager.', 'unsupported_on_cloud_api');
    }

    public function connect(WhatsAppChannel $channel): void
    {
        // Cloud API channels are permanently registered on Meta servers; no QR session needed.
    }

    public function requestPairingCode(WhatsAppChannel $channel, string $phone): string
    {
        throw new WuzapiException('Pairing codes do not apply to WhatsApp Cloud API.', 'unsupported_on_cloud_api');
    }

    public function logoutAccount(WhatsAppChannel $channel): void
    {
        throw new WuzapiException('Logout does not apply to WhatsApp Cloud API.', 'unsupported_on_cloud_api');
    }

    public function deleteAccount(WhatsAppChannel $channel): void
    {
        throw new WuzapiException('Delete account is managed via Meta Business Manager.', 'unsupported_on_cloud_api');
    }

    public function checkNumbers(WhatsAppChannel $channel, array $phones): array
    {
        throw new WuzapiException('Number lookup is not exposed on WhatsApp Cloud API.', 'unsupported_on_cloud_api');
    }

    /** Verifies Meta X-Hub-Signature-256 HMAC header using constant-time comparison. */
    public static function verifyWebhookSignature(string $rawBody, ?string $signatureHeader, string $appSecret): bool
    {
        if ($appSecret === '' || $signatureHeader === null || !str_starts_with($signatureHeader, 'sha256=')) {
            return false;
        }

        $expected = 'sha256=' . hash_hmac('sha256', $rawBody, $appSecret);

        return hash_equals($expected, trim($signatureHeader));
    }

    /**
     * Normalizes an official Meta WhatsApp Cloud webhook envelope into flat inbound messages
     * and delivery/read status updates (tenant resolution remains keyed on phone_number_id).
     * Messages with nothing a person wrote (reactions, system notices, unsupported types) are left out.
     *
     * `from` is "+<digits>", "bsuid:<id>" when Meta gives no phone, or ''. `media` is the kind of
     * attachment (as in the inbound_media_* strings); `contacts` are the shared contact cards.
     *
     * @param array<string, mixed> $payload
     * @return array{
     *     messages: list<array{phone_number_id: string, provider_message_id: string, from: string, profile_name: ?string, type: string, text: ?string, media: ?string, media_id: ?string, mime: ?string, contacts: list<array{nome: ?string, telefones: list<string>}>, timestamp: ?string}>,
     *     statuses: list<array{phone_number_id: string, provider_message_id: string, recipient_id: string, status: string, error_code: ?string}>
     * }
     */
    public static function normalizeWebhook(array $payload): array
    {
        $messages = [];
        $statuses = [];

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = is_array($change['value'] ?? null) ? $change['value'] : [];
                $phoneNumberId = (string) ($value['metadata']['phone_number_id'] ?? '');
                if ($phoneNumberId === '') {
                    continue;
                }

                $contactNames = [];
                foreach ((array) ($value['contacts'] ?? []) as $contact) {
                    $name = isset($contact['profile']['name']) ? (string) $contact['profile']['name'] : null;
                    foreach (['wa_id', 'user_id'] as $key) {
                        if ((string) ($contact[$key] ?? '') !== '') {
                            $contactNames[(string) $contact[$key]] = $name;
                        }
                    }
                }

                foreach ((array) ($value['messages'] ?? []) as $msg) {
                    if (($message = self::normalizeMessage((array) $msg, $phoneNumberId, $contactNames)) !== null) {
                        $messages[] = $message;
                    }
                }

                foreach ((array) ($value['statuses'] ?? []) as $st) {
                    $statuses[] = [
                        'phone_number_id' => $phoneNumberId,
                        'provider_message_id' => (string) ($st['id'] ?? ''),
                        'recipient_id' => (string) ($st['recipient_id'] ?? ''),
                        'status' => (string) ($st['status'] ?? ''),
                        'error_code' => isset($st['errors'][0]['code']) ? (string) $st['errors'][0]['code'] : null,
                    ];
                }
            }
        }

        return ['messages' => $messages, 'statuses' => $statuses];
    }

    /**
     * @param array<string, mixed> $msg
     * @param array<string, ?string> $contactNames by wa_id and user_id
     * @return array<string, mixed>|null
     */
    private static function normalizeMessage(array $msg, string $phoneNumberId, array $contactNames): ?array
    {
        $type = (string) ($msg['type'] ?? '');
        $text = $media = null;
        $contacts = [];

        switch ($type) {
            case 'text':
                $text = $msg['text']['body'] ?? null;
                break;
            case 'button':
                $text = $msg['button']['text'] ?? null;
                break;
            case 'interactive':
                $text = $msg['interactive']['button_reply']['title'] ?? $msg['interactive']['list_reply']['title'] ?? null;
                break;
            case 'image':
            case 'video':
            case 'document':
            case 'sticker':
                $media = $type;
                $text = $msg[$type]['caption'] ?? null;
                break;
            case 'audio':
                $media = !empty($msg['audio']['voice']) ? 'voice' : 'audio';
                break;
            case 'location':
                $media = 'location';
                break;
            case 'contacts':
                foreach ((array) ($msg['contacts'] ?? []) as $card) {
                    $phones = array_values(array_filter(array_map(
                        fn ($phone) => (string) (!empty($phone['wa_id']) ? '+' . $phone['wa_id'] : ($phone['phone'] ?? '')),
                        (array) ($card['phones'] ?? []),
                    )));
                    $name = trim((string) ($card['name']['formatted_name'] ?? ''));
                    $contacts[] = ['nome' => $name !== '' ? $name : null, 'telefones' => $phones];
                }
                $media = count($contacts) > 1 ? 'contacts' : 'contact';
                break;
        }

        $text = trim((string) $text);
        if ($text === '' && $media === null) {
            return null;
        }

        $from = preg_replace('/\D/', '', (string) ($msg['from'] ?? ''));
        $userId = trim((string) ($msg['from_user_id'] ?? ''));
        $sender = match (true) {
            $from !== '' => '+' . $from,
            Phone::isLid("bsuid:{$userId}") => "bsuid:{$userId}",
            default => '',
        };

        return [
            'phone_number_id' => $phoneNumberId,
            'provider_message_id' => (string) ($msg['id'] ?? ''),
            'from' => $sender,
            'user_id' => Phone::isLid("bsuid:{$userId}") ? $userId : null,
            'profile_name' => $contactNames[$from] ?? $contactNames[$userId] ?? null,
            'type' => $type,
            'text' => $text !== '' ? $text : null,
            'media' => $media,
            'media_id' => isset($msg[$type]['id']) ? (string) $msg[$type]['id'] : null,
            'mime' => isset($msg[$type]['mime_type']) ? (string) $msg[$type]['mime_type'] : null,
            'contacts' => $contacts,
            'timestamp' => isset($msg['timestamp']) ? (string) $msg['timestamp'] : null,
        ];
    }

    /** @return string the id Meta gives the uploaded file (valid for 30 days) */
    private function uploadMedia(WhatsAppChannel $channel, string $dataUrl): string
    {
        if (!preg_match('#^data:(image/(?:jpeg|png));base64,(.+)$#s', $dataUrl, $parts) || !($bytes = base64_decode($parts[2], true))) {
            throw new InvalidArgumentException('WhatsApp Cloud takes only JPEG or PNG images.');
        }

        try {
            $response = $this->client($channel)
                ->attach('file', $bytes, $parts[1] === 'image/png' ? 'image.png' : 'image.jpg', ['Content-Type' => $parts[1]])
                ->post($this->endpoint($channel, '/media'), ['messaging_product' => 'whatsapp', 'type' => $parts[1]]);
        } catch (ConnectionException $e) {
            throw WuzapiException::connection($e, 'WhatsApp Cloud API');
        }

        $id = (string) $response->json('id');
        if (!$response->successful() || $id === '') {
            $code = (string) ($response->json('error.code') ?? $response->status());
            throw new WuzapiException("WhatsApp Cloud media upload failed ({$code}).", $code, $response->status());
        }

        return $id;
    }

    private function endpoint(WhatsAppChannel $channel, string $suffix): string
    {
        $phoneNumberId = trim((string) $channel->provider_account_id);
        if ($phoneNumberId === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $phoneNumberId)) {
            throw new WuzapiException('WhatsApp Cloud channel missing valid phone_number_id in provider_account_id.', 'invalid_channel');
        }

        return $this->graphUrl("{$phoneNumberId}{$suffix}");
    }

    private function graphUrl(string $path): string
    {
        $base = rtrim((string) config('services.whatsapp_cloud.base_url', 'https://graph.facebook.com'), '/');
        $version = trim((string) config('services.whatsapp_cloud.api_version', 'v25.0'), '/');

        return "{$base}/{$version}/{$path}";
    }

    private function client(WhatsAppChannel $channel): PendingRequest
    {
        $token = trim((string) $channel->provider_token);
        if ($token === '') {
            throw new WuzapiException('WhatsApp Cloud channel missing provider_token.', 'missing_token');
        }

        return Http::withToken($token)->acceptJson()->timeout(max(3, (int) config('services.whatsapp_cloud.timeout', 20)));
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function request(WhatsAppChannel $channel, string $method, string $url, array $payload = []): array
    {
        $client = $this->client($channel);

        try {
            $response = strtoupper($method) === 'GET'
                ? $client->get($url, $payload)
                : $client->post($url, $payload);
        } catch (ConnectionException $e) {
            throw WuzapiException::connection($e, 'WhatsApp Cloud API');
        }

        $json = $response->json();
        if (!$response->successful() || !is_array($json)) {
            $errCode = is_array($json) ? (string) ($json['error']['code'] ?? $response->status()) : (string) $response->status();
            $errMsg = is_array($json) ? (string) ($json['error']['message'] ?? 'HTTP error') : 'HTTP error';
            // Read as the job reads WuzAPI's: a server error may have sent it, a rate limit is tried again.
            $reading = match (true) {
                in_array($response->status(), [500, 502, 503, 504], true)                 => 'server_unavailable',
                $response->status() === 429, in_array($errCode, self::RATE_LIMIT_CODES, true) => 'rate_limited',
                default                                                                   => $errCode,
            };
            $retryAfter = $response->header('Retry-After');
            throw new WuzapiException("WhatsApp Cloud API error ({$errCode}): {$errMsg}", $reading, $response->status(),
                retryAfter: is_numeric($retryAfter) ? (int) $retryAfter : null);
        }

        return $json;
    }

    /**
     * Where a message goes. The "+" matters: without it Meta reads the number as national and
     * prepends the sender's country code.
     *
     * @return array{to: string}|array{recipient: string}
     */
    private static function recipient(string $to): array
    {
        if (str_starts_with($to, 'bsuid:')) {
            return ['recipient' => substr($to, 6)];
        }

        $digits = preg_replace('/\D/', '', $to);
        if (strlen($digits) < 8) {
            throw new InvalidArgumentException("Invalid WhatsApp Cloud recipient: {$to}");
        }

        return ['to' => "+{$digits}"];
    }
}
