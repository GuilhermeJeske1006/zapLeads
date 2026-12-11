<?php

namespace App\Jobs;

use App\Models\Empresa;
use App\Services\Autopilot\AutopilotService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** One autopilot round of an empresa. Unique: two at once would queue the day's outreach twice. */
class RunAutopilotJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;
    public array $backoff = [60, 300];
    public int $timeout = 60;
    public int $uniqueFor = 300;

    public function __construct(
        public readonly int $empresaId,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->empresaId;
    }

    public function handle(AutopilotService $autopilot): void
    {
        if ($empresa = Empresa::find($this->empresaId)) {
            $autopilot->run($empresa);
        }
    }
}
