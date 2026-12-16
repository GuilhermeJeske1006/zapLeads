<?php

namespace App\Services\Costs;

use App\Models\ApiUsage;
use App\Models\Empresa;
use App\Models\TenantQuota;
use App\Services\Agents\ReplyExecutionPolicy;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

/**
 * Records every paid call (Claude, Google Places, Twilio Lookup) priced at list price, with whose
 * work it was: the entry points wrap their work in within() and the calls below them inherit it.
 * Scoped: each request and each queued job starts with an empty context.
 */
class UsageMeter
{
    /** @var array{empresa_id?: int, prospecting_search_id?: int, lead_id?: int, origem?: string, propagate_budget_denial?: bool, manual?: bool} */
    private array $context = [];

    private ?string $reservation = null;

    /** @var list<array{anthropic_usd: float, total_usd: float}> */
    private array $costTrackers = [];

    /**
     * Tracks API spend recorded directly inside $callback (excluding nested trackCost scopes to prevent double-counting).
     *
     * @template T
     * @param  callable(): T  $callback
     * @return array{result: T, anthropic_usd: float, total_usd: float}
     */
    public function trackCost(callable $callback): array
    {
        $this->costTrackers[] = ['anthropic_usd' => 0.0, 'total_usd' => 0.0];

        try {
            $result = $callback();
        } finally {
            $tracked = array_pop($this->costTrackers) ?? ['anthropic_usd' => 0.0, 'total_usd' => 0.0];
        }

        return [
            'result' => $result,
            'anthropic_usd' => round($tracked['anthropic_usd'], 6),
            'total_usd' => round($tracked['total_usd'], 6),
        ];
    }

    /** Estimated USD saved by reading prompt cache tokens instead of paying full input price. */
    public static function cacheSavingsUsd(string $model, int $cacheReadTokens): float
    {
        if ($cacheReadTokens <= 0) {
            return 0.0;
        }
        $prices = self::modelPrices($model);
        $diff = max(0.0, $prices['input'] - $prices['cache_read']);

        return round(($cacheReadTokens * $diff) / 1_000_000, 6);
    }

    /** Uncertain failures keep their reservation for 24h instead of risking overspend on a retry. */
    public function paid(float $upperBound, callable $callback): mixed
    {
        if ($this->propagatesBudgetDenial()) {
            $empresa = Empresa::find($this->currentEmpresaId());
            if ($reason = app(ReplyExecutionPolicy::class)->haltReason($empresa)) {
                throw new BudgetExceeded('Agent execution halted', $reason);
            }
        }

        $previous = $this->reservation;
        $this->reservation = app(DailyBudget::class)->reserve(
            $this->context['empresa_id'] ?? null,
            ($this->context['origem'] ?? null) === 'conversa' ? 'service' : 'acquisition',
            $upperBound,
            allowPaused: (bool) ($this->context['manual'] ?? false),
        );
        try {
            return $callback();
        } finally {
            $this->reservation = $previous;
        }
    }

    public function currentEmpresaId(): ?int
    {
        return isset($this->context['empresa_id']) ? (int) $this->context['empresa_id'] : null;
    }

    public function hasContext(): bool
    {
        return $this->context !== [];
    }

    public function isBudgeted(): bool
    {
        $empresaId = $this->currentEmpresaId();

        return $empresaId !== null
            && (Empresa::whereKey($empresaId)->where('piloto_ativo', true)->exists()
                || TenantQuota::where('empresa_id', $empresaId)->whereNotNull('monthly_cost_usd_limit')->exists());
    }

    public static function claudeUpperBound(string $model, int $inputBytes, int $maxOutput, int $webSearches = 0): float
    {
        $prices = self::modelPrices($model);
        if ($prices['input'] <= 0 || $prices['output'] <= 0) {
            return 0;
        }
        return ($inputBytes * max($prices['input'], $prices['cache_write']) + $maxOutput * $prices['output']) / 1_000_000
            + $webSearches * (float) config('costs.anthropic_web_search', 0);
    }

    /**
     * Runs $callback with $context added to the current one (null values are left out).
     *
     * @template T
     * @param  array{empresa_id?: ?int, prospecting_search_id?: ?int, lead_id?: ?int, origem?: ?string}  $context
     * @param  callable(): T  $callback
     * @return T
     */
    public function within(array $context, callable $callback): mixed
    {
        $previous = $this->context;
        $this->context = array_merge($previous, array_filter($context, fn ($value) => $value !== null));

        try {
            return $callback();
        } finally {
            $this->context = $previous;
        }
    }

    public function propagatesBudgetDenial(): bool
    {
        return $this->context['propagate_budget_denial'] ?? false;
    }

    /** One Messages API response, thinking included in output_tokens. */
    public function claude(string $model, int $input, int $output, int $cacheRead = 0, int $cacheWrite = 0, int $webSearches = 0): void
    {
        $this->record([
            'servico'            => 'anthropic',
            'sku'                => $model,
            'input_tokens'       => $input,
            'output_tokens'      => $output,
            'cache_read_tokens'  => $cacheRead,
            'cache_write_tokens' => $cacheWrite,
            'web_searches'       => $webSearches,
            'custo_usd'          => self::claudeCost($model, $input, $output, $cacheRead, $cacheWrite, $webSearches),
        ]);
    }

    /** A billed Places request (a page of Text Search, a Place Details). */
    public function places(string $sku): void
    {
        $this->record([
            'servico'   => 'google_places',
            'sku'       => $sku,
            'custo_usd' => (float) config("costs.google_places.{$sku}", 0),
        ]);
    }

    /** A billed Twilio Lookup (not a cache hit). */
    public function lookup(string $sku = 'line_type_intelligence'): void
    {
        $this->record([
            'servico'   => 'twilio_lookup',
            'sku'       => $sku,
            'custo_usd' => (float) config("costs.twilio_lookup.{$sku}", 0),
        ]);
    }

    /** One transcribed voice note, priced by its length (some providers bill a minimum per request). */
    public function transcription(string $provider, string $model, int $seconds): void
    {
        $prices = config("costs.transcription.{$model}");
        if ($prices === null) {
            Log::warning('UsageMeter: no price for model, recorded at 0', ['model' => $model]);
        }
        $billed = max($seconds, (int) ($prices['min_seconds'] ?? 0));

        $this->record([
            'servico'   => $provider,
            'sku'       => $model,
            'custo_usd' => $billed / 60 * (float) ($prices['per_minute'] ?? 0),
        ]);
    }

    public static function claudeCost(string $model, int $input, int $output, int $cacheRead = 0, int $cacheWrite = 0, int $webSearches = 0): float
    {
        $prices = self::modelPrices($model);
        $tokens = $input * $prices['input'] + $output * $prices['output']
            + $cacheRead * $prices['cache_read'] + $cacheWrite * $prices['cache_write'];

        return $tokens / 1_000_000 + $webSearches * (float) config('costs.anthropic_web_search', 0);
    }

    /** @return array{input: float, output: float, cache_read: float, cache_write: float} zeros for an unknown model */
    private static function modelPrices(string $model): array
    {
        $match = null;
        foreach (array_keys(config('costs.anthropic', [])) as $prefix) {
            if (str_starts_with($model, $prefix) && strlen($prefix) > strlen((string) $match)) {
                $match = $prefix;
            }
        }

        if ($match === null) {
            Log::warning('UsageMeter: no price for model, recorded at 0', ['model' => $model]);
        }

        return array_merge(['input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0], $match ? config("costs.anthropic.{$match}") : []);
    }

    /** Metering must never fail the work it measures. */
    private function record(array $row): void
    {
        $cost = (float) ($row['custo_usd'] ?? 0.0);
        if ($this->costTrackers !== [] && $cost > 0) {
            $top = count($this->costTrackers) - 1;
            $this->costTrackers[$top]['total_usd'] += $cost;
            if (($row['servico'] ?? null) === 'anthropic') {
                $this->costTrackers[$top]['anthropic_usd'] += $cost;
            }
        }

        try {
            DB::transaction(function () use ($row) {
                if ($this->reservation) {
                    Empresa::whereKey($this->currentEmpresaId())->lockForUpdate()->firstOrFail();
                }
                ApiUsage::create($this->context + $row);
                if ($this->reservation) {
                    DB::table('api_budget_reservations')->where('id', $this->reservation)->delete();
                }
            }, 5);
        } catch (\Throwable $e) {
            Log::warning('UsageMeter: could not record usage', ['servico' => $row['servico'], 'error' => $e->getMessage()]);
        }
    }
}
