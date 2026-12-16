<?php

namespace App\Services\Admin;

use App\Models\Domain;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Operations\AuditLogger;
use App\Services\Operations\KillSwitchService;
use App\Services\WhiteLabel\DomainService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * Superadmin: deactivates, reactivates and deletes an empresa (tenant).
 * Deleting is only possible after deactivating, and wipes every tenant row (FKs cascade).
 */
class TenantLifecycle
{
    public function __construct(
        private readonly KillSwitchService $killSwitch,
        private readonly DomainService $domains,
        private readonly AuditLogger $audit,
    ) {}

    /** Stops the public catalog, the bots, the autopilot and every agent/tool/workflow run of the empresa. */
    public function deactivate(Empresa $empresa, User $actor): void
    {
        $empresa->update([
            'ativo' => false,
            'bot_ativo' => false,
            'piloto_ativo' => false,
            'prospeccao_envio_automatico' => false,
        ]);
        $this->killSwitch->haltTenant($empresa, 'Empresa desativada pelo superadmin', $actor);
        $this->audit->record(action: 'superadmin.tenant_deactivated', actor: $actor, empresa: $empresa, targetType: 'empresa', targetId: $empresa->id);
    }

    /** The catalog and the AI engine come back; bot, autopilot and automatic sending stay off until turned on again. */
    public function reactivate(Empresa $empresa, User $actor): void
    {
        $empresa->update(['ativo' => true]);
        $this->killSwitch->resumeTenant($empresa, $actor);
        $this->audit->record(action: 'superadmin.tenant_reactivated', actor: $actor, empresa: $empresa, targetType: 'empresa', targetId: $empresa->id);
    }

    public function delete(Empresa $empresa, string $confirmation, User $actor): void
    {
        if ($empresa->ativo) {
            throw new InvalidArgumentException('Desative a empresa antes de excluí-la.');
        }
        if (trim($confirmation) !== (string) $empresa->slug) {
            throw new InvalidArgumentException("Digite exatamente '{$empresa->slug}' para confirmar a exclusão.");
        }

        // Custom domains keep pointing here otherwise: revoke TLS and rotate their DNS token first.
        Domain::where('empresa_id', $empresa->id)->where('status', '!=', Domain::STATUS_DISABLED)->get()
            ->each(fn (Domain $domain) => $this->domains->disable($domain, 'Empresa excluída'));

        $this->audit->record(
            action: 'superadmin.tenant_deleted',
            actor: $actor,
            empresa: $empresa,
            targetType: 'empresa',
            targetId: $empresa->id,
            context: ['nome' => $empresa->nome, 'slug' => $empresa->slug, 'owner_id' => $empresa->user_id],
        );

        $logo = $empresa->logo;
        DB::transaction(fn () => $empresa->delete());
        if ($logo) {
            Storage::disk('public')->delete($logo);
        }
    }
}
