<?php

namespace App\Services\Prospecting;

use App\Models\ContactPermission;
use App\Models\Empresa;
use App\Support\Phone;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ContactPermissionService
{
    public function allows(int $empresaId, ?string $phone): bool
    {
        return $phone !== null && ContactPermission::where('empresa_id', $empresaId)
            ->where('telefone_e164', $phone)->where('purpose', 'prospecting')
            ->where('granted_at', '<=', now())->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists();
    }

    /** A revoked permission always blocks; a missing one only when the rule is on. */
    public function blocks(int $empresaId, ?string $phone): bool
    {
        if ($this->allows($empresaId, $phone)) {
            return false;
        }

        return config('prospecting.require_permission') || ContactPermission::where('empresa_id', $empresaId)
            ->where('telefone_e164', $phone)->where('purpose', 'prospecting')->whereNotNull('revoked_at')->exists();
    }

    public function grant(Empresa $empresa, string $phone, string $source, string $evidence, ?int $actorId = null, ?CarbonInterface $expiresAt = null): ContactPermission
    {
        $phone = Phone::canonical($phone, $empresa->country ?: 'BR');
        if (!$phone || !in_array($source, ['form', 'written_request', 'recorded_permission'], true)
            || mb_strlen(trim($evidence)) < 10 || mb_strlen($evidence) > 2000
            || ($actorId !== null && (int) $empresa->user_id !== $actorId)
            || ($expiresAt !== null && $expiresAt->lte(now()))) {
            throw ValidationException::withMessages(['permissionEvidence' => __('prospecting.permission_invalid')]);
        }

        return DB::transaction(function () use ($empresa, $phone, $source, $evidence, $actorId, $expiresAt) {
            Empresa::whereKey($empresa->id)->lockForUpdate()->firstOrFail();
            $this->revoke($empresa->id, $phone);

            return ContactPermission::create([
                'empresa_id' => $empresa->id, 'telefone_e164' => $phone, 'purpose' => 'prospecting',
                'source' => $source, 'evidence' => trim($evidence), 'recorded_by' => $actorId,
                'granted_at' => now(), 'expires_at' => $expiresAt,
            ]);
        });
    }

    public function revoke(int $empresaId, string $phone): void
    {
        ContactPermission::where('empresa_id', $empresaId)->where('telefone_e164', $phone)
            ->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }
}
