<?php

namespace App\Services\WhiteLabel;

use App\Models\Domain;
use App\Services\WhiteLabel\Contracts\TlsProvisioner;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/** Cloudflare for SaaS Custom Hostnames adapter. Only active when zone_id and api_token are configured. */
class CloudflareTlsProvisioner implements TlsProvisioner
{
    public function providerName(): string
    {
        return 'cloudflare';
    }

    public function requestCertificate(Domain $domain): array
    {
        $zoneId = (string) config('domains.cloudflare.zone_id');
        $token = (string) config('domains.cloudflare.api_token');
        if ($zoneId === '' || $token === '') {
            return [
                'status' => Domain::TLS_FAILED,
                'external_id' => null,
                'expires_at' => null,
                'error' => 'Credenciais Cloudflare for SaaS ausentes.',
            ];
        }

        $base = rtrim((string) config('domains.cloudflare.api_base'), '/');
        $response = Http::withToken($token)->timeout(15)->post("{$base}/zones/{$zoneId}/custom_hostnames", [
            'hostname' => $domain->hostname,
            'ssl' => ['method' => 'txt', 'type' => 'dv'],
        ]);

        if (!$response->successful() || !($response->json('success') ?? false)) {
            return [
                'status' => Domain::TLS_FAILED,
                'external_id' => null,
                'expires_at' => null,
                'error' => mb_substr((string) ($response->json('errors.0.message') ?? 'Falha ao provisionar TLS na Cloudflare.'), 0, 300),
            ];
        }

        $result = (array) $response->json('result', []);

        return [
            'status' => $this->mapSslStatus((string) ($result['ssl']['status'] ?? 'pending')),
            'external_id' => isset($result['id']) ? (string) $result['id'] : null,
            'expires_at' => $this->parseDate($result['ssl']['certificates'][0]['expires_on'] ?? null),
            'error' => null,
        ];
    }

    public function checkStatus(Domain $domain): array
    {
        $zoneId = (string) config('domains.cloudflare.zone_id');
        $token = (string) config('domains.cloudflare.api_token');
        if ($zoneId === '' || $token === '' || !$domain->tls_external_id) {
            return [
                'status' => Domain::TLS_FAILED,
                'expires_at' => null,
                'error' => 'Domínio sem identificador TLS externo ou credenciais ausentes.',
            ];
        }

        $base = rtrim((string) config('domains.cloudflare.api_base'), '/');
        $response = Http::withToken($token)->timeout(15)->get("{$base}/zones/{$zoneId}/custom_hostnames/{$domain->tls_external_id}");

        if (!$response->successful() || !($response->json('success') ?? false)) {
            return [
                'status' => Domain::TLS_FAILED,
                'expires_at' => null,
                'error' => 'Não foi possível consultar status TLS na Cloudflare.',
            ];
        }

        $result = (array) $response->json('result', []);

        return [
            'status' => $this->mapSslStatus((string) ($result['ssl']['status'] ?? 'pending')),
            'expires_at' => $this->parseDate($result['ssl']['certificates'][0]['expires_on'] ?? null),
            'error' => null,
        ];
    }

    public function revoke(Domain $domain): void
    {
        $zoneId = (string) config('domains.cloudflare.zone_id');
        $token = (string) config('domains.cloudflare.api_token');
        if ($zoneId === '' || $token === '' || !$domain->tls_external_id) {
            return;
        }

        $base = rtrim((string) config('domains.cloudflare.api_base'), '/');
        Http::withToken($token)->timeout(15)->delete("{$base}/zones/{$zoneId}/custom_hostnames/{$domain->tls_external_id}");
    }

    private function mapSslStatus(string $status): string
    {
        return match (strtolower($status)) {
            'active' => Domain::TLS_ACTIVE,
            'pending_validation', 'pending_issuance', 'pending_deployment', 'initializing' => Domain::TLS_PROVISIONING,
            default => Domain::TLS_FAILED,
        };
    }

    private function parseDate(mixed $raw): ?CarbonImmutable
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($raw);
        } catch (\Throwable) {
            return null;
        }
    }
}
