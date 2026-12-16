<?php

namespace App\Services\Anthropic;

use App\Models\Empresa;
use App\Services\Costs\UsageMeter;
use App\Services\Tenancy\TenantContext;

/**
 * Resolves the Anthropic API key to use for a given company or active execution context.
 * Each Empresa uses its own encrypted `anthropic_api_key` when set; the platform's
 * `services.anthropic.key` is used strictly as a fallback when no company key exists.
 */
class AnthropicKeyResolver
{
    public const SOURCE_EMPRESA = 'empresa';
    public const SOURCE_FALLBACK = 'fallback';
    public const SOURCE_NONE = 'none';

    /** Expected prefix and minimum length for Anthropic API keys (rejects browser-autofilled passwords). */
    public const KEY_PATTERN = '/\Ask-ant-[^\s]{6,}\z/';

    public static function isValidFormat(?string $key): bool
    {
        return is_string($key) && preg_match(self::KEY_PATTERN, trim($key)) === 1;
    }

    /** Platform-level fallback API key from configuration (ANTHROPIC_API_KEY). */
    public function fallbackKey(): ?string
    {
        $key = config('services.anthropic.key');

        return is_string($key) && trim($key) !== '' ? trim($key) : null;
    }

    /** Resolves the API key for an explicit Empresa, falling back to the platform key. */
    public function forEmpresa(?Empresa $empresa): ?string
    {
        if ($empresa !== null && $empresa->hasCustomAnthropicApiKey()) {
            return trim((string) $empresa->anthropic_api_key);
        }

        return $this->fallbackKey();
    }

    /** Resolves the API key for an Empresa ID, falling back to the platform key. */
    public function forEmpresaId(?int $empresaId): ?string
    {
        if ($empresaId !== null && $empresaId > 0) {
            $empresa = Empresa::query()->select(['id', 'anthropic_api_key'])->find($empresaId);
            if ($empresa !== null && $empresa->hasCustomAnthropicApiKey()) {
                return trim((string) $empresa->anthropic_api_key);
            }
        }

        return $this->fallbackKey();
    }

    public function hasKeyFor(?Empresa $empresa = null): bool
    {
        return $this->forEmpresa($empresa) !== null;
    }

    /**
     * Resolves the API key and source for the current call context.
     *
     * Precedence:
     * 1. Explicit `empresa_id` in UsageMeter::within() (covers jobs, agents, workflows, studio, chat).
     * 2. If UsageMeter has an active context WITHOUT `empresa_id` (platform-only operations like
     *    initial AI tenant briefing), skip TenantContext so another tenant's key is never billed.
     * 3. Active TenantContext empresa (when called directly inside a tenant web request/runAs).
     * 4. Platform fallback key (`config('services.anthropic.key')`).
     *
     * @return array{key: ?string, source: 'empresa'|'fallback'|'none', empresa_id: ?int}
     */
    public function resolveCurrent(): array
    {
        $meter = app(UsageMeter::class);
        $empresaId = $meter->currentEmpresaId();

        if ($empresaId === null && !$meter->hasContext()) {
            $empresaId = app(TenantContext::class)->id();
        }

        if ($empresaId !== null && $empresaId > 0) {
            $empresa = Empresa::query()->select(['id', 'anthropic_api_key'])->find($empresaId);
            if ($empresa !== null && $empresa->hasCustomAnthropicApiKey()) {
                return [
                    'key' => trim((string) $empresa->anthropic_api_key),
                    'source' => self::SOURCE_EMPRESA,
                    'empresa_id' => $empresaId,
                ];
            }
        }

        $fallback = $this->fallbackKey();

        return [
            'key' => $fallback,
            'source' => $fallback !== null ? self::SOURCE_FALLBACK : self::SOURCE_NONE,
            'empresa_id' => $empresaId,
        ];
    }
}
