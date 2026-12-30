<?php

namespace App\Http\Controllers;

use App\Models\Empresa;
use App\Services\Operations\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Explicit active-tenant session switcher for users belonging to multiple Empresas.
 * Strictly verifies membership on the backend.
 */
class TenantSwitchController extends Controller
{
    public function __invoke(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'empresa_id' => ['required', 'integer', 'min:1'],
        ]);

        $user = $request->user();
        $targetId = (int) $data['empresa_id'];

        abort_unless($user && $user->belongsToEmpresa($targetId), 403);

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
