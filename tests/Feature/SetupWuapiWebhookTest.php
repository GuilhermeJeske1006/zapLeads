<?php

namespace Tests\Feature;

use App\Services\WhatsApp\WuapiEventHandler;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SetupWuapiWebhookTest extends TestCase
{
    private const URL = 'https://zapleads.test/webhook/wuapi';

    public function test_creates_the_endpoint_and_prints_its_secret(): void
    {
        $this->fakeWuapi([
            'api.wuapi.dev/v1/webhook-endpoints' => Http::sequence()
                ->push(['object' => 'list', 'items' => [], 'nextCursor' => null])
                ->push(['object' => 'webhook_endpoint', 'id' => 'we_1', 'url' => self::URL, 'secret' => 'whsec_new'], 201),
        ]);

        $this->artisan('wuapi:setup-webhook', ['--url' => self::URL])
            ->expectsOutputToContain('WUAPI_WEBHOOK_SECRET=whsec_new')
            ->assertSuccessful();

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request['url'] === self::URL
            && $request['events'] === WuapiEventHandler::EVENTS);
    }

    public function test_an_existing_endpoint_needs_rotate(): void
    {
        $this->fakeWuapi([
            'api.wuapi.dev/v1/webhook-endpoints/we_1/rotate-secret' => Http::response(['object' => 'webhook_endpoint', 'id' => 'we_1', 'url' => self::URL, 'secret' => 'whsec_rotated']),
            'api.wuapi.dev/v1/webhook-endpoints/we_1'               => Http::response(['object' => 'webhook_endpoint', 'id' => 'we_1', 'url' => self::URL]),
            'api.wuapi.dev/v1/webhook-endpoints'                    => Http::response(['object' => 'list', 'items' => [['object' => 'webhook_endpoint', 'id' => 'we_1', 'url' => self::URL]], 'nextCursor' => null]),
        ]);

        $this->artisan('wuapi:setup-webhook', ['--url' => self::URL])->assertFailed();
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'rotate-secret'));

        $this->artisan('wuapi:setup-webhook', ['--url' => self::URL, '--rotate' => true])
            ->expectsOutputToContain('WUAPI_WEBHOOK_SECRET=whsec_rotated')
            ->assertSuccessful();
        Http::assertSent(fn (Request $request) => $request->method() === 'PATCH' && $request['events'] === WuapiEventHandler::EVENTS);
    }

    public function test_plain_http_is_refused_before_calling_wuapi(): void
    {
        $this->fakeWuapi();

        $this->artisan('wuapi:setup-webhook', ['--url' => 'http://localhost:8000/webhook/wuapi'])->assertFailed();

        Http::assertNothingSent();
    }

    public function test_api_refusal_is_reported(): void
    {
        $this->fakeWuapi(['api.wuapi.dev/*' => Http::response(['code' => 'unauthorized', 'message' => 'Invalid API key.'], 401)]);

        $this->artisan('wuapi:setup-webhook', ['--url' => self::URL])
            ->expectsOutputToContain('unauthorized')
            ->assertFailed();
    }
}
