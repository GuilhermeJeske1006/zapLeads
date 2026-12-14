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
    public function __construct(private readonly TenantContext $tenants) {}

    public function handle(Request $request, Closure $next): Response
    {
        $empresa = $request->user()?->resolvedEmpresa();
        $this->tenants->set($empresa);

        try {
            return $next($request);
        } finally {
            $this->tenants->clear();
        }
    }
}
