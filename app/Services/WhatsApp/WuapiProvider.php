<?php

namespace App\Services\WhatsApp;

use App\Services\WhatsApp\Contracts\WhatsAppProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/** wuapi (https://wuapi.dev/docs): numbers linked as devices, REST + signed webhooks. */
class WuapiProvider implements WhatsAppProvider
{
    public const MAX_CHECK = 50;

    public function sendText(string $accountId, string $to, string $text, array $metadata = [], ?string $idempotencyKey = null): array
    {
        return $this->send(['accountId' => $accountId, 'to' => $to, 'type' => 'text', 'text' => $text], $metadata, $idempotencyKey);
    }

    public function sendMedia(string $accountId, string $to, string $type, string $url, ?string $caption = null, array $metadata = [], ?string $idempotencyKey = null): array
    {
        $body = ['accountId' => $accountId, 'to' => $to, 'type' => $type, 'media' => ['url' => $url]];
        if ($caption !== null && $caption !== '') {
            $body['text'] = $caption;
        }

        return $this->send($body, $metadata, $idempotencyKey);
    }

    public function getAccount(string $accountId): array
    {
        return $this->request('GET', "/v1/accounts/{$accountId}");
    }

    public function createAccount(string $name, array $proxyLocation, ?string $pairingPhone = null): array
    {
        return $this->request('POST', '/v1/accounts', array_filter([
            'name'          => mb_substr($name, 0, 100),
            'proxyLocation' => ['country' => $proxyLocation['country'], 'city' => $proxyLocation['city']],
            'pairingPhone'  => $pairingPhone,
        ], fn ($value) => $value !== null));
    }

    public function reconnectAccount(string $accountId): array
    {
        return $this->request('POST', "/v1/accounts/{$accountId}/reconnect");
    }

    public function logoutAccount(string $accountId): array
    {
        return $this->request('POST', "/v1/accounts/{$accountId}/logout");
    }

    public function deleteAccount(string $accountId): void
    {
        $this->request('DELETE', "/v1/accounts/{$accountId}");
    }

    public function requestPairingCode(string $accountId, string $phone): array
    {
        return $this->request('POST', "/v1/accounts/{$accountId}/pairing-code", ['phone' => $phone]);
    }

    public function updatePacing(string $accountId, array $pacing): array
    {
        return $this->request('PATCH', "/v1/accounts/{$accountId}", ['pacing' => $pacing]);
    }

    public function checkNumbers(string $accountId, array $phones): array
    {
        if (count($phones) > self::MAX_CHECK) {
            throw new InvalidArgumentException('checkNumbers takes at most ' . self::MAX_CHECK . ' numbers per call');
        }
        if ($phones === []) {
            return [];
        }

        return $this->request('POST', "/v1/accounts/{$accountId}/contacts/check", ['phones' => array_values($phones)])['items'] ?? [];
    }

    public function proxyLocations(?string $query = null, ?string $country = null): array
    {
        return $this->request('GET', '/v1/proxy-locations', array_filter([
            'q'       => $query,
            'country' => $country ? strtoupper($country) : null,
            'limit'   => 100,
        ]))['items'] ?? [];
    }

    /** @return list<array<string, mixed>> the organization's webhook endpoints (at most 5) */
    public function webhookEndpoints(): array
    {
        return $this->request('GET', '/v1/webhook-endpoints')['items'] ?? [];
    }

    /**
     * @param list<string> $events
     * @return array<string, mixed> the endpoint, with its signing "secret" (returned only here and on rotation)
     */
    public function createWebhookEndpoint(string $url, array $events): array
    {
        return $this->request('POST', '/v1/webhook-endpoints', ['url' => $url, 'events' => $events]);
    }

    /** @param list<string> $events */
    public function updateWebhookEndpoint(string $endpointId, array $events): array
    {
        return $this->request('PATCH', "/v1/webhook-endpoints/{$endpointId}", ['events' => $events, 'active' => true]);
    }

    /** @return array<string, mixed> the endpoint with its new "secret"; the old one stops working */
    public function rotateWebhookSecret(string $endpointId): array
    {
        return $this->request('POST', "/v1/webhook-endpoints/{$endpointId}/rotate-secret");
    }

    /** @param array<string, string> $metadata */
    private function send(array $body, array $metadata, ?string $idempotencyKey): array
    {
        if ($metadata !== []) {
            $body['metadata'] = array_map('strval', $metadata);
        }

        return $this->request('POST', '/v1/messages', $body, $idempotencyKey);
    }

    /**
     * Only connection errors are retried here: sends carry an Idempotency-Key, so a retry never
     * sends twice. Refusals (4xx/5xx) go back to the caller, which knows whether to wait.
     *
     * @return array<string, mixed>
     * @throws WuapiException
     */
    protected function request(string $method, string $path, array $data = [], ?string $idempotencyKey = null): array
    {
        $request = $this->client();
        if ($idempotencyKey !== null) {
            $request = $request->withHeaders(['Idempotency-Key' => $idempotencyKey]);
        }

        try {
            $response = $request->send($method, $path, match (true) {
                $method === 'GET' => ['query' => $data],
                $data === []      => [],
                default           => ['json' => $data],
            });
        } catch (ConnectionException $e) {
            throw WuapiException::connection($e);
        }

        if ($response->failed()) {
            throw WuapiException::fromResponse($response);
        }

        $body = $response->json();

        return is_array($body) ? $body : [];
    }

    private function client(): PendingRequest
    {
        $key = (string) config('services.wuapi.key');
        if ($key === '') {
            throw WuapiException::notConfigured();
        }

        return Http::baseUrl(rtrim((string) config('services.wuapi.base_url'), '/'))
            ->withToken($key)
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('services.wuapi.timeout', 15))
            ->connectTimeout(5)
            ->retry(3, 200, fn (\Throwable $e) => $e instanceof ConnectionException, throw: false);
    }
}
