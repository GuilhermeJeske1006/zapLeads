<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Brand;
use App\Services\Operations\AuditLogger;
use App\Services\Operations\ObservabilityService;
use App\Services\Operations\RoleAccessService;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Brand Admin panel: strictly scoped to Empresas, domains, metrics, and audit logs
 * belonging to the explicitly authorized Brand. Never leaks other brands or global data.
 */
class BrandPanelController extends Controller
{
    public function __construct(
        private readonly RoleAccessService $access,
        private readonly ObservabilityService $observability,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request, Brand $brand): View
    {
        abort_unless($this->access->canAccessBrandPanel($request->user(), $brand), 403);

        $empresas = $brand->empresas()->with('quota')->orderBy('nome')->get();
        $empresaIds = $empresas->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        $this->audit->record(
            action: 'brand_admin.panel_viewed',
            actor: $request->user(),
            brand: $brand,
            targetType: 'brand',
            targetId: $brand->id,
            context: ['empresas_count' => count($empresaIds)],
            ipAddress: $request->ip(),
        );

        $domains = $brand->domains()->orderBy('hostname')->get();
        $domains->each->setRelation('brand', $brand);

        return view('brand.panel', [
            'brand' => $brand,
            'empresas' => $empresas,
            'domains' => $domains,
            'metrics' => $empresaIds !== [] ? $this->observability->metrics($empresaIds, 30) : null,
            'auditLogs' => AuditLog::where('brand_id', $brand->id)->latest('id')->limit(30)->get(),
        ]);
    }
}
