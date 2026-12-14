<?php

namespace App\Http\Middleware;

use App\Models\Domain;
use App\Services\WhiteLabel\BrandContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the incoming hostname into BrandContext using an allowlist and verified active domains.
 * Unknown or unverified domains fail safely with 404 — never falling back to another tenant.
 * Webhooks and health endpoints are skipped because they resolve tenants by authenticated channel.
 */
class ResolveDomain
{
    public function __construct(private readonly BrandContext $brand) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (!config('domains.enabled') || $this->bypassesDomainCheck($request)) {
            $this->brand->clear();

            return $next($request);
        }

        $host = strtolower(trim($request->getHost()));
        $domain = $host !== '' ? Domain::with('brand')->where('hostname', $host)->first() : null;

        if ($domain !== null) {
            if (!$domain->isActive() || !$domain->brand?->ativo) {
                abort(404);
            }
            $this->brand->set($domain, $domain->brand);
        } elseif (!$this->isAllowedPlatformHost($host)) {
            abort(404);
        } else {
            $this->brand->clear();
        }

        try {
            return $next($request);
        } finally {
            $this->brand->clear();
        }
    }

    private function bypassesDomainCheck(Request $request): bool
    {
        return $request->is('webhook/*')
            || $request->is('up')
            || $request->is('operations/health');
    }

    private function isAllowedPlatformHost(string $host): bool
    {
        $allowed = array_map(
            static fn (mixed $item) => strtolower(trim((string) $item)),
            (array) config('domains.allowed_hosts', []),
        );

        return $host !== '' && in_array($host, $allowed, true);
    }
}
