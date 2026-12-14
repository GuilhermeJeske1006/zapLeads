<?php

namespace App\Services\WhiteLabel\Contracts;

use App\Models\Domain;
use Carbon\CarbonInterface;

/**
 * Infrastructure adapter for TLS certificate provisioning (Cloudflare for SaaS, ACME proxy, etc.).
 * Implementations must never fabricate an "active" status without real provider confirmation.
 */
interface TlsProvisioner
{
    public function providerName(): string;

    /**
     * @return array{status: string, external_id: ?string, expires_at: ?CarbonInterface, error: ?string}
     */
    public function requestCertificate(Domain $domain): array;

    /**
     * @return array{status: string, expires_at: ?CarbonInterface, error: ?string}
     */
    public function checkStatus(Domain $domain): array;

    public function revoke(Domain $domain): void;
}
