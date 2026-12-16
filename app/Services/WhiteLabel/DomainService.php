<?php

namespace App\Services\WhiteLabel;

use App\Models\Brand;
use App\Models\Domain;
use App\Models\Empresa;
use App\Services\WhiteLabel\Contracts\DnsLookup;
use App\Services\WhiteLabel\Contracts\DnsLookupException;
use App\Services\WhiteLabel\Contracts\TlsProvisioner;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Manages the full custom domain lifecycle: registration, DNS ownership & CNAME verification,
 * TLS provisioning via external adapter, activation (strictly after DNS + TLS), drift monitoring
 * and safe revocation to prevent abandoned domain takeover.
 */
class DomainService
{
    public function __construct(
        private readonly DnsLookup $dns,
        private readonly TlsProvisioner $tls,
    ) {}

    public function createBrand(array $attributes): Brand
    {
        $data = BrandConfig::normalize($attributes);

        return Brand::create($data);
    }

    public function register(
        Brand $brand,
        string $rawHostname,
        string $tipo = Domain::TYPE_TENANT_CUSTOM,
        ?Empresa $empresa = null,
        ?array $modulos = null,
    ): Domain {
        if (!in_array($tipo, Domain::TYPES, true)) {
            throw new InvalidArgumentException("Tipo de domínio inválido: {$tipo}");
        }
        $hostname = Domain::normalizeHostname($rawHostname);
        // A row for the platform's own address would replace (and, while pending, 404) the platform.
        $reserved = [...(array) config('domains.allowed_hosts', []), (string) config('domains.cname_target')];
        if (in_array($hostname, array_map('strtolower', $reserved), true)) {
            throw new InvalidArgumentException("Hostname reservado da plataforma: {$hostname}");
        }
        if (Domain::where('hostname', $hostname)->exists()) {
            throw new InvalidArgumentException("Hostname já cadastrado: {$hostname}");
        }
        if ($tipo === Domain::TYPE_ADMIN && $empresa !== null) {
            throw new InvalidArgumentException('Domínio administrativo não pode ser vinculado a uma empresa específica.');
        }

        $normalizedModules = ModuleRegistry::normalize($modulos);

        return Domain::create([
            'hostname' => $hostname,
            'tipo' => $tipo,
            'brand_id' => $brand->id,
            'empresa_id' => $empresa?->id,
            'modulos' => $normalizedModules,
            'status' => Domain::STATUS_PENDING,
            'verification_token' => bin2hex(random_bytes(32)),
            'tls_status' => Domain::TLS_NONE,
        ]);
    }

    /**
     * Checks TXT ownership record (and CNAME target for external/partner domains).
     * Never activates on DNS alone: TLS must still be confirmed separately.
     * A resolver that does not answer changes nothing; only periodic checks count against an active domain.
     */
    public function verifyDns(Domain $domain, bool $periodic = false): Domain
    {
        try {
            $problem = $this->dnsProblem($domain);
        } catch (DnsLookupException $e) {
            $domain->update(['last_checked_at' => now(), 'last_error' => mb_substr($e->getMessage(), 0, 300)]);

            return $domain->refresh();
        }

        if ($problem !== null) {
            return $this->failDns($domain, $problem, $periodic);
        }

        $nextStatus = $domain->isActive() ? Domain::STATUS_ACTIVE : Domain::STATUS_VERIFIED;
        $domain->update([
            'dns_verified_at' => $domain->dns_verified_at ?? now(),
            'dns_failures' => 0,
            'status' => $nextStatus,
            'last_checked_at' => now(),
            'last_error' => null,
        ]);

        return $domain->refresh();
    }

    private function dnsProblem(Domain $domain): ?string
    {
        if (!in_array($domain->txtRecordValue(), $this->dns->txtRecords($domain->txtRecordHost()), true)) {
            return 'Registro TXT de propriedade não encontrado.';
        }

        if ($domain->requiresCname()) {
            $expectedTarget = rtrim(strtolower((string) config('domains.cname_target')), '.');
            if (!in_array($expectedTarget, $this->dns->cnameTargets($domain->hostname), true)) {
                return "Registro CNAME não aponta para {$expectedTarget}.";
            }
        }

        return null;
    }

    /**
     * Requests TLS through the configured TlsProvisioner.
     * Activates the domain ONLY when DNS is verified AND the adapter confirms TLS is active.
     */
    public function provisionTls(Domain $domain): Domain
    {
        if ($domain->dns_verified_at === null || $domain->status === Domain::STATUS_PENDING || $domain->status === Domain::STATUS_DISABLED) {
            throw new InvalidArgumentException('Domínio precisa estar com DNS verificado antes do provisionamento TLS.');
        }

        $result = $this->tls->requestCertificate($domain);

        return $this->applyTlsResult($domain, $result['status'], $result['external_id'], $result['expires_at'], $result['error']);
    }

    /**
     * Periodic check for DNS drift / takeover prevention and TLS renewal status.
     * An active domain is disabled (TLS revoked) after `domains.dns_failure_threshold` checks in a row without its records.
     */
    public function refreshStatus(Domain $domain): Domain
    {
        if ($domain->status === Domain::STATUS_DISABLED) {
            return $domain;
        }

        $domain = $this->verifyDns($domain, periodic: true);
        if ($domain->dns_verified_at === null || $domain->dns_failures > 0) {
            return $domain;
        }

        if ($domain->tls_status === Domain::TLS_NONE) {
            return $domain;
        }

        $tlsState = $this->tls->checkStatus($domain);

        return $this->applyTlsResult($domain, $tlsState['status'], $domain->tls_external_id, $tlsState['expires_at'], $tlsState['error']);
    }

    /** Disables the domain, revokes external TLS and rotates the verification token to block takeover. */
    public function disable(Domain $domain, ?string $reason = null): Domain
    {
        return DB::transaction(function () use ($domain, $reason) {
            if ($domain->tls_external_id || $domain->tls_status === Domain::TLS_ACTIVE) {
                $this->tls->revoke($domain);
            }

            $domain->update([
                'status' => Domain::STATUS_DISABLED,
                'tls_status' => Domain::TLS_NONE,
                'tls_external_id' => null,
                'tls_expires_at' => null,
                'dns_verified_at' => null,
                'dns_failures' => 0,
                'activated_at' => null,
                'verification_token' => bin2hex(random_bytes(32)),
                'last_checked_at' => now(),
                'last_error' => $reason ? mb_substr($reason, 0, 300) : null,
            ]);

            return $domain->refresh();
        });
    }

    private function failDns(Domain $domain, string $error, bool $periodic): Domain
    {
        // Losing DNS on an active domain prevents takeover (disable and revoke TLS), but one missing
        // answer is not proof of loss: it has to repeat.
        if ($domain->status === Domain::STATUS_ACTIVE) {
            $failures = $domain->dns_failures + ($periodic ? 1 : 0);
            $threshold = max(1, (int) config('domains.dns_failure_threshold', 3));
            if ($failures >= $threshold) {
                return $this->disable($domain, "Propriedade DNS perdida: {$error}");
            }

            $domain->update([
                'dns_failures' => $failures,
                'last_checked_at' => now(),
                'last_error' => mb_substr("Falha DNS ({$failures}/{$threshold} verificações periódicas até desativar): {$error}", 0, 300),
            ]);

            return $domain->refresh();
        }

        $domain->update([
            'status' => Domain::STATUS_FAILED,
            'dns_verified_at' => null,
            'last_checked_at' => now(),
            'last_error' => mb_substr($error, 0, 300),
        ]);

        return $domain->refresh();
    }

    private function applyTlsResult(Domain $domain, string $tlsStatus, ?string $externalId, mixed $expiresAt, ?string $error): Domain
    {
        $isActive = $domain->dns_verified_at !== null && $tlsStatus === Domain::TLS_ACTIVE;

        $domainStatus = match (true) {
            $isActive => Domain::STATUS_ACTIVE,
            $tlsStatus === Domain::TLS_FAILED => Domain::STATUS_FAILED,
            default => Domain::STATUS_PROVISIONING,
        };

        $domain->update([
            'tls_provider' => $this->tls->providerName(),
            'tls_external_id' => $externalId,
            'tls_status' => $tlsStatus,
            'tls_expires_at' => $expiresAt,
            'status' => $domainStatus,
            'activated_at' => $isActive ? ($domain->activated_at ?? now()) : null,
            'last_checked_at' => now(),
            'last_error' => $error ? mb_substr($error, 0, 300) : null,
        ]);

        return $domain->refresh();
    }
}
