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
 * Our WuzAPI server (https://github.com/asternic/wuzapi). Admin calls (create, delete instances)
 * use the admin token; everything else uses the channel's own instance token.
 */
class WuzapiProvider implements WhatsAppProvider
{
    public const MAX_CHECK = 50;

    /** What each instance posts to our webhook. */
    public const EVENTS = [
        'Message', 'ReadReceipt', 'ChatPresence', 'PushNameSetting',
        'Connected', 'PairSuccess', 'LoggedOut', 'TemporaryBan', 'QR', 'QRTimeout',
        'Disconnected', 'ConnectFailure', 'ClientOutdated', 'StreamError',
    ];

    public function sendText(WhatsAppChannel $channel, string $to, string $text, string $messageId): array
    {
        $data = $this->user($channel, 'POST', '/chat/send/text', ['Phone' => self::recipient($to), 'Body' => $text, 'Id' => $messageId]);

        return ['id' => (string) ($data['Id'] ?? $messageId), 'status' => 'sent'];
    }

    public function typing(WhatsAppChannel $channel, string $to, bool $on): bool
    {
        $this->user($channel, 'POST', '/chat/presence', ['Phone' => self::recipient($to), 'State' => $on ? 'composing' : 'paused']);

        return true;
    }

    public function sendMedia(WhatsAppChannel $channel, string $to, string $type, string $url, ?string $caption, string $messageId): array
    {
        if ($type !== 'image') {
            throw new InvalidArgumentException("Unsupported media type {$type}");
        }

        $data = $this->user($channel, 'POST', '/chat/send/image', array_filter([
            'Phone'   => self::recipient($to),
            'Image'   => $url,
            'Caption' => $caption ?: null,
            'Id'      => $messageId,
        ]));

        return ['id' => (string) ($data['Id'] ?? $messageId), 'status' => 'sent'];
    }

    public function createAccount(string $name, string $token, string $hmacKey): array
    {
        $data = $this->admin('POST', '/admin/users', [
            'name'    => mb_substr($name, 0, 100),
            'token'   => $token,
            'webhook' => $this->webhookUrl(),
            'events'  => implode(',', self::EVENTS),
            'hmacKey' => $hmacKey,
        ]);

        return ['id' => (string) ($data['id'] ?? '')];
    }

    /**
     * WuzAPI signs webhooks with the key in its in-memory user cache, which only /session/hmac/config
     * (or a restart with the session up) fills: an instance created with hmacKey, or read back after a
     * restart, posts unsigned events. The key goes in before the session starts because the QR loop
     * writes back the cache entry it saw at start on every code, dropping a key set later.
     */
    public function connect(WhatsAppChannel $channel): void
    {
        if ((string) $channel->webhook_hmac_key !== '') {
            $this->user($channel, 'POST', '/session/hmac/config', ['hmac_key' => $channel->webhook_hmac_key]);
        }

        try {
            $this->user($channel, 'POST', '/session/connect', ['Subscribe' => self::EVENTS, 'Immediate' => true]);
        } catch (WuzapiException $e) {
            if ($e->errorCode !== 'already_connected') {
                throw $e;
            }
        }
    }

    public function getAccount(WhatsAppChannel $channel): array
    {
        $data = $this->user($channel, 'GET', '/session/status');
        $qr = (string) ($data['qrcode'] ?? '');

        return [
            'connected' => (bool) ($data['connected'] ?? $data['Connected'] ?? false),
            'loggedIn'  => (bool) ($data['loggedIn'] ?? $data['LoggedIn'] ?? false),
            'qrCodeUrl' => str_starts_with($qr, 'data:image') ? $qr : null,
            'phone'     => self::phoneOf((string) ($data['jid'] ?? '')),
        ];
    }

    public function getProfileName(WhatsAppChannel $channel): ?string
    {
        $data = $this->user($channel, 'GET', '/session/status');
        // The status field "name" is an internal instance label, not the WhatsApp profile.
        $name = trim((string) ($data['pushName'] ?? $data['PushName'] ?? ''));
        if ($name !== '') {
            return mb_substr($name, 0, 255);
        }

        $jid = preg_replace('/:\d+(?=@)/', '', (string) ($data['jid'] ?? ''));
        if (!str_ends_with($jid, '@s.whatsapp.net') || empty($data['loggedIn'] ?? $data['LoggedIn'] ?? false)) {
            return null;
        }

        $contacts = $this->user($channel, 'GET', '/user/contacts');
        // Read only the linked account's own entry; saved FullName/FirstName aren't profile names.
        $own = $contacts[$jid] ?? [];
        $name = trim((string) (($own['PushName'] ?? '') ?: ($own['BusinessName'] ?? '')));

        return $name !== '' ? mb_substr($name, 0, 255) : null;
    }

    public function requestPairingCode(WhatsAppChannel $channel, string $phone): string
    {
        $data = $this->user($channel, 'POST', '/session/pairphone', ['Phone' => ltrim($phone, '+')]);

        return (string) ($data['LinkingCode'] ?? '');
    }

    public function logoutAccount(WhatsAppChannel $channel): void
    {
        $this->user($channel, 'POST', '/session/logout');
    }

    public function deleteAccount(WhatsAppChannel $channel): void
    {
        $this->admin('DELETE', "/admin/users/{$channel->provider_account_id}/full");
    }

    public function checkNumbers(WhatsAppChannel $channel, array $phones): array
    {
        if (count($phones) > self::MAX_CHECK) {
            throw new InvalidArgumentException('checkNumbers takes at most ' . self::MAX_CHECK . ' numbers per call');
        }
        if ($phones === []) {
            return [];
        }

        $data = $this->user($channel, 'POST', '/user/check', ['Phone' => array_values(array_map(fn (string $p) => ltrim($p, '+'), $phones))]);

        return array_map(fn (array $user) => [
            'phone'      => '+' . ltrim((string) ($user['Query'] ?? ''), '+'),
            'onWhatsApp' => (bool) ($user['IsInWhatsapp'] ?? false),
            'contactId'  => ($user['JID'] ?? '') !== '' ? (string) $user['JID'] : null,
            // A WhatsApp Business account's name; empty for a personal one.
            'businessName' => trim((string) ($user['VerifiedName'] ?? '')) ?: null,
        ], $data['Users'] ?? []);
    }

    /** @return ?array<string, mixed> the instance whose token this is (an instance created outside the app) */
    public function findAccountByToken(string $token): ?array
    {
        $users = $this->admin('GET', '/admin/users');

        foreach (array_is_list($users) ? $users : [] as $user) {
            if (is_array($user) && hash_equals((string) ($user['token'] ?? ''), $token)) {
                return $user;
            }
        }

        return null;
    }

    /** Points an existing instance's webhook at us and signs it with $hmacKey. */
    public function configureWebhook(WhatsAppChannel $channel, string $hmacKey): void
    {
        $this->user($channel, 'POST', '/webhook', ['webhookurl' => $this->webhookUrl(), 'events' => self::EVENTS]);
        $this->user($channel, 'POST', '/session/hmac/config', ['hmac_key' => $hmacKey]);
    }

    public function webhookUrl(): string
    {
        return (string) (config('services.wuzapi.webhook_url') ?: route('webhook.wuzapi'));
    }

    /** "+5547..." → "5547...", "lid:123" → "123@lid" (WuzAPI reads digits or a JID). */
    public static function recipient(string $to): string
    {
        return Phone::isLid($to) ? substr(strtolower($to), 4) . '@lid' : ltrim($to, '+');
    }

    /** "5547999998888:12@s.whatsapp.net" → "+5547999998888"; null for anything that is not a phone JID. */
    public static function phoneOf(string $jid): ?string
    {
        if (!str_ends_with($jid, '@s.whatsapp.net')) {
            return null;
        }

        $user = explode(':', strstr($jid, '@', true))[0];

        return $user !== '' ? Phone::canonical('+' . $user) : null;
    }

    /** @return array<string, mixed> */
    private function user(WhatsAppChannel $channel, string $method, string $path, array $data = []): array
    {
        $token = (string) $channel->provider_token;
        if ($token === '') {
            throw WuzapiException::notConfigured("Token of channel {$channel->id}");
        }

        return $this->request($this->client('Token', $token), $method, $path, $data);
    }

    /** @return array<string, mixed> */
    private function admin(string $method, string $path, array $data = []): array
    {
        $token = (string) config('services.wuzapi.admin_token');
        if ($token === '') {
            throw WuzapiException::notConfigured('WUZAPI_ADMIN_TOKEN');
        }

        return $this->request($this->client('Authorization', $token), $method, $path, $data);
    }

    /**
     * Only connection errors are retried here. WuzAPI wraps answers as {code, data, success}.
     *
     * @return array<string, mixed>
     * @throws WuzapiException
     */
    protected function request(PendingRequest $client, string $method, string $path, array $data): array
    {
        try {
            $response = $client->send($method, $path, match (true) {
                $method === 'GET' => ['query' => $data],
                $data === []      => [],
                default           => ['json' => $data],
            });
        } catch (ConnectionException $e) {
            throw WuzapiException::connection($e);
        }

        $body = $response->json();
        if ($response->failed() || (is_array($body) && ($body['success'] ?? true) === false)) {
            throw WuzapiException::fromResponse($response);
        }

        $data = is_array($body) && array_key_exists('data', $body) ? $body['data'] : $body;

        return is_array($data) ? $data : [];
    }

    /** WuzAPI reads the admin token from Authorization and an instance token from Token. */
    private function client(string $header, string $token): PendingRequest
    {
        $baseUrl = rtrim((string) config('services.wuzapi.base_url'), '/');
        if ($baseUrl === '') {
            throw WuzapiException::notConfigured('WUZAPI_BASE_URL');
        }

        return Http::baseUrl($baseUrl)
            ->withHeaders([$header => $token])
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('services.wuzapi.timeout', 20))
            ->connectTimeout(5)
            // Only when the request never left: a send that timed out reading may have gone out.
            ->retry(3, 200, fn (\Throwable $e) => $e instanceof ConnectionException && WuzapiException::isConnectPhase($e), throw: false);
    }
}
