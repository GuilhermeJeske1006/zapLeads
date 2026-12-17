<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\TenantOperationsController;
use App\Models\ApiUsage;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Domain;
use App\Models\Empresa;
use App\Models\SolutionTemplate;
use App\Models\TenantQuota;
use App\Models\User;
use App\Services\Admin\TenantLifecycle;
use App\Services\Operations\AuditLogger;
use App\Services\Operations\KillSwitchService;
use App\Services\Operations\ObservabilityService;
use App\Services\Templates\TemplateCatalog;
use App\Services\Templates\TenantProvisioner;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Superadmin operational console: brands, domains, tenants, modules, costs,
 * observability metrics, global/tenant kill switches, queue recovery, and audit logs.
 */
class OperationsController extends Controller
{
    private const STUDIO_TABS = ['projeto', 'dados', 'agentes', 'workflows', 'integracoes', 'templates', 'conhecimento', 'membros', 'operacoes'];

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

        app(TemplateCatalog::class)->syncDefaults();

        $since = now()->subDays($days);
        $empresas = Empresa::with(['brand:id,nome', 'quota', 'user:id,name,email', 'domains:id,empresa_id,hostname,status'])
            ->withCount(['agents', 'workflows'])
            ->orderBy('nome')
            ->limit(100)
            ->get();

        $anthropicByEmpresa = ApiUsage::where('created_at', '>=', $since)
            ->where('servico', 'anthropic')
            ->whereIn('empresa_id', $empresas->modelKeys())
            ->groupBy('empresa_id')
            ->selectRaw('empresa_id, sum(custo_usd) as usd, sum(quantidade) as calls')
            ->get()
            ->keyBy('empresa_id');

        return view('admin.operations.index', [
            'days' => $days,
            'metrics' => $this->observability->metrics(null, $days),
            'brands' => Brand::withCount(['empresas', 'domains'])->orderBy('nome')->get(),
            'domains' => Domain::with(['brand:id,nome', 'empresa:id,nome'])->orderBy('hostname')->limit(50)->get(),
            'empresas' => $empresas,
            'anthropicByEmpresa' => $anthropicByEmpresa,
            'templates' => SolutionTemplate::where('ativo', true)->orderBy('id')->get(),
            'auditLogs' => AuditLog::latest('id')->limit(50)->get(),
        ]);
    }

    public function tenants(Request $request): View
    {
        $search = $request->string('busca')->trim()->toString();
        $empresas = Empresa::query()
            ->with(['user:id,name,email', 'brand:id,nome'])
            ->addSelect(['project_status' => \App\Models\AgencyProject::select('status')
                ->whereColumn('empresa_id', 'empresas.id')->latest('id')->limit(1)])
            ->withExists([
                'whatsappChannels as channel_configured' => fn ($channels) => $channels->sendable(),
                'whatsappChannels as channel_ready' => fn ($channels) => $channels->sendable()->where('status', 'ready'),
            ])
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->whereLike('nome', "%{$search}%")
                ->orWhereLike('slug', "%{$search}%")
                ->orWhereHas('user', fn ($owner) => $owner->whereLike('email', "%{$search}%"))))
            ->orderBy('nome')
            ->orderBy('id')
            ->paginate(25)
            ->withQueryString();

        return view('admin.tenants.index', compact('empresas', 'search'));
    }

    /**
     * Dedicated guided wizard for creating and provisioning a new Empresa (Superadmin only).
     */
    public function createTenant(TemplateCatalog $catalog): View
    {
        $catalog->syncDefaults();

        return view('admin.tenants.create');
    }

    /**
     * Direct Superadmin entry point for managing custom Agents & Workflows per company.
     * Redirects to the selected (or first) company's studio, or shows an empty state if none exist.
     */
    public function agentsHub(Request $request): View|RedirectResponse
    {
        $requestedId = (int) $request->query('empresa', 0);
        $empresa = $requestedId > 0
            ? Empresa::find($requestedId)
            : Empresa::orderBy('nome')->first();

        if (!$empresa) {
            return view('admin.agents.empty');
        }

        $tab = $request->query('tab');

        return redirect()->route('admin.tenants.studio', [
            'empresa' => $empresa->id,
            'tab' => in_array($tab, self::STUDIO_TABS, true) ? $tab : 'agentes',
        ]);
    }

    /**
     * Opens the selected company's settings without switching the Superadmin's tenant session.
     */
    public function tenantStudio(Request $request, Empresa $empresa, TenantContext $tenants, TenantOperationsController $operations): View
    {
        $tab = in_array($request->query('tab'), self::STUDIO_TABS, true)
            ? (string) $request->query('tab')
            : 'dados';

        $this->audit->record(
            action: 'superadmin.tenant_studio_opened',
            actor: $request->user(),
            empresa: $empresa,
            targetType: 'empresa',
            targetId: $empresa->id,
            context: ['tab' => $tab],
            ipAddress: $request->ip(),
        );

        $operationsData = $tab === 'operacoes'
            ? $tenants->runAs($empresa, fn () => $operations->viewData($request->user(), $empresa))
            : null;

        $anthropic30dUsd = (float) ApiUsage::where('empresa_id', $empresa->id)
            ->where('servico', 'anthropic')
            ->where('created_at', '>=', now()->subDays(30))
            ->sum('custo_usd');

        $studioCounts = [
            'agentes' => $empresa->agents()->count(),
            'workflows' => $empresa->workflows()->count(),
            'integracoes' => \App\Models\Integration::where('empresa_id', $empresa->id)->count(),
            'conhecimento' => \App\Models\KnowledgeBase::where('empresa_id', $empresa->id)->count(),
        ];

        return view('platform.studio', [
            'empresa' => $empresa,
            'allEmpresas' => Empresa::orderBy('nome')->get(['id', 'nome']),
            'tab' => $tab,
            'operationsData' => $operationsData,
            'studioCounts' => $studioCounts,
            'anthropic30dUsd' => $anthropic30dUsd,
            'superadminMode' => true,
            'userRole' => 'superadmin',
            'canAdmin' => true,
        ]);
    }

    /**
     * Provisions a new independent Empresa (tenant) from a commercial SolutionTemplate.
     * Exclusively restricted to Superadmin.
     */
    public function provisionTenant(Request $request, TenantProvisioner $provisioner, TemplateCatalog $catalog): RedirectResponse
    {
        $catalog->syncDefaults();

        $data = $request->validate([
            'template_slug' => ['required', 'string', 'max:60'],
            'empresa_nome' => ['required', 'string', 'min:2', 'max:120'],
            'owner_email' => ['required', 'email'],
            'create_knowledge_base' => ['nullable', 'boolean'],
        ]);

        $owner = User::where('email', strtolower(trim((string) $data['owner_email'])))->first();
        if (!$owner) {
            return back()
                ->withErrors(['owner_email' => 'Usuário proprietário não encontrado com este e-mail.'])
                ->withInput();
        }

        try {
            $result = $provisioner->provisionFromTemplate($owner, (string) $data['template_slug'], [
                'empresa_nome' => (string) $data['empresa_nome'],
                'create_knowledge_base' => (bool) ($data['create_knowledge_base'] ?? false),
            ]);
        } catch (InvalidArgumentException $e) {
            return back()
                ->withErrors(['empresa_nome' => $e->getMessage()])
                ->withInput();
        }

        $created = $result['empresa'];

        $this->audit->record(
            action: 'superadmin.tenant_provisioned_from_template',
            actor: $request->user(),
            empresa: $created,
            targetType: 'empresa',
            targetId: $created->id,
            context: ['template' => $data['template_slug'], 'owner_id' => $owner->id],
            ipAddress: $request->ip(),
        );

        return back()->with('status', "Empresa '{$created->nome}' provisionada a partir do template '{$data['template_slug']}' para {$owner->email}.");
    }

    public function toggleTenantActive(Request $request, Empresa $empresa, TenantLifecycle $lifecycle): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', 'in:deactivate,reactivate']]);

        if ($data['action'] === 'deactivate') {
            $lifecycle->deactivate($empresa, $request->user());
            $message = "Empresa '{$empresa->nome}' desativada: catálogo, bots, piloto automático e motor de IA parados.";
        } else {
            $lifecycle->reactivate($empresa, $request->user());
            $message = "Empresa '{$empresa->nome}' reativada. Ligue o bot e o piloto automático de novo quando quiser.";
        }

        return redirect()->route('admin.tenants.studio', ['empresa' => $empresa, 'tab' => 'dados'])->with('success', $message);
    }

    public function destroyTenant(Request $request, Empresa $empresa, TenantLifecycle $lifecycle): RedirectResponse
    {
        $data = $request->validate(['confirmacao' => ['required', 'string', 'max:120']]);
        $nome = $empresa->nome;

        try {
            $lifecycle->delete($empresa, $data['confirmacao'], $request->user());
        } catch (InvalidArgumentException $e) {
            return redirect()->route('admin.tenants.studio', ['empresa' => $empresa, 'tab' => 'dados'])
                ->withErrors(['confirmacao' => $e->getMessage()], 'tenantDeletion');
        }

        return redirect()->route('admin.tenants.index')->with('success', "Empresa '{$nome}' excluída com todos os seus dados.");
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
                $this->killSwitch->haltTenant($empresa, (string) ($data['reason'] ?? 'Acionado pelo superadmin'), $request->user());
            } else {
                $this->killSwitch->resumeTenant($empresa, $request->user());
            }
        } else {
            $scope = (string) ($data['scope'] ?? KillSwitchService::SCOPE_AGENT_ENGINE);
            if ($data['action'] === 'halt') {
                $this->killSwitch->haltGlobal($scope, (string) ($data['reason'] ?? 'Acionado pelo superadmin'), $request->user());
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
