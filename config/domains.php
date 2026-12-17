<?php

$appHost = parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST) ?: 'localhost';

$extraHosts = array_values(array_filter(array_map(
    static fn (string $host) => strtolower(trim($host)),
    explode(',', (string) env('WHITE_LABEL_ALLOWED_HOSTS', '')),
)));

return [
    // When false (default), unknown hosts are not rejected so existing deploys and tunnels keep working.
    // When true, every non-webhook request must match an active verified domain or an allowed platform host.
    'local_preview' => (bool) env('WHITE_LABEL_LOCAL_PREVIEW', false),
    'enabled' => (bool) env('WHITE_LABEL_ENABLED', false),

    // Base platform hosts that serve the default brand without a row in the domains table.
    'allowed_hosts' => array_values(array_unique([
        strtolower($appHost),
        'localhost',
        '127.0.0.1',
        ...$extraHosts,
    ])),

    // DNS targets shown to admins when registering an external custom domain.
    'cname_target' => strtolower(trim((string) env('WHITE_LABEL_CNAME_TARGET', 'domains.plataforma.example'))),
    'txt_prefix' => strtolower(trim((string) env('WHITE_LABEL_TXT_PREFIX', '_wl-verify'))),

    // Periodic checks in a row without the DNS records before an active domain is disabled.
    'dns_failure_threshold' => (int) env('WHITE_LABEL_DNS_FAILURE_THRESHOLD', 3),

    // TLS adapter: "manual" (certificate installed outside the app, confirmed by a TLS handshake
    // on port 443) or "cloudflare" (Cloudflare for SaaS).
    'tls_provider' => env('WHITE_LABEL_TLS_PROVIDER', 'manual'),

    'cloudflare' => [
        'zone_id' => env('CLOUDFLARE_ZONE_ID'),
        'api_token' => env('CLOUDFLARE_API_TOKEN'),
        'api_base' => env('CLOUDFLARE_API_BASE', 'https://api.cloudflare.com/client/v4'),
    ],
];
