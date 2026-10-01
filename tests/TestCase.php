<?php

namespace Tests;

use Anthropic\Client as AnthropicClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // No test reaches the real Claude API (the .env key would be billed): an unfaked call fails
        // at once, like a network error. Fake answers by binding another client, or mock AIService.
        $this->app->instance(AnthropicClient::class, new AnthropicClient(
            apiKey: 'test-key',
            requestOptions: ['transporter' => new GuzzleClient(['handler' => HandlerStack::create(new MockHandler())]), 'maxRetries' => 0],
        ));

        // Same for wuapi: never the .env key or secret. Fake its answers with fakeWuapi().
        config([
            'services.wuapi.key'            => 'wu_live_test',
            'services.wuapi.base_url'       => 'https://api.wuapi.dev',
            'services.wuapi.webhook_secret' => 'whsec_test',
        ]);
    }

    /**
     * wuapi accepts every send ("queued", 202) and answers any other call with an empty 200, so no
     * test reaches the real API. Stubs given here (url pattern => response) are matched first.
     *
     * @param array<string, mixed> $stubs
     */
    protected function fakeWuapi(array $stubs = []): void
    {
        Http::fake($stubs + [
            'api.wuapi.dev/v1/messages' => Http::response(['object' => 'message', 'id' => 'wmsg_1', 'status' => 'queued'], 202),
            'api.wuapi.dev/*'           => Http::response([], 200),
        ]);
    }
}
