<?php

namespace App\Services\Simulator;

use App\Notifications\ProspectNeedsYou;
use App\Services\AIService;
use App\Services\Tenancy\TenantContext;
use App\Services\WhatsApp\Contracts\WhatsAppProvider;
use App\Services\WhatsApp\WuzapiProvider;
use Closure;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;

/**
 * Runs code against the simulator's own database, with a fake WhatsApp: jobs run inline (never on
 * the real queue, where a worker would send them), nothing is broadcast, cached or e-mailed, and
 * every real setting comes back afterwards.
 */
class SimulatorSandbox
{
    private bool $active = false;

    private bool $listening = false;

    public function path(int $empresaId): string
    {
        return rtrim((string) config('simulator.path'), '/') . "/empresa-{$empresaId}.sqlite";
    }

    public function exists(int $empresaId): bool
    {
        return File::exists($this->path($empresaId));
    }

    public function delete(int $empresaId): void
    {
        DB::purge('simulador');
        File::delete($this->path($empresaId));
    }

    /** An empty database with the current schema, replacing the previous simulation. */
    public function create(int $empresaId): void
    {
        $this->delete($empresaId);
        File::ensureDirectoryExists((string) config('simulator.path'));
        File::put($this->path($empresaId), '');

        $this->run($empresaId, static fn () => null);
    }

    /**
     * @template T
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(int $empresaId, Closure $callback): mixed
    {
        $keys = ['database.default', 'queue.default', 'cache.default', 'broadcasting.default', 'mail.default', 'database.connections.simulador.database'];
        $previous = array_combine($keys, array_map(fn (string $key) => config($key), $keys));
        $tenants = app(TenantContext::class);
        $previousTenant = $tenants->empresa() ?? $tenants->id();

        $this->blockNotifications();
        $tenants->clear();
        config([
            'database.connections.simulador.database' => $this->path($empresaId),
            'database.default'     => 'simulador',
            'queue.default'        => 'sync',
            'cache.default'        => 'array',
            'broadcasting.default' => 'null',
            'mail.default'         => 'array',
        ]);
        DB::purge('simulador');
        app()->bind(WhatsAppProvider::class, FakeWhatsAppProvider::class);
        app()->bind(AIService::class, RecordingAIService::class);
        $this->active = true;

        try {
            // Existing simulations survive deployments; update their schema before reading it.
            if (Artisan::call('migrate', ['--database' => 'simulador', '--force' => true]) !== 0) {
                throw new \RuntimeException('Could not update the simulator database: '.Artisan::output());
            }

            return $callback();
        } finally {
            $this->active = false;
            app()->bind(WhatsAppProvider::class, WuzapiProvider::class);
            app()->offsetUnset(AIService::class);
            DB::purge('simulador');
            config($previous);
            if ($previousTenant !== null) {
                $tenants->set($previousTenant);
            } else {
                $tenants->clear();
            }
        }
    }

    /** The owner alerts are shown on the simulator screen instead of being e-mailed. */
    private function blockNotifications(): void
    {
        if ($this->listening) {
            return;
        }
        $this->listening = true;

        Event::listen(NotificationSending::class, function (NotificationSending $event) {
            if (!$this->active) {
                return null;
            }
            if ($event->notification instanceof ProspectNeedsYou) {
                app(SimulatorLog::class)->add('owner_alert', ['motivo' => $event->notification->motivo]);
            }

            return false;
        });
    }
}
