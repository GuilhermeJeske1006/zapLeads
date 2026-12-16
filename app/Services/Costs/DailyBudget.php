<?php

namespace App\Services\Costs;

use App\Models\ApiUsage;
use App\Models\Empresa;
use App\Models\TenantQuota;
use App\Services\Operations\UsageLedgerService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DailyBudget
{
    /** A row lock serializes reservations made by workers for the same empresa. */
    public function reserve(?int $empresaId, string $bucket, float $upperBound, bool $allowPaused = false): ?string
    {
        if (!$empresaId) {
            return null;
        }

        return DB::transaction(function () use ($empresaId, $bucket, $upperBound, $allowPaused) {
            $empresa = Empresa::whereKey($empresaId)->lockForUpdate()->first();
            if (!$empresa) {
                return null;
            }
            $monthlyLimit = TenantQuota::where('empresa_id', $empresaId)->value('monthly_cost_usd_limit');
            if (!$empresa->piloto_ativo && $monthlyLimit === null) {
                return null;
            }
            if ((!$allowPaused && $empresa->operacao_pausada_at) || $upperBound <= 0 || !is_finite($upperBound)) {
                throw new BudgetExceeded('Paid operation paused or unpriced');
            }

            $activeReservations = DB::table('api_budget_reservations')->where('empresa_id', $empresaId)
                ->where('expires_at', '>', now());
            if ($monthlyLimit !== null) {
                $used = app(UsageLedgerService::class)->monthlyCostUsed($empresaId, now()->format('Y-m'));
                if ($used + (float) (clone $activeReservations)->sum('amount_usd') + $upperBound > (float) $monthlyLimit + 0.00000001) {
                    throw new BudgetExceeded('Monthly API budget exhausted', 'monthly_cost_limit_exceeded');
                }
            }
            if ($empresa->piloto_ativo) {
                $start = CarbonImmutable::now($empresa->timezone ?: config('app.timezone'))->startOfDay()->utc();
                $usage = ApiUsage::where('empresa_id', $empresaId)->where('created_at', '>=', $start);
                $bucket === 'service'
                    ? $usage->where('origem', 'conversa')
                    : $usage->where(fn ($q) => $q->whereNull('origem')->orWhere('origem', '!=', 'conversa'));
                $held = (float) $activeReservations->where('bucket', $bucket)
                    ->where('created_at', '>', now()->subDay())->sum('amount_usd');
                $limit = $bucket === 'service' ? $empresa->piloto_atendimento_dia_usd : $empresa->piloto_gasto_dia_usd;
                if ((float) $usage->sum('custo_usd') + $held + $upperBound > $limit + 0.00000001) {
                    throw new BudgetExceeded('Daily API budget exhausted');
                }
            }

            $id = (string) Str::uuid();
            DB::table('api_budget_reservations')->insert([
                'id' => $id, 'empresa_id' => $empresaId, 'bucket' => $bucket,
                'amount_usd' => $upperBound, 'created_at' => now(),
                'expires_at' => $monthlyLimit === null ? now()->addDay() : max(now()->addDay(), now()->startOfMonth()->addMonth()),
            ]);
            return $id;
        }, 5);
    }
}
