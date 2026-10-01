<?php

namespace App\Console\Commands;

use App\Services\WhatsApp\WuapiEventHandler;
use App\Services\WhatsApp\WuapiException;
use App\Services\WhatsApp\WuapiProvider;
use Illuminate\Console\Command;

/**
 * Registers the organization's webhook endpoint on wuapi, so every linked number's messages,
 * delivery status and link events reach /webhook/wuapi. The signing secret is printed once.
 */
class SetupWuapiWebhook extends Command
{
    protected $signature = 'wuapi:setup-webhook
        {--url= : Public HTTPS URL of the endpoint (default: route webhook.wuapi)}
        {--rotate : The endpoint already exists: issue a new secret (the old one stops working)}';

    protected $description = 'Create the wuapi webhook endpoint and print its signing secret for WUAPI_WEBHOOK_SECRET';

    public function handle(WuapiProvider $wuapi): int
    {
        $url = (string) ($this->option('url') ?: route('webhook.wuapi'));
        if (!str_starts_with($url, 'https://')) {
            $this->error("wuapi only calls HTTPS URLs: {$url}. Pass --url with a public tunnel or your domain.");
            return self::FAILURE;
        }

        try {
            $existing = collect($wuapi->webhookEndpoints())->firstWhere('url', $url);

            if ($existing && !$this->option('rotate')) {
                $this->warn("An endpoint for {$url} already exists ({$existing['id']}). Its secret was shown when it was created; run with --rotate for a new one.");
                return self::FAILURE;
            }

            if ($existing) {
                $wuapi->updateWebhookEndpoint($existing['id'], WuapiEventHandler::EVENTS);
                $endpoint = $wuapi->rotateWebhookSecret($existing['id']);
            } else {
                $endpoint = $wuapi->createWebhookEndpoint($url, WuapiEventHandler::EVENTS);
            }
        } catch (WuapiException $e) {
            $this->error("wuapi refused: {$e->errorCode} ({$e->getMessage()})");
            return self::FAILURE;
        }

        $this->info("Endpoint {$endpoint['id']}: {$url}");
        $this->line('Events: ' . implode(', ', WuapiEventHandler::EVENTS));
        $this->newLine();
        $this->line('Put this in .env (it is not shown again):');
        $this->line('WUAPI_WEBHOOK_SECRET=' . ($endpoint['secret'] ?? ''));

        return self::SUCCESS;
    }
}
