<?php

namespace App\Http\Middleware;

use App\Services\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets TenantContext from the authenticated user's authorized Empresa, never from request parameters,
 * and always clears it when the request finishes.
 */
class SetTenantContext
{
    public function __construct(
        private readonly TenantContext $tenants,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $empresa = null;

        if ($user) {
            $sessionTenantId = $request->hasSession() ? (int) $request->session()->get('active_tenant_id', 0) : 0;
            if ($sessionTenantId > 0 && $user->belongsToEmpresa($sessionTenantId)) {
                $empresa = \App\Models\Empresa::find($sessionTenantId);
            } else {
                if ($sessionTenantId > 0 && $request->hasSession()) {
                    $request->session()->forget('active_tenant_id');
                }
                $empresa = $user->resolvedEmpresa();
            }
        }

        $this->tenants->set($empresa);

        try {
            return $next($request);
        } finally {
            $this->tenants->clear();
        }
    }
}
