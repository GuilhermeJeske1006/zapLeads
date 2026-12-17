<?php

namespace App\Console\Commands;

use App\Services\Handoff\HandoffService;
use Illuminate\Console\Command;

class EscalateHandoffCases extends Command
{
    protected $signature = 'handoff:escalate';

    protected $description = 'Tells the team again about handover cases nobody took in time (by severity)';

    public function handle(HandoffService $handoffs): int
    {
        $this->info($handoffs->escalateDue() . ' case(s) escalated.');

        return self::SUCCESS;
    }
}
