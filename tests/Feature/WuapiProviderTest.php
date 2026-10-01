<?php

namespace Tests\Feature;

use App\Services\WhatsApp\Contracts\WhatsAppProvider;
use App\Services\WhatsApp\WuapiException;
use App\Services\WhatsApp\WuapiProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class WuapiProviderTest extends TestCase
{
    public function test_container_gives_the_wuapi_provider(): void
    {
        $this->assertInstanceOf(WuapiProvider::class, app(WhatsAppProvider::class));
    }

    public function test_text_send_carries_key_metadata_and_idempotency(): void
    {
        $this->fakeWuapi();

        $message = $this->provider()->sendText('acc_1', '+5547992801006', 'Oi!', ['message_id' => '42'], 'msg-42');

        $this->assertSame(['wmsg_1', 'queued'], [$message['id'], $message['status']]);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === 'https://api.wuapi.dev/v1/messages'
            && $request->hasHeader('Authorization', 'Bearer wu_live_test')
            && $request->hasHeader('Idempotency-Key', 'msg-42')
            && $request->data() === ['accountId' => 'acc_1', 'to' => '+5547992801006', 'type' => 'text', 'text' => 'Oi!', 'metadata' => ['message_id' => '42']]);
    }

    public function test_media_send_without_caption_has_no_text(): void
    {
        $this->fakeWuapi();

        $this->provider()->sendMedia('acc_1', 'lid:201843727138927', 'image', 'https://example.com/a.jpg');

        Http::assertSent(fn (Request $request) => $request->data() === [
            'accountId' => 'acc_1', 'to' => 'lid:201843727138927', 'type' => 'image', 'media' => ['url' => 'https://example.com/a.jpg'],
        ] && !$request->hasHeader('Idempotency-Key'));
    }

    public function test_api_error_becomes_an_exception_with_its_code(): void
    {
        $this->fakeWuapi(['api.wuapi.dev/*' => Http::response(['code' => 'rate_limited', 'message' => 'Slow down.', 'details' => ['x' => 1]], 429, ['Retry-After' => '12'])]);

        try {
            $this->provider()->getAccount('acc_1');
            $this->fail('Expected a WuapiException');
        } catch (WuapiException $e) {
            $this->assertSame(['rate_limited', 429, 12, ['x' => 1], 'Slow down.'], [$e->errorCode, $e->status, $e->retryAfter, $e->details, $e->getMessage()]);
            $this->assertTrue($e->isTransient());
        }

        Http::assertSentCount(1); // refusals are not retried here
    }

    public function test_connection_errors_are_retried_then_reported(): void
    {
        $this->fakeWuapi(['api.wuapi.dev/*' => Http::failedConnection()]);

        try {
            $this->provider()->sendText('acc_1', '+5547992801006', 'Oi!', [], 'msg-1');
            $this->fail('Expected a WuapiException');
        } catch (WuapiException $e) {
            $this->assertSame('connection_failed', $e->errorCode);
            $this->assertTrue($e->isTransient());
        }
    }

    public function test_missing_key_never_calls_the_api(): void
    {
        config(['services.wuapi.key' => null]);
        $this->fakeWuapi();

        try {
            $this->provider()->getAccount('acc_1');
            $this->fail('Expected a WuapiException');
        } catch (WuapiException $e) {
            $this->assertSame('not_configured', $e->errorCode);
        }

        Http::assertNothingSent();
    }

    public function test_create_account_with_proxy_location_and_optional_pairing_phone(): void
    {
        $this->fakeWuapi(['api.wuapi.dev/v1/accounts' => Http::response(['object' => 'account', 'id' => 'acc_new', 'status' => 'initializing'], 201)]);

        $account = $this->provider()->createAccount('Vendas', ['country' => 'BR', 'city' => 'joinville']);
        $this->provider()->createAccount('Suporte', ['country' => 'BR', 'city' => 'joinville'], '+5547992801006');

        $this->assertSame('acc_new', $account['id']);
        Http::assertSent(fn (Request $request) => $request->data() === ['name' => 'Vendas', 'proxyLocation' => ['country' => 'BR', 'city' => 'joinville']]);
        Http::assertSent(fn (Request $request) => ($request->data()['pairingPhone'] ?? null) === '+5547992801006');
    }

    public function test_account_lifecycle_calls(): void
    {
        $this->fakeWuapi([
            'api.wuapi.dev/v1/accounts/acc_1/pairing-code' => Http::response(['object' => 'pairing_code', 'code' => 'WZYX-4K2Q', 'expiresAt' => '2026-10-01T12:00:00Z'], 201),
            'api.wuapi.dev/v1/accounts/acc_1*'             => Http::response(['object' => 'account', 'id' => 'acc_1', 'status' => 'ready']),
        ]);
        $provider = $this->provider();

        $this->assertSame('ready', $provider->getAccount('acc_1')['status']);
        $provider->reconnectAccount('acc_1');
        $provider->logoutAccount('acc_1');
        $provider->updatePacing('acc_1', ['messagesPerMinute' => 12, 'firstContactPerMinute' => 5, 'typing' => ['enabled' => true]]);
        $this->assertSame('WZYX-4K2Q', $provider->requestPairingCode('acc_1', '+5547992801006')['code']);
        $provider->deleteAccount('acc_1');

        $calls = Http::recorded()->map(fn (array $pair) => $pair[0]->method() . ' ' . parse_url($pair[0]->url(), PHP_URL_PATH))->all();
        $this->assertSame([
            'GET /v1/accounts/acc_1',
            'POST /v1/accounts/acc_1/reconnect',
            'POST /v1/accounts/acc_1/logout',
            'PATCH /v1/accounts/acc_1',
            'POST /v1/accounts/acc_1/pairing-code',
            'DELETE /v1/accounts/acc_1',
        ], $calls);
        Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
            && $request->data() === ['pacing' => ['messagesPerMinute' => 12, 'firstContactPerMinute' => 5, 'typing' => ['enabled' => true]]]);
    }

    public function test_check_numbers_takes_at_most_fifty(): void
    {
        $this->fakeWuapi(['api.wuapi.dev/v1/accounts/acc_1/contacts/check' => Http::response(['object' => 'list', 'items' => [
            ['object' => 'contact_check', 'phone' => '+5547992801006', 'onWhatsApp' => true, 'contactId' => '+5547992801006'],
        ], 'nextCursor' => null])]);

        $this->assertSame([], $this->provider()->checkNumbers('acc_1', []));
        $this->assertTrue($this->provider()->checkNumbers('acc_1', ['+5547992801006'])[0]['onWhatsApp']);
        Http::assertSentCount(1);

        $this->expectException(InvalidArgumentException::class);
        $this->provider()->checkNumbers('acc_1', array_fill(0, 51, '+5547992801006'));
    }

    public function test_proxy_locations_are_searched_by_city_and_country(): void
    {
        $this->fakeWuapi(['api.wuapi.dev/v1/proxy-locations*' => Http::response(['object' => 'list', 'items' => [
            ['object' => 'proxy_location', 'country' => 'BR', 'countryName' => 'Brazil', 'city' => 'sãopaulo', 'cityName' => 'São Paulo'],
        ], 'nextCursor' => null])]);

        $items = $this->provider()->proxyLocations('sao paulo', 'br');

        $this->assertSame('sãopaulo', $items[0]['city']);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && str_starts_with($request->url(), 'https://api.wuapi.dev/v1/proxy-locations?')
            && $request['q'] === 'sao paulo' && $request['country'] === 'BR' && (int) $request['limit'] === 100);
    }

    private function provider(): WhatsAppProvider
    {
        return app(WhatsAppProvider::class);
    }
}
