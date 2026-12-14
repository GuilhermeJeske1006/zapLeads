<?php

namespace App\Http\Middleware;

use App\Models\Domain;
use App\Services\Tenancy\TenantContext;
use App\Services\WhiteLabel\BrandContext;
use App\Services\WhiteLabel\ModuleRegistry;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces that hostname never grants access on its own:
 * - Tenant-bound domains require authorized membership in that exact Empresa.
 * - Admin domains require master admin privileges.
 * - Backend routes enforce enabled modules for the active brand/domain/empresa.
 */
class EnsureDomainAccess
{
    public function __construct(
        private readonly BrandContext $brand,
        private readonly TenantContext $tenants,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $domain = $this->brand->domain();

        if ($user && $domain) {
            if ($domain->tipo === Domain::TYPE_ADMIN && !$user->isMasterAdmin()) {
                abort(403);
            }

            if ($domain->empresa_id !== null) {
                if (!$user->belongsToEmpresa((int) $domain->empresa_id)) {
                    abort(403);
                }
                $this->tenants->set((int) $domain->empresa_id);
            }
        }

        $routeName = $request->route()?->getName();
        $module = ModuleRegistry::forRoute($routeName);
        if ($module !== null) {
            $empresa = $this->tenants->empresa() ?? $user?->resolvedEmpresa();
            if (!$this->brand->hasModule($module, $empresa)) {
                abort(403);
            }
        }

        return $next($request);
    }
}
