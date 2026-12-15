<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApiUsage;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\ProspectingSearch;
use App\Models\TenantQuota;
use App\Services\Costs\UsageMeter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Superadmin API costs console.
 * Strictly separates Anthropic (Claude API) consumption — by model, purpose/origin, prompt cache savings,
 * and company/quota — from other paid APIs (Google Places, Twilio Lookup, audio transcription).
 */
class CostsController extends Controller
{
    public const PERIODS = [7, 30, 90];

    /** Spend that goes into finding leads; outreach and conversations come after. */
    public const PROSPECTING_ORIGINS = ['busca', 'enriquecimento', 'score'];

    public function index(Request $request): View
    {
        $dias = in_array((int) $request->query('dias'), self::PERIODS, true) ? (int) $request->query('dias') : 30;
        $empresaId = $request->query('empresa') ? (int) $request->query('empresa') : null;
        if ($empresaId !== null && !Empresa::whereKey($empresaId)->exists()) {
            $empresaId = null;
        }

        $since = now()->subDays($dias);
        $baseQuery = fn () => ApiUsage::where('created_at', '>=', $since)
            ->when($empresaId !== null, fn ($q) => $q->where('empresa_id', $empresaId));

        $totais = ApiUsage::summarize($baseQuery());
        $anthropic = ApiUsage::summarize($baseQuery()->where('servico', 'anthropic'));
        $outrasApis = ApiUsage::summarize($baseQuery()->where('servico', '!=', 'anthropic'));

        $porOrigem = $baseQuery()->groupBy('origem')->orderByDesc('usd')
            ->get(['origem', DB::raw('sum(custo_usd) as usd')])
            ->map(fn ($row) => ['origem' => $row->origem, 'usd' => (float) $row->usd]);

        $anthropicPorOrigem = $baseQuery()->where('servico', 'anthropic')
            ->groupBy('origem')
            ->orderByDesc('usd')
            ->get([
                'origem',
                DB::raw('sum(quantidade) as chamadas'),
                DB::raw('sum(input_tokens + cache_read_tokens + cache_write_tokens) as entrada'),
                DB::raw('sum(output_tokens) as saida'),
                DB::raw('sum(custo_usd) as usd'),
            ])
            ->map(fn ($row) => [
                'origem' => $row->origem,
                'chamadas' => (int) $row->chamadas,
                'entrada' => (int) $row->entrada,
                'saida' => (int) $row->saida,
                'usd' => (float) $row->usd,
            ]);

        // Anthropic breakdown per Claude model: cost, calls, tokens, cache hit rate & USD saved via prompt caching.
        $cache = $baseQuery()->where('servico', 'anthropic')->groupBy('sku')
            ->orderByDesc(DB::raw('sum(custo_usd)'))
            ->get([
                'sku',
                DB::raw('sum(quantidade) as chamadas'),
                DB::raw('sum(input_tokens) as input'),
                DB::raw('sum(output_tokens) as output'),
                DB::raw('sum(cache_read_tokens) as lido'),
                DB::raw('sum(cache_write_tokens) as gravado'),
                DB::raw('sum(web_searches) as web_searches'),
                DB::raw('sum(custo_usd) as usd'),
            ])
            ->map(function ($row) {
                $entrada = (int) $row->input + (int) $row->lido + (int) $row->gravado;
                $lido = (int) $row->lido;

                return [
                    'modelo' => (string) $row->sku,
                    'chamadas' => (int) $row->chamadas,
                    'entrada' => $entrada,
                    'saida' => (int) $row->output,
                    'lido' => $lido,
                    'gravado' => (int) $row->gravado,
                    'web_searches' => (int) $row->web_searches,
                    'usd' => (float) $row->usd,
                    'economia_cache_usd' => UsageMeter::cacheSavingsUsd((string) $row->sku, $lido),
                    'taxa' => $entrada > 0 ? $lido / $entrada : null,
                ];
            });

        $anthropicTotals = [
            'usd' => (float) $anthropic['total_usd'],
            'chamadas' => (int) array_sum(array_column($anthropic['itens'], 'chamadas')),
            'entrada' => (int) array_sum(array_map(
                fn (array $i) => $i['input_tokens'] + $i['cache_read_tokens'] + $i['cache_write_tokens'],
                $anthropic['itens']
            )),
            'saida' => (int) array_sum(array_column($anthropic['itens'], 'output_tokens')),
            'web_searches' => (int) array_sum(array_column($anthropic['itens'], 'web_searches')),
            'economia_cache_usd' => round((float) $cache->sum('economia_cache_usd'), 6),
        ];

        $otherTotals = [
            'usd' => (float) $outrasApis['total_usd'],
            'chamadas' => (int) array_sum(array_column($outrasApis['itens'], 'chamadas')),
        ];

        return view('admin.costs.index', [
            'dias' => $dias,
            'empresaId' => $empresaId,
            'allEmpresas' => Empresa::orderBy('nome')->get(['id', 'nome']),
            'totais' => $totais,
            'anthropic' => $anthropic,
            'anthropicTotals' => $anthropicTotals,
            'anthropicPorOrigem' => $anthropicPorOrigem,
            'anthropicPorEmpresa' => $this->anthropicByEmpresa($since, $empresaId),
            'outrasApis' => $outrasApis,
            'otherTotals' => $otherTotals,
            'porOrigem' => $porOrigem,
            'cache' => $cache,
            'empresas' => $this->byEmpresa($since, $empresaId),
            'buscas' => $this->searches($since, $empresaId),
        ]);
    }

    /** Exports per-company Anthropic vs Other API spend (CSV UTF-8 with BOM for Excel/billing). */
    public function exportCsv(Request $request): StreamedResponse
    {
        $dias = in_array((int) $request->query('dias'), self::PERIODS, true) ? (int) $request->query('dias') : 30;
        $empresaId = $request->query('empresa') ? (int) $request->query('empresa') : null;
        if ($empresaId !== null && !Empresa::whereKey($empresaId)->exists()) {
            $empresaId = null;
        }

        $since = now()->subDays($dias);
        $rows = $this->anthropicByEmpresa($since, $empresaId);
        $filename = 'custos-anthropic-' . now()->format('Y-m-d') . "-{$dias}d.csv";

        return response()->streamDownload(function () use ($rows, $dias) {
            $out = fopen('php://output', 'w');
            if (!$out) {
                return;
            }
            // UTF-8 BOM for clean Excel import in PT-BR.
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'Empresa ID',
                'Empresa',
                'Período (dias)',
                'Chamadas Anthropic',
                'Tokens Anthropic',
                'Agentes/Conversas (USD)',
                'Prospecção/Abordagens (USD)',
                'Fluxos/Simulador (USD)',
                'Total Anthropic (USD)',
                'Outras APIs (USD)',
                'Anthropic Mês Atual (USD)',
                'Teto Mensal (USD)',
                '% do Teto',
            ]);

            foreach ($rows as $row) {
                fputcsv($out, [
                    $row['empresa_id'],
                    self::safeCsvCell((string) $row['empresa']),
                    $dias,
                    $row['anthropic_calls'],
                    $row['anthropic_tokens'],
                    number_format((float) $row['anthropic_agentes'], 6, '.', ''),
                    number_format((float) $row['anthropic_prospeccao'], 6, '.', ''),
                    number_format((float) $row['anthropic_outros'], 6, '.', ''),
                    number_format((float) $row['anthropic_usd'], 6, '.', ''),
                    number_format((float) $row['other_usd'], 6, '.', ''),
                    number_format((float) $row['month_anthropic_usd'], 6, '.', ''),
                    $row['monthly_limit_usd'] !== null ? number_format((float) $row['monthly_limit_usd'], 2, '.', '') : '',
                    $row['quota_pct'] !== null ? $row['quota_pct'] . '%' : '',
                ]);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /** Prevents spreadsheet formula injection (=, +, -, @, tab, CR). */
    private static function safeCsvCell(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }

        return $value;
    }

    /**
     * Anthropic vs Other APIs breakdown per company, including monthly Anthropic spend against quota.
     *
     * @return list<array<string, mixed>>
     */
    private function anthropicByEmpresa($since, ?int $empresaId): array
    {
        $prospList = "'" . implode("','", self::PROSPECTING_ORIGINS) . "'";

        $rows = ApiUsage::where('created_at', '>=', $since)
            ->whereNotNull('empresa_id')
            ->when($empresaId !== null, fn ($q) => $q->where('empresa_id', $empresaId))
            ->groupBy('empresa_id')
            ->get([
                'empresa_id',
                DB::raw("sum(case when servico = 'anthropic' then custo_usd else 0 end) as anthropic_usd"),
                DB::raw("sum(case when servico != 'anthropic' then custo_usd else 0 end) as other_usd"),
                DB::raw("sum(case when servico = 'anthropic' then quantidade else 0 end) as anthropic_calls"),
                DB::raw("sum(case when servico = 'anthropic' then (input_tokens + cache_read_tokens + cache_write_tokens + output_tokens) else 0 end) as anthropic_tokens"),
                DB::raw("sum(case when servico = 'anthropic' and origem in ('conversa','delegacao') then custo_usd else 0 end) as anthropic_agentes"),
                DB::raw("sum(case when servico = 'anthropic' and origem in ({$prospList},'abordagem') then custo_usd else 0 end) as anthropic_prospeccao"),
                DB::raw("sum(case when servico = 'anthropic' and origem in ('workflow','simulador','insights') then custo_usd else 0 end) as anthropic_outros"),
            ]);

        if ($rows->isEmpty()) {
            return [];
        }

        $ids = $rows->pluck('empresa_id')->all();
        $nomes = Empresa::whereKey($ids)->pluck('nome', 'id');
        $quotas = TenantQuota::whereIn('empresa_id', $ids)->get()->keyBy('empresa_id');

        $monthStart = now()->startOfMonth();
        $monthAnthropic = ApiUsage::where('created_at', '>=', $monthStart)
            ->where('servico', 'anthropic')
            ->whereIn('empresa_id', $ids)
            ->groupBy('empresa_id')
            ->selectRaw('empresa_id, sum(custo_usd) as usd')
            ->pluck('usd', 'empresa_id');

        return $rows->map(function ($row) use ($nomes, $quotas, $monthAnthropic) {
            $id = (int) $row->empresa_id;
            $quota = $quotas[$id] ?? null;
            $limit = $quota?->monthly_cost_usd_limit !== null ? (float) $quota->monthly_cost_usd_limit : null;
            $monthSpent = (float) ($monthAnthropic[$id] ?? 0.0);
            $quotaPct = ($limit !== null && $limit > 0) ? min(999, round(($monthSpent / $limit) * 100, 1)) : null;

            return [
                'empresa_id' => $id,
                'empresa' => $nomes[$id] ?? "#{$id}",
                'anthropic_usd' => (float) $row->anthropic_usd,
                'other_usd' => (float) $row->other_usd,
                'anthropic_calls' => (int) $row->anthropic_calls,
                'anthropic_tokens' => (int) $row->anthropic_tokens,
                'anthropic_agentes' => (float) $row->anthropic_agentes,
                'anthropic_prospeccao' => (float) $row->anthropic_prospeccao,
                'anthropic_outros' => (float) $row->anthropic_outros,
                'month_anthropic_usd' => $monthSpent,
                'monthly_limit_usd' => $limit,
                'quota_pct' => $quotaPct,
            ];
        })->sortByDesc('anthropic_usd')->values()->all();
    }

    /** @return list<array{empresa_id: int, empresa: string, total: float, prospeccao: float, buscas: int, qualificados: int, por_qualificado: ?float}> */
    private function byEmpresa($since, ?int $empresaId): array
    {
        $custos = ApiUsage::where('created_at', '>=', $since)
            ->whereNotNull('empresa_id')
            ->when($empresaId !== null, fn ($q) => $q->where('empresa_id', $empresaId))
            ->groupBy('empresa_id')
            ->get([
                'empresa_id',
                DB::raw('sum(custo_usd) as total'),
                DB::raw("sum(case when origem in ('" . implode("','", self::PROSPECTING_ORIGINS) . "') then custo_usd else 0 end) as prospeccao"),
            ])
            ->keyBy('empresa_id');

        $buscas = ProspectingSearch::where('created_at', '>=', $since)
            ->when($empresaId !== null, fn ($q) => $q->where('empresa_id', $empresaId))
            ->groupBy('empresa_id')
            ->selectRaw('empresa_id, count(*) as total')
            ->pluck('total', 'empresa_id');

        $qualificados = [];
        Lead::where('source', 'internet')->where('created_at', '>=', $since)
            ->when($empresaId !== null, fn ($q) => $q->where('empresa_id', $empresaId))
            ->select(['id', 'empresa_id', 'enrichment_status', 'contact_confidence', 'telefone_e164', 'ai_insights'])
            ->lazyById(500)
            ->each(function (Lead $lead) use (&$qualificados) {
                if ($lead->isQualified()) {
                    $qualificados[$lead->empresa_id] = ($qualificados[$lead->empresa_id] ?? 0) + 1;
                }
            });

        $ids = collect($custos->keys())->merge($buscas->keys())->unique();
        $nomes = Empresa::whereKey($ids)->pluck('nome', 'id');

        return $ids
            ->map(function ($id) use ($custos, $buscas, $qualificados, $nomes) {
                $prospeccao = (float) ($custos[$id]->prospeccao ?? 0);
                $q = $qualificados[$id] ?? 0;

                return [
                    'empresa_id' => (int) $id,
                    'empresa' => $nomes[$id] ?? "#{$id}",
                    'total' => (float) ($custos[$id]->total ?? 0),
                    'prospeccao' => $prospeccao,
                    'buscas' => (int) ($buscas[$id] ?? 0),
                    'qualificados' => $q,
                    'por_qualificado' => $q > 0 ? $prospeccao / $q : null,
                ];
            })
            ->sortByDesc('total')
            ->values()
            ->all();
    }

    /** Recent searches with what each cost: the summary saved when it finished, or the running sum. */
    private function searches($since, ?int $empresaId): array
    {
        $searches = ProspectingSearch::where('created_at', '>=', $since)
            ->when($empresaId !== null, fn ($q) => $q->where('empresa_id', $empresaId))
            ->with('empresa:id,nome')
            ->latest('id')
            ->limit(50)
            ->get();

        $live = ApiUsage::whereIn('prospecting_search_id', $searches->modelKeys())->groupBy('prospecting_search_id')
            ->selectRaw('prospecting_search_id, sum(custo_usd) as usd')
            ->pluck('usd', 'prospecting_search_id');

        return $searches->map(function (ProspectingSearch $search) use ($live) {
            $final = $search->stage === 'done' || $search->status === 'failed';
            $custo = $final && isset($search->custos['total_usd']) ? (float) $search->custos['total_usd'] : (float) ($live[$search->id] ?? 0);
            $qualificados = $search->qualifiedLeadsCount();

            $porServico = collect($search->custos['itens'] ?? [])->groupBy('servico')->map->sum('usd')->all();

            return [
                'id' => $search->id,
                'empresa' => $search->empresa?->nome,
                'quando' => $search->created_at,
                'cliente' => $search->tipo_cliente,
                'status' => $search->status,
                'resultados' => (int) $search->results_count,
                'qualificados' => $qualificados,
                'custo' => $custo,
                'parcial' => !$final,
                'por_servico' => $porServico,
                'por_qualificado' => $qualificados > 0 ? $custo / $qualificados : null,
            ];
        })->all();
    }
}
