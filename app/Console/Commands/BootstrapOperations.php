<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Services\Autopilot\OperationControl;
use App\Services\Autopilot\OperationReadiness;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * One-shot operational bootstrap: verifies runtime readiness, runs self-test + heartbeat,
 * prints actionable fixes for production, and optionally activates an empresa in full-auto mode.
 */
class BootstrapOperations extends Command
{
    protected $signature = 'operations:bootstrap
        {--empresa= : Empresa ID to activate right away}
        {--full-auto : Enable full hands-free mode (auto-send, referral auto-send, bot return, meeting auto-close, owner WhatsApp)}
        {--calendar-url= : Optional iCal URL to link the owner as an active seller calendar on full-auto}
        {--skip-self-test : Skip the synthetic self-test run}
        {--strict : Return non-zero exit code if any runtime readiness check is unhealthy}';

    protected $description = 'Verify production readiness, run health probes and optionally activate hands-free autonomous operation';

    public function handle(OperationReadiness $readiness, OperationControl $control): int
    {
        if (!$this->option('skip-self-test')) {
            $this->info('Running synthetic self-test...');
            $selfTestExit = $this->call('operations:self-test');
            if ($selfTestExit !== self::SUCCESS) {
                $this->error('Synthetic self-test failed. Fix before enabling autonomous operation.');

                return self::FAILURE;
            }
        }

        $this->call('operations:heartbeat');

        $report = $readiness->report();
        $hints = [
            'scheduler' => 'Start Supervisor program zapleads-scheduler (php artisan schedule:work).',
            'worker:default' => 'Start Supervisor program zapleads-worker (php artisan queue:work --queue=default,enrichment).',
            'worker:enrichment' => 'Ensure zapleads-worker consumes the "enrichment" queue.',
            'self-test' => 'Run php artisan operations:self-test.',
            'persistent_queue' => 'Set QUEUE_CONNECTION=database or redis in .env (sync/null is not autonomous).',
            'email_delivery' => 'Configure real SMTP/provider in MAIL_MAILER (not log/array).',
            'external_monitor_token' => 'Set OPERATIONS_HEALTH_TOKEN to a 32+ char random secret in .env.',
        ];

        $this->newLine();
        $this->info('Runtime readiness:');
        foreach ($report['checks'] as $name => $check) {
            $ok = (bool) ($check['healthy'] ?? false);
            $status = $ok ? 'OK' : 'PENDING';
            $line = "  [{$status}] {$name}";
            if (!$ok && isset($hints[$name])) {
                $line .= " — {$hints[$name]}";
            }
            $ok ? $this->line($line) : $this->warn($line);
        }

        if ($empresaId = $this->option('empresa')) {
            $empresa = Empresa::find((int) $empresaId);
            if (!$empresa) {
                $this->error("Empresa #{$empresaId} not found.");

                return self::FAILURE;
            }

            try {
                $control->activate(
                    $empresa,
                    fullAuto: (bool) $this->option('full-auto'),
                    ownerCalendarUrl: $this->option('calendar-url') ? (string) $this->option('calendar-url') : null,
                );
                $mode = $this->option('full-auto') ? 'full-auto (hands-free)' : 'standard';
                $this->info("Empresa #{$empresa->id} ({$empresa->nome}) activated in {$mode} mode.");
            } catch (ValidationException $e) {
                $this->error('Activation blocked: ' . implode(' ', $e->validator->errors()->all()));

                return self::FAILURE;
            }
        }

        if ($this->option('strict') && !$report['healthy']) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
