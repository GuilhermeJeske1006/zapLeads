<?php

namespace App\Http\Controllers;

use App\Models\Empresa;
use App\Services\Tenancy\TenantContext;

abstract class Controller
{
    /**
     * Resolves the active tenant Empresa for the authenticated user without ever
     * auto-creating a ghost Empresa for a pure Superadmin.
     */
    protected function resolveTenantEmpresa(): ?Empresa
    {
        $user = auth()->user();
        if (!$user) {
            return null;
        }

        $empresa = app(TenantContext::class)->empresa() ?? $user->resolvedEmpresa();
        if ($empresa) {
            return $empresa;
        }

        if ($user->isMasterAdmin()) {
            return null;
        }

        return $user->empresa()->firstOrCreate([]);
    }
}
