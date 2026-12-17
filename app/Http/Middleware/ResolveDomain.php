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
        $platformHost = $this->isAllowedPlatformHost($host);

        // A row can never take the platform's own address down, nor hand it to one empresa or to admins only.
        if ($domain !== null && $platformHost
            && (!$domain->isActive() || !$domain->brand?->ativo || $domain->empresa_id !== null || $domain->tipo === Domain::TYPE_ADMIN)) {
            $domain = null;
        }

        if ($domain !== null) {
            if ((!$domain->isActive() && !$domain->canPreviewLocally($request)) || !$domain->brand?->ativo) {
                abort(404);
            }
            $this->brand->set($domain, $domain->brand);
        } elseif (!$platformHost) {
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
