<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

/** Typed tool definition bound to an empresa, with strict schema, risk level and timeout. */
class Tool extends Model
{
    public const HANDLER_HTTP = 'http';
    public const HANDLER_INTERNAL = 'internal';

    /** Internal actions that only read (they may read money or contract data, like a GET). */
    public const READ_ONLY_INTERNAL_ACTIONS = ['search_contacts', 'get_lead_context', 'check_availability'];

    public const RISK_READ_ONLY = 'read_only';
    public const RISK_WRITE_SAFE = 'write_safe';
    public const RISK_WRITE_CRITICAL = 'write_critical';

    public const RISKS = [
        self::RISK_READ_ONLY,
        self::RISK_WRITE_SAFE,
        self::RISK_WRITE_CRITICAL,
    ];

    /** What an agent may do with the tool. */
    public const POLITICA_AUTO = 'auto';
    public const POLITICA_APROVACAO = 'aprovacao';
    public const POLITICA_PROIBIDA = 'proibida';

    public const POLITICAS = [
        self::POLITICA_AUTO,
        self::POLITICA_APROVACAO,
        self::POLITICA_PROIBIDA,
    ];

    /**
     * Things no agent does on its own, whatever the tenant configured: money (refunds,
     * discounts, charges, payments, Pix keys), contracts and their cancellation, fiscal
     * documents and administrative access. Matched on the ASCII-folded name, description
     * and endpoint of the tool.
     */
    private const FORBIDDEN = [
        'dinheiro' => '/\b(estorn\w*|refund\w*|reembols\w*|chargeback\w*|descont\w*|discount\w*|cupo[mn]\w*|coupon\w*|cobranc\w*|cobrar\w*|charge|charges|invoice\w*|fatura\w*|faturar\w*|boleto\w*|billing|pix|pagament\w*|payment\w*|payout\w*|saque\w*|transferencia bancaria)\b/',
        'contrato' => '/\b(contrat\w*|contract\w*|rescis\w*|rescind\w*)\b|\b(cancel\w*|encerr\w*|desativ\w*|unsubscrib\w*)\b(?:\s+\w+){0,3}\s+(assinatura|plano|subscription|conta|account|licenc\w*|license)\b|\b(assinatura|plano|subscription|conta|account|licenc\w*|license)\b(?:\s+\w+){0,2}\s+(cancel\w*|encerr\w*)\b/',
        'fiscal' => '/\b(fisca\w*|nfe|nfce|nfse|sefaz|danfe|tribut\w*|imposto\w*)\b/',
        'admin' => '/\b(admin\w*|superuser|superusuario|senha\w*|password\w*|credencia\w*|credential\w*)\b/',
    ];

    protected $fillable = [
        'empresa_id',
        'integration_id',
        'name',
        'description',
        'handler_type',
        'operation',
        'input_schema',
        'risk',
        'requires_approval',
        'politica',
        'timeout_seconds',
        'ativo',
    ];

    protected $casts = [
        'operation' => 'array',
        'input_schema' => 'array',
        'requires_approval' => 'boolean',
        'timeout_seconds' => 'integer',
        'ativo' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (Tool $tool) {
            if (!in_array($tool->politica, self::POLITICAS, true)) {
                $tool->politica = self::POLITICA_AUTO;
            }
            if ($tool->forbiddenByNature() !== null) {
                $tool->politica = self::POLITICA_PROIBIDA;
            } elseif ($tool->politica === self::POLITICA_AUTO
                && ($tool->requires_approval || $tool->risk === self::RISK_WRITE_CRITICAL)) {
                $tool->politica = self::POLITICA_APROVACAO;
            }
        });
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }

    public function agents(): BelongsToMany
    {
        return $this->belongsToMany(Agent::class, 'agent_tools')
            ->withPivot(['empresa_id', 'ativo'])
            ->withTimestamps();
    }

    public function isWrite(): bool
    {
        return $this->risk !== self::RISK_READ_ONLY;
    }

    public function needsApproval(): bool
    {
        return $this->effectivePolicy() !== self::POLITICA_AUTO;
    }

    public function isForbidden(): bool
    {
        return $this->effectivePolicy() === self::POLITICA_PROIBIDA;
    }

    /** The stored policy, tightened by the tool's nature, risk and approval flag. */
    public function effectivePolicy(): string
    {
        if ($this->politica === self::POLITICA_PROIBIDA || $this->forbiddenByNature() !== null) {
            return self::POLITICA_PROIBIDA;
        }
        if ($this->politica === self::POLITICA_APROVACAO || $this->requires_approval
            || $this->risk === self::RISK_WRITE_CRITICAL) {
            return self::POLITICA_APROVACAO;
        }

        return self::POLITICA_AUTO;
    }

    /**
     * Which forbidden kind the tool falls in (dinheiro, contrato, fiscal, admin), or null.
     * A read-only GET (or read-only internal action) may look at money or contract data; anything that writes may not touch
     * them, and no tool reaches administrative access.
     */
    public function forbiddenByNature(): ?string
    {
        $operation = is_array($this->operation) ? $this->operation : [];
        $text = Str::of(implode(' ', [
            (string) $this->name,
            (string) $this->description,
            (string) ($operation['path'] ?? ''),
            (string) ($operation['action'] ?? ''),
        ]))->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', ' ')->squish()->value();

        $readOnly = $this->risk === self::RISK_READ_ONLY && match ($this->handler_type) {
            self::HANDLER_HTTP => strtoupper((string) ($operation['method'] ?? 'GET')) === 'GET',
            self::HANDLER_INTERNAL => in_array($operation['action'] ?? null, self::READ_ONLY_INTERNAL_ACTIONS, true),
            default => false,
        };

        foreach (self::FORBIDDEN as $kind => $pattern) {
            if ($readOnly && $kind !== 'admin') {
                continue;
            }
            if (preg_match($pattern, $text) === 1) {
                return $kind;
            }
        }

        return null;
    }
}
