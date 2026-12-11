<?php

namespace App\Jobs;

use App\Services\Autopilot\OperationHealth;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class RecordWorkerHeartbeat implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $uniqueFor = 300;
    public int $tries = 1;
    public int $timeout = 15;

    public function __construct(public readonly string $workerQueue) {}

    public function uniqueId(): string
    {
        return $this->workerQueue;
    }

    public function handle(OperationHealth $health): void
    {
        $health->beat("worker:{$this->workerQueue}");
    }
}
