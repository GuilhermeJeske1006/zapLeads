<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Domain;
use App\Models\Empresa;
use App\Models\TenantQuota;
use App\Services\Operations\AuditLogger;
use App\Services\Operations\KillSwitchService;
use App\Services\Operations\ObservabilityService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Superadmin operational console: brands, domains, tenants, modules, costs,
 * observability metrics, global/tenant kill switches, queue recovery, and audit logs.
 */
class OperationsController extends Controller
{
    public function __construct(
        private readonly ObservabilityService $observability,
        private readonly KillSwitchService $killSwitch,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): View
    {
        $days = in_array((int) $request->query('dias'), [7, 30, 90], true) ? (int) $request->query('dias') : 30;

        $this->audit->record(
            action: 'superadmin.operations_viewed',
            actor: $request->user(),
            targetType: 'platform',
            context: ['days' => $days],
            ipAddress: $request->ip(),
        );

        return view('admin.operations.index', [
            'days' => $days,
            'metrics' => $this->observability->metrics(null, $days),
            'brands' => Brand::withCount(['empresas', 'domains'])->orderBy('nome')->get(),
            'domains' => Domain::with(['brand:id,nome', 'empresa:id,nome'])->orderBy('hostname')->limit(50)->get(),
            'empresas' => Empresa::with(['brand:id,nome', 'quota'])->orderBy('nome')->limit(100)->get(),
            'auditLogs' => AuditLog::latest('id')->limit(50)->get(),
        ]);
    }

    public function toggleKillSwitch(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:halt,resume'],
            'scope' => ['nullable', 'in:' . implode(',', KillSwitchService::SCOPES)],
            'empresa_id' => ['nullable', 'integer', 'exists:empresas,id'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        if (!empty($data['empresa_id'])) {
            $empresa = Empresa::findOrFail((int) $data['empresa_id']);
            if ($data['action'] === 'halt') {
                $this->killSwitch->haltTenant($empresa, (string) ($data['reason'] ?: 'Acionado pelo superadmin'), $request->user());
            } else {
                $this->killSwitch->resumeTenant($empresa, $request->user());
            }
        } else {
            $scope = (string) ($data['scope'] ?: KillSwitchService::SCOPE_AGENT_ENGINE);
            if ($data['action'] === 'halt') {
                $this->killSwitch->haltGlobal($scope, (string) ($data['reason'] ?: 'Acionado pelo superadmin'), $request->user());
            } else {
                $this->killSwitch->resumeGlobal($scope, $request->user());
            }
        }

        return back()->with('status', 'Kill switch atualizado.');
    }

    public function recoverQueue(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        $result = $this->observability->recoverFailedJobs(
            limit: (int) ($data['limit'] ?? 20),
            dryRun: (bool) ($data['dry_run'] ?? false),
            actor: $request->user(),
        );

        return back()->with('status', "Fila verificada: {$result['found']} falhos, {$result['retried']} reenfileirados.");
    }

    public function updateQuota(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'empresa_id' => ['required', 'integer', 'exists:empresas,id'],
            'monthly_agent_runs_limit' => ['nullable', 'integer', 'min:1', 'max:10000000'],
            'monthly_delegations_limit' => ['nullable', 'integer', 'min:1', 'max:10000000'],
            'monthly_cost_usd_limit' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'implantation_fee_cents' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'implantation_status' => ['required', 'in:' . implode(',', TenantQuota::IMPLANTATION_STATUSES)],
            'implantation_notes' => ['nullable', 'string', 'max:255'],
        ]);

        $empresa = Empresa::findOrFail((int) $data['empresa_id']);
        $quota = TenantQuota::updateOrCreate(
            ['empresa_id' => $empresa->id],
            [
                'monthly_agent_runs_limit' => $data['monthly_agent_runs_limit'] ?? null,
                'monthly_delegations_limit' => $data['monthly_delegations_limit'] ?? null,
                'monthly_cost_usd_limit' => isset($data['monthly_cost_usd_limit']) ? (float) $data['monthly_cost_usd_limit'] : null,
                'implantation_fee_cents' => (int) ($data['implantation_fee_cents'] ?? 0),
                'implantation_status' => $data['implantation_status'],
                'implantation_notes' => isset($data['implantation_notes']) && trim((string) $data['implantation_notes']) !== ''
                    ? trim((string) $data['implantation_notes'])
                    : null,
            ],
        );

        $this->audit->record(
            action: 'superadmin.tenant_quota_updated',
            actor: $request->user(),
            empresa: $empresa,
            targetType: 'tenant_quota',
            targetId: $quota->id,
            context: [
                'monthly_agent_runs_limit' => $quota->monthly_agent_runs_limit,
                'monthly_delegations_limit' => $quota->monthly_delegations_limit,
                'monthly_cost_usd_limit' => $quota->monthly_cost_usd_limit,
                'implantation_fee_cents' => $quota->implantation_fee_cents,
                'implantation_status' => $quota->implantation_status,
            ],
            ipAddress: $request->ip(),
        );

        return back()->with('status', "Franquias e implantação atualizadas para {$empresa->nome}.");
    }
}
