<?php

namespace App\Http\Middleware;

use App\Services\Tenancy\TenantContext;
use App\Services\WhiteLabel\BrandContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets TenantContext from the authenticated user's authorized Empresa, never from request parameters,
 * applies the active Empresa's Brand when no custom domain already resolved one (outside superadmin/public routes),
 * and always clears both contexts when the request finishes.
 */
class SetTenantContext
{
    public function __construct(
        private readonly TenantContext $tenants,
        private readonly BrandContext $brand,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $empresa = null;

        if ($user) {
            $sessionTenantId = $request->hasSession() ? (int) $request->session()->get('active_tenant_id', 0) : 0;
            // A tenant's own domain wins over the session choice (Livewire updates included).
            $domainTenantId = (int) ($this->brand->domain()?->empresa_id ?? 0);
            if ($domainTenantId > 0 && $user->belongsToEmpresa($domainTenantId)) {
                $empresa = \App\Models\Empresa::find($domainTenantId);
            } elseif ($sessionTenantId > 0 && $user->belongsToEmpresa($sessionTenantId)) {
                $empresa = \App\Models\Empresa::find($sessionTenantId);
            } else {
                if ($sessionTenantId > 0 && $request->hasSession()) {
                    $request->session()->forget('active_tenant_id');
                }
                $empresa = $user->resolvedEmpresa();
            }
        }

        $this->tenants->set($empresa);

        $brandAppliedFromTenant = false;
        if (
            $empresa !== null
            && $empresa->brand_id !== null
            && $this->brand->brand() === null
            && !$this->skipsTenantBranding($request)
        ) {
            $tenantBrand = $empresa->brand;
            if ($tenantBrand?->ativo) {
                $this->brand->set(null, $tenantBrand);
                $brandAppliedFromTenant = true;
            }
        }

        try {
            return $next($request);
        } finally {
            $this->tenants->clear();
            if ($brandAppliedFromTenant) {
                $this->brand->clear();
            }
        }
    }

    private function skipsTenantBranding(Request $request): bool
    {
        return $request->routeIs('admin.*', 'brand.config', 'catalogo.*')
            || $request->is('admin', 'admin/*', 'brand-config', 'loja/*');
    }
}
