<?php

namespace App\Console\Commands;

use App\Services\Prospecting\NextActionRunner;
use Illuminate\Console\Command;

/**
 * Every minute: runs the bot's due next actions. Journeys themselves are re-read when something
 * about the lead changes and by opportunities:reconcile (every 5 min), which also backfills them.
 */
class RunJourney extends Command
{
    protected $signature = 'journey:run';

    protected $description = 'Run the next actions that belong to the bot';

    public function handle(NextActionRunner $runner): int
    {
        $this->info('journey: ' . $runner->runDue() . ' take-ups queued');

        return self::SUCCESS;
    }
}
