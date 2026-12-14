<?php

namespace App\Http\Controllers;

use App\Models\Empresa;
use App\Services\Operations\AuditLogger;
use App\Services\WhiteLabel\BrandContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Explicit active-tenant session switcher for users belonging to multiple Empresas.
 * Strictly verifies membership on the backend and blocks switching away from a tenant-bound domain.
 */
class TenantSwitchController extends Controller
{
    public function __invoke(Request $request, BrandContext $brand, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'empresa_id' => ['required', 'integer', 'min:1'],
        ]);

        $user = $request->user();
        $targetId = (int) $data['empresa_id'];

        abort_unless($user && $user->belongsToEmpresa($targetId), 403);

        // Tenant-bound custom domains cannot switch to a different Empresa.
        $domain = $brand->domain();
        if ($domain?->empresa_id !== null && (int) $domain->empresa_id !== $targetId) {
            abort(403);
        }

        $empresa = Empresa::findOrFail($targetId);
        $request->session()->put('active_tenant_id', $empresa->id);

        $audit->record(
            action: 'tenancy.switched_active_tenant',
            actor: $user,
            empresa: $empresa,
            targetType: 'empresa',
            targetId: $empresa->id,
            ipAddress: $request->ip(),
        );

        return back()->with('status', "Empresa ativa alterada para {$empresa->nome}.");
    }
}
