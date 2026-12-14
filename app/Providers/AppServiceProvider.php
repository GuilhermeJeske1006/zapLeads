<?php

namespace App\Providers;

use Anthropic\Client as AnthropicClient;
use App\Services\Costs\UsageMeter;
use App\Services\Tenancy\TenantContext;
use App\Services\WhatsApp\Contracts\WhatsAppProvider;
use App\Services\WhatsApp\WuzapiProvider;
use App\Services\WhiteLabel\BrandContext;
use App\Services\WhiteLabel\CloudflareTlsProvisioner;
use App\Services\WhiteLabel\Contracts\DnsLookup;
use App\Services\WhiteLabel\Contracts\TlsProvisioner;
use App\Services\WhiteLabel\ManualTlsProvisioner;
use App\Services\WhiteLabel\PhpDnsLookup;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(AnthropicClient::class, fn () => new AnthropicClient(apiKey: config('services.anthropic.key')));

        $this->app->bind(WhatsAppProvider::class, WuzapiProvider::class);
        $this->app->scoped(\App\Services\Simulator\SimulatorLog::class);

        // Its context (empresa, search, lead) must not leak from one queued job to the next.
        $this->app->scoped(UsageMeter::class);
        $this->app->scoped(TenantContext::class);
        $this->app->scoped(BrandContext::class);

        $this->app->bind(DnsLookup::class, PhpDnsLookup::class);
        $this->app->bind(TlsProvisioner::class, fn () => match (config('domains.tls_provider')) {
            'cloudflare' => new CloudflareTlsProvisioner,
            default => new ManualTlsProvisioner,
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Clear tenant context around queued jobs so a worker never leaks state between tenants.
        $clearTenant = fn () => $this->app->make(TenantContext::class)->clear();
        Queue::before($clearTenant);
        Queue::after($clearTenant);
        Queue::failing($clearTenant);

        \App\Models\Lead::observe(\App\Observers\LeadMilestoneObserver::class);
        \App\Models\Meeting::observe(\App\Observers\MeetingMilestoneObserver::class);
    }
}
