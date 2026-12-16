<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Services\Operations\KillSwitchService;
use App\Services\Operations\ObservabilityService;
use Illuminate\Console\Command;
use PDO;

/** Operational CLI: observability snapshot, kill switch, queue recovery, and SQLite backup verification. */
class ManageOperations extends Command
{
    protected $signature = 'operations:manage
        {acao : status | kill-switch-ativar | kill-switch-desativar | recover-queue | backup-verify}
        {--empresa= : ID da empresa (opcional)}
        {--scope=agent_engine : Escopo global (all, agent_engine, delegations, prospecting, tools, workflows)}
        {--motivo=Acionado via CLI : Motivo do kill switch}
        {--limit=20 : Limite de jobs falhos a recuperar}
        {--dry-run : Apenas simula a recuperação de fila}
        {--arquivo= : Caminho do arquivo de backup SQLite para verificar integridade}';

    protected $description = 'Gerencia observabilidade, kill switch, recuperação de fila e verificação de backup.';

    public function handle(ObservabilityService $observability, KillSwitchService $killSwitch): int
    {
        $acao = (string) $this->argument('acao');

        return match ($acao) {
            'status' => $this->handleStatus($observability),
            'kill-switch-ativar' => $this->handleKillSwitch($killSwitch, true),
            'kill-switch-desativar' => $this->handleKillSwitch($killSwitch, false),
            'recover-queue' => $this->handleRecoverQueue($observability),
            'backup-verify' => $this->handleBackupVerify(),
            default => $this->failWith("Ação desconhecida: {$acao}"),
        };
    }

    private function handleStatus(ObservabilityService $observability): int
    {
        $empresaId = $this->option('empresa') ? (int) $this->option('empresa') : null;
        if ($empresaId !== null) {
            $empresa = Empresa::find($empresaId);
            if (!$empresa) {
                return $this->failWith("Empresa #{$empresaId} não encontrada.");
            }
            $data = $observability->forEmpresa($empresa);
        } else {
            $data = $observability->metrics(null, 30);
        }

        $this->line((string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }

    private function handleKillSwitch(KillSwitchService $killSwitch, bool $halt): int
    {
        $empresaId = $this->option('empresa') ? (int) $this->option('empresa') : null;
        $motivo = (string) $this->option('motivo');

        if ($empresaId !== null) {
            $empresa = Empresa::find($empresaId);
            if (!$empresa) {
                return $this->failWith("Empresa #{$empresaId} não encontrada.");
            }
            if ($halt) {
                $killSwitch->haltTenant($empresa, $motivo);
                $this->info("Kill switch ativado para empresa #{$empresa->id}.");
            } else {
                $killSwitch->resumeTenant($empresa);
                $this->info("Kill switch desativado para empresa #{$empresa->id}.");
            }

            return self::SUCCESS;
        }

        $scope = (string) $this->option('scope');
        if ($halt) {
            $killSwitch->haltGlobal($scope, $motivo);
            $this->info("Kill switch global ativado no escopo '{$scope}'.");
        } else {
            $killSwitch->resumeGlobal($scope);
            $this->info("Kill switch global desativado no escopo '{$scope}'.");
        }

        return self::SUCCESS;
    }

    private function handleRecoverQueue(ObservabilityService $observability): int
    {
        $result = $observability->recoverFailedJobs(
            limit: (int) $this->option('limit'),
            dryRun: (bool) $this->option('dry-run'),
        );
        $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }

    private function handleBackupVerify(): int
    {
        $path = (string) $this->option('arquivo');
        if ($path === '' || !is_file($path)) {
            return $this->failWith('Informe --arquivo=<caminho> de um backup SQLite existente.');
        }

        try {
            $pdo = new PDO('sqlite:' . $path);
            $result = $pdo->query('PRAGMA integrity_check;')->fetchColumn();
            if ($result !== 'ok') {
                return $this->failWith("Integridade falhou: {$result}");
            }
            $tables = (int) $pdo->query("SELECT count(*) FROM sqlite_master WHERE type='table'")->fetchColumn();
            $this->info("Backup íntegro (PRAGMA integrity_check = ok, {$tables} tabelas).");

            return self::SUCCESS;
        } catch (\Throwable $e) {
            return $this->failWith('Falha ao verificar backup: ' . $e->getMessage());
        }
    }

    private function failWith(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
