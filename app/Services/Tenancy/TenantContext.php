<?php

namespace App\Services\Tenancy;

use App\Models\Empresa;
use InvalidArgumentException;
use RuntimeException;

/**
 * Explicit active tenant (Empresa) for the current HTTP request, queued job, webhook or CLI run.
 * Never populated from untrusted client parameters; always cleared between requests and jobs.
 */
class TenantContext
{
    private ?int $tenantId = null;

    private ?Empresa $empresa = null;

    public function set(Empresa|int|null $tenant): void
    {
        if ($tenant instanceof Empresa) {
            $this->tenantId = $tenant->id;
            $this->empresa = $tenant;

            return;
        }

        if (is_int($tenant) && $tenant <= 0) {
            throw new InvalidArgumentException('Tenant ID must be a positive integer.');
        }

        $this->tenantId = $tenant;
        $this->empresa = null;
    }

    public function clear(): void
    {
        $this->tenantId = null;
        $this->empresa = null;
    }

    public function has(): bool
    {
        return $this->tenantId !== null;
    }

    public function id(): ?int
    {
        return $this->tenantId;
    }

    public function requireId(): int
    {
        if ($this->tenantId === null) {
            throw new RuntimeException('No active tenant in TenantContext.');
        }

        return $this->tenantId;
    }

    public function empresa(): ?Empresa
    {
        if ($this->empresa === null && $this->tenantId !== null) {
            $this->empresa = Empresa::find($this->tenantId);
        }

        return $this->empresa;
    }

    /**
     * Runs $callback with $tenant active and restores the previous context afterwards, even on error.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function runAs(Empresa|int $tenant, callable $callback): mixed
    {
        $previousId = $this->tenantId;
        $previousEmpresa = $this->empresa;

        $this->set($tenant);

        try {
            return $callback();
        } finally {
            $this->tenantId = $previousId;
            $this->empresa = $previousEmpresa;
        }
    }

    /** Segregated cache key for the active (or given) tenant. */
    public function cacheKey(string $suffix, Empresa|int|null $tenant = null): string
    {
        $id = $this->resolveId($tenant);

        return "tenant:{$id}:{$suffix}";
    }

    /** Segregated storage path prefix for the active (or given) tenant. Rejects path traversal. */
    public function storagePath(string $path = '', Empresa|int|null $tenant = null): string
    {
        $id = $this->resolveId($tenant);
        $clean = ltrim(str_replace('\\', '/', $path), '/');

        if ($clean !== '' && (str_contains($clean, '..') || str_contains($clean, "\0"))) {
            throw new InvalidArgumentException('Invalid storage path.');
        }

        return $clean === '' ? "tenants/{$id}" : "tenants/{$id}/{$clean}";
    }

    private function resolveId(Empresa|int|null $tenant): int
    {
        if ($tenant instanceof Empresa) {
            return (int) $tenant->id;
        }
        if (is_int($tenant)) {
            if ($tenant <= 0) {
                throw new InvalidArgumentException('Tenant ID must be a positive integer.');
            }

            return $tenant;
        }

        return $this->requireId();
    }
}
