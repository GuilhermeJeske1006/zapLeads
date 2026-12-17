<?php

namespace App\Console\Commands;

use App\Models\Domain;
use App\Services\Operations\AuditLogger;
use App\Services\WhiteLabel\DomainService;
use Illuminate\Console\Command;

/**
 * Periodic custom-domain health check: verifies DNS ownership/CNAME drift, checks TLS renewal
 * status, and disables compromised/abandoned domains automatically to prevent takeover.
 */
class RefreshDomains extends Command
{
    protected $signature = 'domains:refresh {--dry-run : Lista os domínios elegíveis sem alterar estado}';

    protected $description = 'Verifica drift de DNS e renovação de TLS nos domínios white label.';

    public function handle(DomainService $domains, AuditLogger $audit): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $candidates = Domain::whereIn('status', [
            Domain::STATUS_PENDING,
            Domain::STATUS_VERIFIED,
            Domain::STATUS_PROVISIONING,
            Domain::STATUS_ACTIVE,
            Domain::STATUS_FAILED,
        ])->orderBy('id')->get();

        if ($dryRun) {
            $this->info("Dry-run: {$candidates->count()} domínio(s) elegível(is) para verificação.");
            foreach ($candidates as $d) {
                $this->line("- {$d->hostname} (status={$d->status}, tls={$d->tls_status})");
            }

            return self::SUCCESS;
        }

        $checked = 0;
        $disabled = 0;
        $active = 0;

        foreach ($candidates as $domain) {
            $wasActive = $domain->isActive();
            $updated = $domains->refreshStatus($domain);
            $checked++;

            if ($updated->status === Domain::STATUS_DISABLED) {
                $disabled++;
                if ($wasActive) {
                    $audit->record(
                        action: 'domain.disabled_by_drift',
                        brand: $updated->brand,
                        targetType: 'domain',
                        targetId: $updated->id,
                        context: ['hostname' => $updated->hostname, 'reason' => $updated->last_error],
                    );
                }
            } elseif ($updated->isActive()) {
                $active++;
            }
        }

        $this->info("Verificados: {$checked} | Ativos: {$active} | Desativados por drift: {$disabled}");

        return self::SUCCESS;
    }
}
