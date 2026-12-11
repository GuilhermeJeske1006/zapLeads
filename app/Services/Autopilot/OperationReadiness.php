<?php

namespace App\Services\Autopilot;

class OperationReadiness
{
    public function report(): array
    {
        $checks = app(OperationHealth::class)->report()['checks'];
        $checks['persistent_queue'] = ['healthy' => !in_array(config('queue.default'), ['sync', 'null'], true)];
        $checks['email_delivery'] = ['healthy' => !in_array(config('mail.default'), [null, 'log', 'array'], true)];
        $checks['external_monitor_token'] = ['healthy' => strlen((string) config('operations.health_token')) >= 32];

        return ['healthy' => collect($checks)->every(fn ($check) => $check['healthy']), 'checks' => $checks];
    }
}
