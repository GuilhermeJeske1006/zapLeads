<?php

namespace App\Console\Commands;

use App\Services\Agenda\MeetingReminder;
use Illuminate\Console\Command;

class RemindMeetings extends Command
{
    protected $signature = 'meetings:remind';

    protected $description = 'Sends the WhatsApp reminder of meetings in the next 24 hours';

    public function handle(MeetingReminder $reminder): int
    {
        $this->info("Reminders queued: {$reminder->sendDue()}");

        return self::SUCCESS;
    }
}
