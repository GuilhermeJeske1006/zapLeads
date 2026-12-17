<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\KnowledgeBase;
use App\Services\Operations\KillSwitchService;
use App\Services\Operations\ObservabilityService;
use App\Services\Operations\RoleAccessService;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Tenant operations panel for tenant admins (owner/admin) and operators (RBAC).
 * - Operators can inspect operational dashboards, agents, channels, conversations, and reports.
 * - Only tenant owner/admin (or authorized brand/master admin) can toggle tenant kill switches.
 */
class TenantOperationsController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenants,
        private readonly RoleAccessService $access,
        private readonly ObservabilityService $observability,
        private readonly KillSwitchService $killSwitch,
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        $empresa = $this->tenants->empresa() ?? $user?->resolvedEmpresa();
        if (!$empresa && $user?->isMasterAdmin()) {
            return redirect()->route('admin.operations.index');
        }
        abort_unless($empresa && $this->access->canOperateTenant($user, $empresa), 403);

        return view('operations.tenant', $this->viewData($user, $empresa));
    }

    /** @return array<string, mixed> */
    public function viewData(?\App\Models\User $user, \App\Models\Empresa $empresa): array
    {
        $snapshot = $this->observability->forEmpresa($empresa, 30);

        return [
            'empresa' => $empresa,
            'canAdmin' => $this->access->canAdminTenant($user, $empresa),
            'role' => $user?->roleIn($empresa) ?? ($user?->isMasterAdmin() ? 'superadmin' : 'operator'),
            'agents' => $empresa->agents()->orderBy('id')->get(),
            'channels' => $empresa->whatsappChannels()->orderBy('id')->get(),
            'integrations' => $empresa->integrations()->orderBy('nome')->get(),
            'knowledgeBases' => KnowledgeBase::where('empresa_id', $empresa->id)->orderBy('nome')->get(),
            'leadsCount' => $empresa->leads()->count(),
            'conversationsCount' => $empresa->conversations()->count(),
            'metrics' => $snapshot['metrics'],
            'usage' => $snapshot['usage'],
            'auditLogs' => AuditLog::where('empresa_id', $empresa->id)->latest('id')->limit(20)->get(),
        ];
    }

    public function toggleKillSwitch(Request $request): RedirectResponse
    {
        $user = $request->user();
        $empresa = $this->tenants->empresa() ?? $user?->resolvedEmpresa();
        abort_unless($empresa && $this->access->canAdminTenant($user, $empresa), 403);

        $data = $request->validate([
            'action' => ['required', 'in:halt,resume'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        if ($data['action'] === 'halt') {
            $this->killSwitch->haltTenant($empresa, (string) ($data['reason'] ?? 'Pausado pelo administrador do tenant'), $user);
        } else {
            $this->killSwitch->resumeTenant($empresa, $user);
        }

        return back()->with('status', 'Kill switch do tenant atualizado.');
    }
}
