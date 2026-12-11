<?php

namespace App\Services\Costs;

use App\Models\ApiUsage;
use App\Models\Empresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DailyBudget
{
    /** A row lock serializes reservations made by workers for the same empresa. */
    public function reserve(?int $empresaId, string $bucket, float $upperBound): ?string
    {
        if (!$empresaId) {
            return null;
        }

        return DB::transaction(function () use ($empresaId, $bucket, $upperBound) {
            $empresa = Empresa::whereKey($empresaId)->lockForUpdate()->first();
            if (!$empresa?->piloto_ativo) {
                return null;
            }
            if ($empresa->operacao_pausada_at || $upperBound <= 0 || !is_finite($upperBound)) {
                throw new BudgetExceeded('Paid operation paused or unpriced');
            }

            $start = CarbonImmutable::now($empresa->timezone ?: config('app.timezone'))->startOfDay()->utc();
            $usage = ApiUsage::where('empresa_id', $empresaId)->where('created_at', '>=', $start);
            $bucket === 'service'
                ? $usage->where('origem', 'conversa')
                : $usage->where(fn ($q) => $q->whereNull('origem')->orWhere('origem', '!=', 'conversa'));
            $held = (float) DB::table('api_budget_reservations')->where('empresa_id', $empresaId)
                ->where('bucket', $bucket)->where('expires_at', '>', now())->sum('amount_usd');
            $limit = $bucket === 'service' ? $empresa->piloto_atendimento_dia_usd : $empresa->piloto_gasto_dia_usd;
            if ((float) $usage->sum('custo_usd') + $held + $upperBound > $limit + 0.00000001) {
                throw new BudgetExceeded('Daily API budget exhausted');
            }

            $id = (string) Str::uuid();
            DB::table('api_budget_reservations')->insert([
                'id' => $id, 'empresa_id' => $empresaId, 'bucket' => $bucket,
                'amount_usd' => $upperBound, 'created_at' => now(), 'expires_at' => now()->addDay(),
            ]);
            return $id;
        }, 5);
    }
}
