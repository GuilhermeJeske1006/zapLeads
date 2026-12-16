<?php

namespace App\Services\Operations;

use App\Models\ApiUsage;
use App\Models\Empresa;
use App\Models\TenantQuota;
use App\Models\UsageRecord;
use App\Models\User;
use App\Services\Tools\LogRedactor;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Idempotent billable usage ledger and monthly franchise/quota checker.
 * Keeps implantation billing strictly separated from recurring subscription usage.
 * Never triggers external payment charges directly.
 */
class UsageLedgerService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** Claim monthly capacity before model execution, using the same counter as settled runs. */
    public function reserveAgentRun(Empresa $empresa, string $key, int $agentId, string $correlationId): ?UsageRecord
    {
        return DB::transaction(function () use ($empresa, $key, $agentId, $correlationId) {
            Empresa::whereKey($empresa->id)->lockForUpdate()->firstOrFail();
            $period = now()->format('Y-m');
            $metric = UsageRecord::METRIC_AGENT_RUN;
            if (!$this->checkQuota($empresa, $metric, $period)['allowed']) {
                return null;
            }

            return $this->record($empresa, $key, $metric, agentId: $agentId, correlationId: $correlationId,
                metadata: ['status' => 'reserved'], periodKey: $period);
        }, 5);
    }

    public function settleAgentRun(UsageRecord $reservation, float $costUsd, ?string $model, array $metadata, bool $denied = false): void
    {
        $reservation->update([
            'quantity' => $denied && $costUsd <= 0 ? 0 : 1,
            'unit_cost_usd' => $costUsd,
            'total_cost_usd' => $costUsd,
            'model' => $model,
            'metadata' => LogRedactor::redactPii($metadata),
        ]);
    }

    public function monthlyCostUsed(int $empresaId, string $period): float
    {
        $start = Carbon::createFromFormat('!Y-m', $period, config('app.timezone'));
        $metered = ApiUsage::where('empresa_id', $empresaId)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $start->copy()->addMonth())
            ->sum('custo_usd');
        $ledger = UsageRecord::where('empresa_id', $empresaId)
            ->where('period_key', $period)
            ->where('billing_type', '!=', UsageRecord::BILLING_IMPLANTATION)
            ->sum('total_cost_usd');

        // Agent ledger entries can describe the same calls as the API meter.
        return max((float) $metered, (float) $ledger);
    }

    /**
     * Records a billable usage event idempotently using (empresa_id, idempotency_key).
     * Repeated calls with the same key return the original record without double-counting.
     */
    public function record(
        Empresa $empresa,
        string $idempotencyKey,
        string $metric,
        int $quantity = 1,
        float $unitCostUsd = 0.0,
        string $billingType = UsageRecord::BILLING_SUBSCRIPTION,
        ?int $agentId = null,
        ?string $model = null,
        ?string $correlationId = null,
        array $metadata = [],
        ?string $periodKey = null,
    ): UsageRecord {
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '' || mb_strlen($idempotencyKey) > 128) {
            throw new InvalidArgumentException('idempotency_key is required (max 128 chars).');
        }
        if (!in_array($billingType, UsageRecord::BILLING_TYPES, true)) {
            throw new InvalidArgumentException("Invalid billing_type: {$billingType}");
        }
        if ($quantity < 0) {
            throw new InvalidArgumentException('quantity cannot be negative.');
        }

        $existing = UsageRecord::where('empresa_id', $empresa->id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
        if ($existing) {
            return $existing;
        }

        $totalCost = round($quantity * max(0.0, $unitCostUsd), 6);
        $resolvedPeriod = $periodKey ?? now()->format('Y-m');

        try {
            return UsageRecord::create([
                'empresa_id' => $empresa->id,
                'idempotency_key' => $idempotencyKey,
                'billing_type' => $billingType,
                'metric' => mb_substr(trim($metric), 0, 50),
                'quantity' => $quantity,
                'unit_cost_usd' => max(0.0, $unitCostUsd),
                'total_cost_usd' => $totalCost,
                'agent_id' => $agentId,
                'model' => $model ? mb_substr($model, 0, 80) : null,
                'correlation_id' => $correlationId ? mb_substr($correlationId, 0, 64) : null,
                'metadata' => LogRedactor::redactPii($metadata),
                'period_key' => $resolvedPeriod,
                'created_at' => now(),
            ]);
        } catch (QueryException) {
            return UsageRecord::where('empresa_id', $empresa->id)
                ->where('idempotency_key', $idempotencyKey)
                ->firstOrFail();
        }
    }

    /** Records a one-off implantation charge strictly separated from subscription usage. */
    public function recordImplantation(
        Empresa $empresa,
        string $idempotencyKey,
        int $amountCents,
        string $notes = '',
        ?User $actor = null,
    ): UsageRecord {
        if ($amountCents < 0) {
            throw new InvalidArgumentException('amountCents cannot be negative.');
        }

        TenantQuota::updateOrCreate(
            ['empresa_id' => $empresa->id],
            [
                'implantation_fee_cents' => $amountCents,
                'implantation_status' => $amountCents > 0 ? 'pending' : 'waived',
                'implantation_notes' => mb_substr(trim($notes), 0, 255) ?: null,
            ],
        );

        $record = $this->record(
            empresa: $empresa,
            idempotencyKey: $idempotencyKey,
            metric: UsageRecord::METRIC_IMPLANTATION_FEE,
            quantity: 1,
            unitCostUsd: round($amountCents / 100, 6),
            billingType: UsageRecord::BILLING_IMPLANTATION,
            metadata: ['amount_cents' => $amountCents, 'notes' => $notes],
        );

        $this->audit->record(
            action: 'billing.implantation_recorded',
            actor: $actor,
            empresa: $empresa,
            targetType: 'usage_record',
            targetId: $record->id,
            context: ['amount_cents' => $amountCents, 'idempotency_key' => $idempotencyKey],
        );

        return $record;
    }

    /**
     * Checks whether the tenant is within its monthly franchise/limit for the given metric.
     *
     * @return array{allowed: bool, reason: ?string, used: int|float, limit: int|float|null}
     */
    public function checkQuota(Empresa $empresa, string $metric, ?string $periodKey = null): array
    {
        $quota = TenantQuota::where('empresa_id', $empresa->id)->first();
        if (!$quota) {
            return ['allowed' => true, 'reason' => null, 'used' => 0, 'limit' => null];
        }

        $period = $periodKey ?? now()->format('Y-m');

        if ($quota->monthly_cost_usd_limit !== null) {
            $costUsed = $this->monthlyCostUsed($empresa->id, $period);
            if ($costUsed >= (float) $quota->monthly_cost_usd_limit) {
                return [
                    'allowed' => false,
                    'reason' => 'monthly_cost_limit_exceeded',
                    'used' => round($costUsed, 6),
                    'limit' => (float) $quota->monthly_cost_usd_limit,
                ];
            }
        }

        $limit = match ($metric) {
            UsageRecord::METRIC_AGENT_RUN => $quota->monthly_agent_runs_limit,
            UsageRecord::METRIC_DELEGATION => $quota->monthly_delegations_limit,
            default => null,
        };

        if ($limit === null) {
            return ['allowed' => true, 'reason' => null, 'used' => 0, 'limit' => null];
        }

        $used = (int) UsageRecord::where('empresa_id', $empresa->id)
            ->where('period_key', $period)
            ->where('billing_type', '!=', UsageRecord::BILLING_IMPLANTATION)
            ->where('metric', $metric)
            ->sum('quantity');

        if ($used >= $limit) {
            return [
                'allowed' => false,
                'reason' => "monthly_{$metric}_limit_exceeded",
                'used' => $used,
                'limit' => $limit,
            ];
        }

        return ['allowed' => true, 'reason' => null, 'used' => $used, 'limit' => $limit];
    }

    /**
     * Monthly usage & billing summary separating subscription consumption from implantation fees.
     *
     * @return array<string, mixed>
     */
    public function summary(Empresa $empresa, ?string $periodKey = null): array
    {
        $period = $periodKey ?? now()->format('Y-m');
        $quota = TenantQuota::where('empresa_id', $empresa->id)->first();

        $subscriptionRows = UsageRecord::where('empresa_id', $empresa->id)
            ->where('period_key', $period)
            ->where('billing_type', '!=', UsageRecord::BILLING_IMPLANTATION)
            ->get();

        $implantationRows = UsageRecord::where('empresa_id', $empresa->id)
            ->where('billing_type', UsageRecord::BILLING_IMPLANTATION)
            ->get();

        $byMetric = $subscriptionRows->groupBy('metric')->map(fn ($rows) => [
            'quantity' => (int) $rows->sum('quantity'),
            'cost_usd' => round((float) $rows->sum('total_cost_usd'), 6),
        ])->all();

        $subscriptionCost = round((float) $subscriptionRows->sum('total_cost_usd'), 6);
        $implantationCost = round((float) $implantationRows->sum('total_cost_usd'), 6);

        $alerts = [];
        $runsUsed = (int) ($byMetric[UsageRecord::METRIC_AGENT_RUN]['quantity'] ?? 0);
        if ($quota?->monthly_agent_runs_limit && $quota->monthly_agent_runs_limit > 0) {
            $ratio = $runsUsed / $quota->monthly_agent_runs_limit;
            if ($ratio >= 1.0) {
                $alerts[] = ['level' => 'critical', 'code' => 'agent_runs_limit_exceeded'];
            } elseif ($ratio >= 0.8) {
                $alerts[] = ['level' => 'warning', 'code' => 'agent_runs_limit_near'];
            }
        }
        if ($quota?->monthly_cost_usd_limit && $quota->monthly_cost_usd_limit > 0) {
            $ratio = $this->monthlyCostUsed($empresa->id, $period) / (float) $quota->monthly_cost_usd_limit;
            if ($ratio >= 1.0) {
                $alerts[] = ['level' => 'critical', 'code' => 'monthly_cost_limit_exceeded'];
            } elseif ($ratio >= 0.8) {
                $alerts[] = ['level' => 'warning', 'code' => 'monthly_cost_limit_near'];
            }
        }

        return [
            'period' => $period,
            'subscription' => [
                'by_metric' => $byMetric,
                'total_cost_usd' => $subscriptionCost,
            ],
            'implantation' => [
                'status' => $quota?->implantation_status ?? 'none',
                'fee_cents' => (int) ($quota?->implantation_fee_cents ?? 0),
                'total_recorded_usd' => $implantationCost,
                'records_count' => $implantationRows->count(),
            ],
            'limits' => [
                'monthly_agent_runs_limit' => $quota?->monthly_agent_runs_limit,
                'monthly_delegations_limit' => $quota?->monthly_delegations_limit,
                'monthly_cost_usd_limit' => $quota?->monthly_cost_usd_limit,
            ],
            'kill_switch_active' => (bool) ($quota?->kill_switch_active ?? false),
            'alerts' => $alerts,
        ];
    }
}
