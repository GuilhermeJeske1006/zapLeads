<?php

namespace App\Console\Commands;

use App\Services\Autopilot\OperationHealth;
use Illuminate\Console\Command;

class OperationHeartbeat extends Command
{
    protected $signature = 'operations:heartbeat';

    protected $description = 'Records the scheduler pulse and queues independent worker probes';

    public function handle(OperationHealth $health): int
    {
        $health->pulse();
        return self::SUCCESS;
    }
}
