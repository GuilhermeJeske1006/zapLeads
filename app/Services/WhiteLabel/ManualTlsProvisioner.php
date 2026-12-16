<?php

namespace App\Services\WhiteLabel;

use App\Models\Domain;
use App\Services\WhiteLabel\Contracts\CertificateProbe;
use App\Services\WhiteLabel\Contracts\TlsProvisioner;

/**
 * Adapter for certificates installed outside the app (reverse proxy, host panel): it issues nothing and
 * only reports active after a TLS handshake on the hostname shows a valid certificate.
 */
class ManualTlsProvisioner implements TlsProvisioner
{
    public function __construct(private readonly CertificateProbe $certificates) {}

    public function providerName(): string
    {
        return 'manual';
    }

    public function requestCertificate(Domain $domain): array
    {
        return ['external_id' => null, ...$this->checkStatus($domain)];
    }

    public function checkStatus(Domain $domain): array
    {
        $expiresAt = $this->certificates->validCertificateExpiry($domain->hostname);
        if ($expiresAt !== null) {
            return ['status' => Domain::TLS_ACTIVE, 'expires_at' => $expiresAt, 'error' => null];
        }

        // An unreachable server says nothing about a certificate already seen and still in date.
        if ($domain->tls_status === Domain::TLS_ACTIVE && $domain->tls_expires_at?->isFuture()) {
            return [
                'status' => Domain::TLS_ACTIVE,
                'expires_at' => $domain->tls_expires_at,
                'error' => 'Não foi possível conferir o certificado agora.',
            ];
        }

        return [
            'status' => Domain::TLS_PROVISIONING,
            'expires_at' => null,
            'error' => "Nenhum certificado válido em https://{$domain->hostname}. Instale-o no servidor; a verificação se repete de hora em hora (ou clique em Provisionar TLS).",
        ];
    }

    public function revoke(Domain $domain): void
    {
        // Manual TLS revocation is handled at the reverse proxy layer.
    }
}
