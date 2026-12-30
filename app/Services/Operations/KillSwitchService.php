<?php

namespace App\Services\Operations;

use App\Models\Empresa;
use App\Models\TenantQuota;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

/**
 * Operational kill switch (global by scope and per-tenant). Halts automation immediately
 * without redeployment and audits every toggle.
 */
class KillSwitchService
{
    public const SCOPE_ALL = 'all';
    public const SCOPE_AGENT_ENGINE = 'agent_engine';
    public const SCOPE_PROSPECTING = 'prospecting';

    public const SCOPES = [
        self::SCOPE_ALL,
        self::SCOPE_AGENT_ENGINE,
        self::SCOPE_PROSPECTING,
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    public function isHalted(?Empresa $empresa = null, string $scope = self::SCOPE_AGENT_ENGINE): bool
    {
        $this->assertValidScope($scope);

        if ($this->isGlobalHalted(self::SCOPE_ALL) || $this->isGlobalHalted($scope)) {
            return true;
        }

        if ($empresa !== null) {
            $quota = TenantQuota::where('empresa_id', $empresa->id)->first();
            if ($quota?->kill_switch_active) {
                return true;
            }
        }

        return false;
    }

    /** Automation may run for this company: not paused by the team and no kill switch on. */
    public function permitsAutomation(?Empresa $empresa, string $scope, bool $activating = false): bool
    {
        return $empresa !== null
            && ($activating || !Empresa::whereKey($empresa->id)->whereNotNull('operacao_pausada_at')->exists())
            && !$this->isHalted($empresa, $scope);
    }

    public function isGlobalHalted(string $scope = self::SCOPE_ALL): bool
    {
        $this->assertValidScope($scope);

        return (bool) Cache::get($this->cacheKey($scope), false);
    }

    public function haltGlobal(string $scope, string $reason, ?User $actor = null): void
    {
        $this->assertValidScope($scope);
        Cache::forever($this->cacheKey($scope), [
            'active' => true,
            'reason' => mb_substr(trim($reason), 0, 255),
            'at' => now()->toIso8601String(),
        ]);

        $this->audit->record(
            action: 'kill_switch.global_halted',
            actor: $actor,
            targetType: 'kill_switch',
            context: ['scope' => $scope, 'reason' => $reason],
        );
    }

    public function resumeGlobal(string $scope, ?User $actor = null): void
    {
        $this->assertValidScope($scope);
        Cache::forget($this->cacheKey($scope));

        $this->audit->record(
            action: 'kill_switch.global_resumed',
            actor: $actor,
            targetType: 'kill_switch',
            context: ['scope' => $scope],
        );
    }

    public function haltTenant(Empresa $empresa, string $reason, ?User $actor = null): TenantQuota
    {
        $quota = TenantQuota::updateOrCreate(
            ['empresa_id' => $empresa->id],
            [
                'kill_switch_active' => true,
                'kill_switch_reason' => mb_substr(trim($reason), 0, 255),
                'kill_switch_at' => now(),
            ],
        );

        $this->audit->record(
            action: 'kill_switch.tenant_halted',
            actor: $actor,
            empresa: $empresa,
            targetType: 'empresa',
            targetId: $empresa->id,
            context: ['reason' => $reason],
        );

        return $quota;
    }

    public function resumeTenant(Empresa $empresa, ?User $actor = null): TenantQuota
    {
        $quota = TenantQuota::updateOrCreate(
            ['empresa_id' => $empresa->id],
            [
                'kill_switch_active' => false,
                'kill_switch_reason' => null,
                'kill_switch_at' => null,
            ],
        );

        $this->audit->record(
            action: 'kill_switch.tenant_resumed',
            actor: $actor,
            empresa: $empresa,
            targetType: 'empresa',
            targetId: $empresa->id,
        );

        return $quota;
    }

    /** @return array<string, bool> */
    public function globalStates(): array
    {
        $states = [];
        foreach (self::SCOPES as $scope) {
            $states[$scope] = $this->isGlobalHalted($scope);
        }

        return $states;
    }

    private function cacheKey(string $scope): string
    {
        return "platform:kill_switch:{$scope}";
    }

    private function assertValidScope(string $scope): void
    {
        if (!in_array($scope, self::SCOPES, true)) {
            throw new InvalidArgumentException("Invalid kill switch scope: {$scope}");
        }
    }
}
