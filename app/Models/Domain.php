<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * A verified hostname bound to a Brand and optionally a specific Empresa (tenant).
 * Only domains with status=active, verified DNS, and active TLS serve traffic.
 */
class Domain extends Model
{
    public const TYPE_ADMIN = 'admin';
    public const TYPE_PRODUCT = 'product';
    public const TYPE_TENANT_SUBDOMAIN = 'tenant_subdomain';
    public const TYPE_TENANT_CUSTOM = 'tenant_custom';
    public const TYPE_PARTNER = 'partner';

    public const TYPES = [
        self::TYPE_ADMIN,
        self::TYPE_PRODUCT,
        self::TYPE_TENANT_SUBDOMAIN,
        self::TYPE_TENANT_CUSTOM,
        self::TYPE_PARTNER,
    ];

    public const STATUS_PENDING = 'pending';
    public const STATUS_VERIFIED = 'verified';
    public const STATUS_PROVISIONING = 'provisioning';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_FAILED = 'failed';
    public const STATUS_DISABLED = 'disabled';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_VERIFIED,
        self::STATUS_PROVISIONING,
        self::STATUS_ACTIVE,
        self::STATUS_FAILED,
        self::STATUS_DISABLED,
    ];

    public const TLS_NONE = 'none';
    public const TLS_PENDING = 'pending';
    public const TLS_PROVISIONING = 'provisioning';
    public const TLS_ACTIVE = 'active';
    public const TLS_FAILED = 'failed';

    protected $fillable = [
        'hostname',
        'tipo',
        'brand_id',
        'empresa_id',
        'modulos',
        'status',
        'verification_token',
        'dns_verified_at',
        'dns_failures',
        'tls_provider',
        'tls_external_id',
        'tls_status',
        'tls_expires_at',
        'activated_at',
        'last_checked_at',
        'last_error',
    ];

    protected $casts = [
        'modulos' => 'array',
        'dns_verified_at' => 'datetime',
        'dns_failures' => 'integer',
        'tls_expires_at' => 'datetime',
        'activated_at' => 'datetime',
        'last_checked_at' => 'datetime',
    ];

    protected $attributes = [
        'tipo' => self::TYPE_TENANT_CUSTOM,
        'status' => self::STATUS_PENDING,
        'tls_status' => self::TLS_NONE,
        'dns_failures' => 0,
    ];

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /** Only active when DNS ownership and TLS certificate are both genuinely confirmed. */
    public function canPreviewLocally(\Illuminate\Http\Request $request): bool
    {
        return app()->environment('local')
            && config('domains.local_preview')
            && $this->tipo === self::TYPE_TENANT_SUBDOMAIN
            && $this->empresa_id !== null
            && in_array($this->status, [self::STATUS_PENDING, self::STATUS_FAILED], true)
            && str_ends_with($this->hostname, '.localhost')
            && in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            && in_array($request->ip(), ['127.0.0.1', '::1'], true);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && $this->dns_verified_at !== null
            && $this->tls_status === self::TLS_ACTIVE;
    }

    /**
     * Public login URL when the domain can serve traffic (verified active HTTPS,
     * or loopback local preview). Returns null when the host would 404.
     */
    public function openUrl(\Illuminate\Http\Request $request): ?string
    {
        if ($this->brand?->ativo === false) {
            return null;
        }

        if ($this->isActive()) {
            return "https://{$this->hostname}/login";
        }

        if ($this->canPreviewLocally($request)) {
            $scheme = $request->getScheme();
            $port = (int) $request->getPort();
            $defaultPort = $scheme === 'https' ? 443 : 80;
            $portSuffix = ($port > 0 && $port !== $defaultPort) ? ":{$port}" : '';

            return "{$scheme}://{$this->hostname}{$portSuffix}/login";
        }

        return null;
    }

    public function requiresCname(): bool
    {
        return in_array($this->tipo, [self::TYPE_TENANT_CUSTOM, self::TYPE_PARTNER], true);
    }

    public function txtRecordHost(): string
    {
        return config('domains.txt_prefix', '_wl-verify') . '.' . $this->hostname;
    }

    public function txtRecordValue(): string
    {
        return 'wl-verify=' . $this->verification_token;
    }

    /** @return array{txt: array{host: string, value: string}, cname: ?array{host: string, target: string}} */
    public function dnsInstructions(): array
    {
        return [
            'txt' => [
                'host' => $this->txtRecordHost(),
                'value' => $this->txtRecordValue(),
            ],
            'cname' => $this->requiresCname() ? [
                'host' => $this->hostname,
                'target' => (string) config('domains.cname_target'),
            ] : null,
        ];
    }

    /**
     * Normalizes a hostname (lowercase, trimmed) and rejects schemes, ports, paths, IPs and invalid labels.
     *
     * @throws InvalidArgumentException
     */
    public static function normalizeHostname(string $raw): string
    {
        $host = strtolower(trim($raw));

        if ($host === '' || strlen($host) > 253) {
            throw new InvalidArgumentException('Hostname inválido.');
        }
        if (preg_match('/[:\/?#\s\\\\*@]/', $host)) {
            throw new InvalidArgumentException('Informe apenas o hostname, sem esquema, porta ou caminho.');
        }
        if (str_starts_with($host, '.') || str_ends_with($host, '.') || str_contains($host, '..')) {
            throw new InvalidArgumentException('Hostname malformado.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            throw new InvalidArgumentException('Endereços IP não são aceitos como domínio personalizado.');
        }

        $labels = explode('.', $host);
        if (count($labels) < 2) {
            throw new InvalidArgumentException('Hostname precisa conter ao menos um domínio e TLD.');
        }

        foreach ($labels as $label) {
            if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $label)) {
                throw new InvalidArgumentException("Label de hostname inválido: {$label}");
            }
        }

        return $host;
    }
}
