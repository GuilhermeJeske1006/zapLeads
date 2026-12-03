<?php

namespace App\Console\Commands;

use App\Jobs\RunAutopilotJob;
use App\Models\Empresa;
use Illuminate\Console\Command;

class RunAutopilot extends Command
{
    protected $signature = 'autopilot:run {--empresa= : Only this empresa id}';

    protected $description = 'Queues one autopilot round for every empresa with it turned on';

    public function handle(): int
    {
        $ids = Empresa::where('piloto_ativo', true)
            ->when($this->option('empresa'), fn ($q, $id) => $q->whereKey($id))
            ->pluck('id');

        $ids->each(fn (int $id) => RunAutopilotJob::dispatch($id));

        $this->info("Autopilot rounds queued: {$ids->count()}");

        return self::SUCCESS;
    }
}
