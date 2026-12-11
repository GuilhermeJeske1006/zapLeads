<?php

namespace App\Console\Commands;

use App\Services\Prospecting\SilenceFollowUp;
use Illuminate\Console\Command;

class FollowUpSilentConversations extends Command
{
    protected $signature = 'conversations:silence';

    protected $description = 'Nudges contacts who stopped answering the bot and alerts the owner and sellers';

    public function handle(SilenceFollowUp $silence): int
    {
        $this->info($silence->sweep() . ' follow-up(s).');

        return self::SUCCESS;
    }
}
