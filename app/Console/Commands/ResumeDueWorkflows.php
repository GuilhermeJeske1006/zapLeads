<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Services\Workflows\WorkflowEngine;
use Illuminate\Console\Command;

/**
 * Resumes waiting workflow runs whose resume_at timestamp is due, executing each run inside an
 * explicit TenantContext boundary.
 */
class ResumeDueWorkflows extends Command
{
    protected $signature = 'workflows:resume-due {--empresa= : Opcional: restringe a uma empresa específica}';

    protected $description = 'Retoma execuções de workflows em espera cujo horário resume_at venceu.';

    public function handle(WorkflowEngine $engine): int
    {
        $empresa = null;
        if ($this->option('empresa') !== null && $this->option('empresa') !== '') {
            $empresa = Empresa::find((int) $this->option('empresa'));
            if (!$empresa) {
                $this->error('Empresa não encontrada.');

                return self::FAILURE;
            }
        }

        $resumed = $engine->resumeDueRuns($empresa);
        $this->info("Workflows retomados: {$resumed}");

        return self::SUCCESS;
    }
}
