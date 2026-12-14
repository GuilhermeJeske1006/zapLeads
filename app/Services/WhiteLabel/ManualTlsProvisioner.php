<?php

namespace App\Services\WhiteLabel;

use App\Models\Domain;
use App\Services\WhiteLabel\Contracts\TlsProvisioner;

/**
 * Safe default adapter when no automated TLS provider (Cloudflare/ACME) is configured.
 * Explicitly never simulates an active certificate.
 */
class ManualTlsProvisioner implements TlsProvisioner
{
    public function providerName(): string
    {
        return 'manual';
    }

    public function requestCertificate(Domain $domain): array
    {
        return [
            'status' => Domain::TLS_PROVISIONING,
            'external_id' => null,
            'expires_at' => null,
            'error' => 'Nenhum provedor TLS automatizado configurado (WHITE_LABEL_TLS_PROVIDER=manual).',
        ];
    }

    public function checkStatus(Domain $domain): array
    {
        return [
            'status' => $domain->tls_status === Domain::TLS_ACTIVE ? Domain::TLS_ACTIVE : Domain::TLS_PROVISIONING,
            'expires_at' => $domain->tls_expires_at,
            'error' => null,
        ];
    }

    public function revoke(Domain $domain): void
    {
        // Manual TLS revocation is handled at the reverse proxy layer.
    }
}
