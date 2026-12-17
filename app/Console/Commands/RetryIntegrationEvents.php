<?php

namespace App\Console\Commands;

use App\Jobs\ProcessIntegrationEventJob;
use App\Models\IntegrationEvent;
use Illuminate\Console\Command;

/** Requeues inbox events whose job was lost (still "recebido" after 10 minutes); failed ones show in the health report. */
class RetryIntegrationEvents extends Command
{
    protected $signature = 'integration:retry';

    protected $description = 'Requeue webhook inbox events that were never processed';

    public function handle(): int
    {
        $ids = IntegrationEvent::where('status', IntegrationEvent::RECEIVED)->where('created_at', '<', now()->subMinutes(10))
            ->where('created_at', '>', now()->subDays(7))->orderBy('id')->limit(500)->pluck('id');

        foreach ($ids as $id) {
            ProcessIntegrationEventJob::dispatch($id);
        }
        $this->info("{$ids->count()} evento(s) reenfileirado(s).");

        return self::SUCCESS;
    }
}
