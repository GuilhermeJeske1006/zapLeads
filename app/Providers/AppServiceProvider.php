<?php

namespace App\Providers;

use Anthropic\Client as AnthropicClient;
use App\Http\Middleware\EnsureMasterAdmin;
use App\Services\Anthropic\AnthropicKeyResolver;
use App\Services\Costs\UsageMeter;
use App\Services\Tenancy\TenantContext;
use App\Services\WhatsApp\Contracts\WhatsAppProvider;
use App\Services\WhatsApp\WuzapiProvider;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(AnthropicClient::class, fn ($app, array $params = []) => new AnthropicClient(
            apiKey: $params['apiKey'] ?? ($app->make(AnthropicKeyResolver::class)->fallbackKey() ?? ''),
        ));

        $this->app->bind(WhatsAppProvider::class, WuzapiProvider::class);
        $this->app->scoped(\App\Services\Simulator\SimulatorLog::class);
        // Holds the leads waiting for their transaction to commit; one per request or job.
        $this->app->scoped(\App\Services\Prospecting\LeadJourney::class);

        // Its context (empresa, search, lead) must not leak from one queued job to the next.
        $this->app->scoped(UsageMeter::class);
        $this->app->scoped(TenantContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Livewire updates go to their own endpoint: repeat the page's access checks on them.
        Livewire::addPersistentMiddleware([EnsureMasterAdmin::class]);

        // Clear tenant context around async queued jobs so a worker never leaks state between tenants.
        // Sync jobs run inline during an active HTTP request whose TenantContext is owned by SetTenantContext.
        $clearTenant = function ($event): void {
            if (($event->connectionName ?? null) === 'sync') {
                return;
            }
            $this->app->make(TenantContext::class)->clear();
        };
        Queue::before($clearTenant);
        Queue::after($clearTenant);
        Queue::failing($clearTenant);

        \App\Models\Lead::observe(\App\Observers\LeadMilestoneObserver::class);
        foreach ([\App\Models\Lead::class, \App\Models\Conversation::class, \App\Models\OutreachDraft::class,
            \App\Models\ScheduledCallback::class, \App\Models\OpportunityTask::class, \App\Models\SequenceEnrollment::class] as $model) {
            $model::observe(\App\Observers\JourneyObserver::class);
        }
    }
}
