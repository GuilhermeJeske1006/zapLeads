<?php

namespace App\Services\Autopilot;

use App\Jobs\RecordWorkerHeartbeat;
use App\Models\WhatsAppChannel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class OperationHealth
{
    public function beat(string $name, array $details = []): void
    {
        DB::table('automation_heartbeats')->updateOrInsert(
            ['name' => $name],
            ['seen_at' => now(), 'details' => json_encode($details, JSON_THROW_ON_ERROR)],
        );
    }

    public function pulse(): void
    {
        $this->beat('scheduler');
        foreach (config('operations.heartbeat_queues') as $queue) {
            RecordWorkerHeartbeat::dispatch($queue)->onQueue($queue);
        }
    }

    public function report(): array
    {
        $checks = [];
        $names = ['scheduler', ...array_map(fn ($queue) => "worker:{$queue}", config('operations.heartbeat_queues')), 'self-test'];
        foreach ($names as $name) {
            $row = DB::table('automation_heartbeats')->where('name', $name)->first();
            $age = $row ? max(0, (int) CarbonImmutable::parse($row->seen_at)->diffInSeconds(now())) : null;
            $limit = $name === 'self-test' ? 26 * 3600 : 10 * 60;
            $details = $row ? json_decode($row->details ?? '{}', true) : [];
            $checks[$name] = [
                'healthy' => $age !== null && $age <= $limit && ($details['passed'] ?? true),
                'age_seconds' => $age,
            ];
        }

        return [
            'healthy' => collect($checks)->every(fn ($check) => $check['healthy']),
            'checks' => $checks,
            'warnings' => $this->warnings(),
        ];
    }

    /**
     * Signs worth a look that never make the operation unhealthy. Counts only: the report may be
     * read with the health token alone, so it names no tenant or number.
     *
     * @return array<string, int>
     */
    private function warnings(): array
    {
        $cutoff = now()->subHours(max(1, (int) config('operations.webhook_stale_hours', 48)));

        return [
            'stale_webhooks' => WhatsAppChannel::where('ativo', true)
                ->where(fn ($q) => $q->whereNull('ultimo_webhook_em')->orWhere('ultimo_webhook_em', '<', $cutoff))
                ->count(),
            'calendar_sync_failed' => \App\Models\Meeting::scheduled()->where('ends_at', '>', now())
                ->where('sync_status', \App\Models\Meeting::SYNC_FAILED)->count(),
            'calendar_disconnected' => \App\Models\CalendarConnection::where('status', '!=', \App\Models\CalendarConnection::ATIVO)->count(),
            'veddi_webhook_rejected' => \App\Http\Controllers\VeddiWebhookController::rejectedRecently(),
            'integration_events_failed' => \App\Models\IntegrationEvent::where('status', \App\Models\IntegrationEvent::FAILED)
                ->where('created_at', '>', now()->subDay())->count(),
            'integration_events_stuck' => \App\Models\IntegrationEvent::where('status', \App\Models\IntegrationEvent::RECEIVED)
                ->where('created_at', '<', now()->subMinutes(30))->count(),
        ];
    }
}
