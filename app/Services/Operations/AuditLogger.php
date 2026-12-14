<?php

namespace App\Services\Operations;

use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Tools\LogRedactor;

/** Persists immutable operational and security audit entries with PII and secrets redacted. */
class AuditLogger
{
    public function record(
        string $action,
        ?User $actor = null,
        ?Empresa $empresa = null,
        ?Brand $brand = null,
        ?string $targetType = null,
        ?int $targetId = null,
        array $context = [],
        ?string $correlationId = null,
        ?string $ipAddress = null,
    ): AuditLog {
        $resolvedBrandId = $brand?->id ?? ($empresa?->brand_id ? (int) $empresa->brand_id : null);

        return AuditLog::create([
            'empresa_id' => $empresa?->id,
            'brand_id' => $resolvedBrandId,
            'actor_user_id' => $actor?->id,
            'actor_role' => $this->resolveRole($actor, $empresa, $brand),
            'action' => mb_substr(trim($action), 0, 80),
            'target_type' => $targetType ? mb_substr($targetType, 0, 60) : null,
            'target_id' => $targetId,
            'correlation_id' => $correlationId ? mb_substr($correlationId, 0, 64) : null,
            'context' => LogRedactor::redactPii($context),
            'ip_address' => $ipAddress ? mb_substr($ipAddress, 0, 45) : null,
            'created_at' => now(),
        ]);
    }

    private function resolveRole(?User $actor, ?Empresa $empresa, ?Brand $brand): ?string
    {
        if (!$actor) {
            return 'system';
        }
        if ($actor->isMasterAdmin()) {
            return 'superadmin';
        }
        if ($brand && $actor->isBrandAdmin($brand)) {
            return 'brand_admin';
        }
        if ($empresa) {
            return $actor->roleIn($empresa) ?? 'user';
        }

        return 'user';
    }
}
