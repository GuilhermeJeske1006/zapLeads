<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppChannel;
use App\Services\WhatsApp\Contracts\WhatsAppProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Independent adapter for the official WhatsApp Cloud API (Meta Graph API) behind the existing
 * WhatsAppProvider contract. Existing WuzAPI / Twilio channels are never migrated automatically.
 *
 * Channel mapping:
 * - $channel->provider_account_id => Meta Phone Number ID
 * - $channel->provider_token      => Permanent / System User Bearer token
 */
class WhatsAppCloudProvider implements WhatsAppProvider
{
    public function sendText(WhatsAppChannel $channel, string $to, string $text, string $messageId): array
    {
        $data = $this->request($channel, 'POST', $this->endpoint($channel, '/messages'), [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => self::normalizeRecipient($to),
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

    public function sendMedia(WhatsAppChannel $channel, string $to, string $type, string $url, ?string $caption, string $messageId): array
    {
        if ($type !== 'image') {
            throw new InvalidArgumentException("Unsupported media type {$type}");
        }

        $image = ['link' => $url];
        if ($caption !== null && trim($caption) !== '') {
            $image['caption'] = $caption;
        }

        $data = $this->request($channel, 'POST', $this->endpoint($channel, '/messages'), [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => self::normalizeRecipient($to),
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
     *
     * @param array<string, mixed> $payload
     * @return array{
     *     messages: list<array{phone_number_id: string, provider_message_id: string, from: string, profile_name: ?string, type: string, text: ?string, timestamp: ?string}>,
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
                    $waId = (string) ($contact['wa_id'] ?? '');
                    if ($waId !== '') {
                        $contactNames[$waId] = isset($contact['profile']['name']) ? (string) $contact['profile']['name'] : null;
                    }
                }

                foreach ((array) ($value['messages'] ?? []) as $msg) {
                    $from = preg_replace('/\D/', '', (string) ($msg['from'] ?? ''));
                    $type = (string) ($msg['type'] ?? 'unknown');
                    $text = match ($type) {
                        'text' => isset($msg['text']['body']) ? (string) $msg['text']['body'] : null,
                        'image' => isset($msg['image']['caption']) ? (string) $msg['image']['caption'] : null,
                        'button' => isset($msg['button']['text']) ? (string) $msg['button']['text'] : null,
                        default => null,
                    };

                    $messages[] = [
                        'phone_number_id' => $phoneNumberId,
                        'provider_message_id' => (string) ($msg['id'] ?? ''),
                        'from' => $from !== '' ? '+' . $from : '',
                        'profile_name' => $contactNames[$from] ?? null,
                        'type' => $type,
                        'text' => $text,
                        'timestamp' => isset($msg['timestamp']) ? (string) $msg['timestamp'] : null,
                    ];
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

    private function endpoint(WhatsAppChannel $channel, string $suffix): string
    {
        $phoneNumberId = trim((string) $channel->provider_account_id);
        if ($phoneNumberId === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $phoneNumberId)) {
            throw new WuzapiException('WhatsApp Cloud channel missing valid phone_number_id in provider_account_id.', 'invalid_channel');
        }

        $base = rtrim((string) config('services.whatsapp_cloud.base_url', 'https://graph.facebook.com'), '/');
        $version = trim((string) config('services.whatsapp_cloud.api_version', 'v21.0'), '/');

        return "{$base}/{$version}/{$phoneNumberId}{$suffix}";
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function request(WhatsAppChannel $channel, string $method, string $url, array $payload = []): array
    {
        $token = trim((string) $channel->provider_token);
        if ($token === '') {
            throw new WuzapiException('WhatsApp Cloud channel missing provider_token.', 'missing_token');
        }

        $timeout = max(3, (int) config('services.whatsapp_cloud.timeout', 20));
        $client = Http::withToken($token)->acceptJson()->timeout($timeout);

        try {
            $response = strtoupper($method) === 'GET'
                ? $client->get($url, $payload)
                : $client->post($url, $payload);
        } catch (ConnectionException $e) {
            throw new WuzapiException('WhatsApp Cloud API connection error: ' . $e->getMessage(), 'connection_error', 0, $e);
        }

        $json = $response->json();
        if (!$response->successful() || !is_array($json)) {
            $errCode = is_array($json) ? (string) ($json['error']['code'] ?? $response->status()) : (string) $response->status();
            $errMsg = is_array($json) ? (string) ($json['error']['message'] ?? 'HTTP error') : 'HTTP error';
            throw new WuzapiException("WhatsApp Cloud API error ({$errCode}): {$errMsg}", $errCode, $response->status());
        }

        return $json;
    }

    private static function normalizeRecipient(string $to): string
    {
        $digits = preg_replace('/\D/', '', $to);
        if ($digits === '' || strlen($digits) < 8) {
            throw new InvalidArgumentException("Invalid WhatsApp Cloud recipient: {$to}");
        }

        return $digits;
    }
}
