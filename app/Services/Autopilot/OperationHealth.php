<?php

namespace App\Services\Autopilot;

use App\Jobs\RecordWorkerHeartbeat;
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

        return ['healthy' => collect($checks)->every(fn ($check) => $check['healthy']), 'checks' => $checks];
    }
}
