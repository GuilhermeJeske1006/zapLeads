<?php

namespace App\Console\Commands;

use App\Services\Prospecting\CallbackService;
use Illuminate\Console\Command;

class SendScheduledCallbacks extends Command
{
    protected $signature = 'callbacks:send';

    protected $description = 'Queue requested WhatsApp callbacks whose agreed time has arrived';

    public function handle(CallbackService $callbacks): int
    {
        $this->info('Callbacks queued: '.$callbacks->sendDue());

        return self::SUCCESS;
    }
}
