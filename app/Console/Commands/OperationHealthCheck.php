<?php

namespace App\Console\Commands;

use App\Services\Autopilot\OperationHealth;
use Illuminate\Console\Command;

class OperationHealthCheck extends Command
{
    protected $signature = 'operations:health';

    protected $description = 'Reports scheduler, workers and the daily synthetic test; exits nonzero when unhealthy';

    public function handle(OperationHealth $health): int
    {
        try {
            $report = $health->report();
        } catch (\Throwable) {
            $report = ['healthy' => false, 'checks' => ['storage' => ['healthy' => false]]];
        }
        $this->line(json_encode($report, JSON_THROW_ON_ERROR));

        return $report['healthy'] ? self::SUCCESS : self::FAILURE;
    }
}
