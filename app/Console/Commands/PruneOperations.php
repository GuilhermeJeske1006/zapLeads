<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneOperations extends Command
{
    protected $signature = 'operations:prune';

    protected $description = 'Prune expired reservations and old resolved operation records';

    public function handle(): int
    {
        $cutoff = now()->subDays(max(7, (int) config('operations.retention_days', 30)));
        DB::table('api_budget_reservations')->where('expires_at', '<', now())->delete();
        DB::table('autopilot_runs')->where('finished_at', '<', $cutoff)->delete();
        DB::table('automation_incidents')->where('resolved_at', '<', $cutoff)->delete();

        return self::SUCCESS;
    }
}
