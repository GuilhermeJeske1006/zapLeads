<?php

namespace Tests;

use Anthropic\Client as AnthropicClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Client\Factory as HttpFactory;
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

        // Same for WuzAPI: never the .env server or tokens. Fake its answers with fakeWuzapi().
        config([
            'services.wuzapi.base_url'    => 'http://wuzapi.test',
            'services.wuzapi.admin_token' => 'admin-test-token',
            'services.wuzapi.user_token'  => null,
            'services.wuzapi.webhook_url' => 'https://zapleads.test/webhook/wuzapi',
            // Never the real Receita share (≈ 7 GB a month).
            'services.receita.base_url'   => 'https://receita.test/{mes}/',
            // Rate caps are tested on their own; elsewhere they would only slow tests down.
            'services.enrichment.per_host_per_minute' => 10_000,
            'services.cnpj.per_minute'                => 10_000,
        ]);
    }

    /**
     * WuzAPI sends every text and image ("Sent") and answers any other call with an empty success,
     * so no test reaches a real server. Stubs given here (url pattern => response) are matched first.
     * Each call starts over: earlier stubs and recorded requests are dropped.
     *
     * @param array<string, mixed> $stubs
     */
    protected function fakeWuzapi(array $stubs = []): void
    {
        Http::swap(new HttpFactory($this->app['events']));

        $sent = fn ($request) => Http::response(['code' => 200, 'success' => true, 'data' => [
            'Details' => 'Sent', 'Id' => $request['Id'] ?? '3EB0TEST', 'Timestamp' => '2026-10-01T12:00:00-03:00',
        ]]);

        Http::fake($stubs + [
            'wuzapi.test/chat/send/text'  => $sent,
            'wuzapi.test/chat/send/image' => $sent,
            'wuzapi.test/*'               => Http::response(['code' => 200, 'success' => true, 'data' => []]),
        ]);
    }
}
