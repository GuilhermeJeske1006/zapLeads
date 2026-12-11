<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Services\Autopilot\AutopilotSupervisor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SuperviseAutopilot extends Command
{
    protected $signature = 'autopilot:supervise {--empresa=}';

    protected $description = 'Recovers stale work and alerts the owner without depending on the job queue';

    public function handle(AutopilotSupervisor $supervisor): int
    {
        $failed = false;
        Empresa::where('piloto_ativo', true)->when($this->option('empresa'), fn ($q, $id) => $q->whereKey($id))
            ->eachById(function ($empresa) use ($supervisor, &$failed) {
                try {
                    $supervisor->supervise($empresa);
                } catch (\Throwable $e) {
                    $failed = true;
                    Log::error('Autopilot supervision failed', ['empresa_id' => $empresa->id, 'error_class' => $e::class]);
                }
            });
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
