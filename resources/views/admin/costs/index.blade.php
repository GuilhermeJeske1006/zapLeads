<x-app-layout>
    <x-slot name="title">{{ __('messages.costs_title') }}</x-slot>

    @php
        $usd = fn (?float $v) => $v === null ? '—' : 'US$ ' . number_format($v, $v > 0 && $v < 1 ? 4 : 2, ',', '.');
        $percent = fn (?float $rate) => $rate === null ? '—' : round($rate * 100) . '%';
        $num = fn (int $v) => number_format($v, 0, ',', '.');
        $origem = fn (?string $o) => __('messages.cost_origin_' . ($o ?: 'outros'));
        $totalAllUsd = (float) ($totais['total_usd'] ?? 0);
        $anthropicUsd = (float) ($anthropicTotals['usd'] ?? 0);
        $otherUsd = (float) ($otherTotals['usd'] ?? 0);
        $anthropicShare = $totalAllUsd > 0 ? round(($anthropicUsd / $totalAllUsd) * 100, 1) : 0;
        $otherShare = $totalAllUsd > 0 ? round(($otherUsd / $totalAllUsd) * 100, 1) : 0;
    @endphp

    <div class="space-y-6">
        {{-- Top bar & filters --}}
        <div class="ui-card flex flex-wrap items-end justify-between gap-4">
            <div class="space-y-1 max-w-2xl">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="ui-badge ui-badge-violet">API Anthropic Separada</span>
                    @if ($empresaId !== null)
                        <a href="{{ route('admin.costs.index', ['dias' => $dias]) }}"
                           class="ui-badge ui-badge-neutral hover:border-gray-500 transition-colors">
                            Filtrado: {{ $allEmpresas->firstWhere('id', $empresaId)?->nome ?? "#{$empresaId}" }} ✕
                        </a>
                    @endif
                </div>
                <p class="text-sm text-gray-200">{{ __('messages.costs_intro') }}</p>
                <p class="text-xs text-gray-400">{{ __('messages.costs_qualified_hint', ['fit' => config('costs.qualified_min_fit')]) }}</p>
            </div>

            <form method="GET" action="{{ route('admin.costs.index') }}" class="flex min-w-0 w-full flex-wrap items-end gap-3 xl:w-auto">
                <div class="min-w-0 w-full sm:w-64">
                    <label for="costs-empresa" class="ui-label">Empresa</label>
                    <select id="costs-empresa" name="empresa" onchange="this.form.submit()" class="ui-control w-full">
                        <option value="">Todas as empresas</option>
                        @foreach ($allEmpresas as $empOpt)
                            <option value="{{ $empOpt->id }}" @selected($empresaId === (int) $empOpt->id)>
                                {{ $empOpt->nome }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="costs-dias" class="ui-label">{{ __('messages.funnel_period') }}</label>
                    <select id="costs-dias" name="dias" onchange="this.form.submit()" class="ui-control w-auto">
                        @foreach (\App\Http\Controllers\Admin\CostsController::PERIODS as $p)
                            <option value="{{ $p }}" @selected($p === $dias)>{{ __('messages.funnel_period_' . $p) }}</option>
                        @endforeach
                    </select>
                </div>
                <a href="{{ route('admin.costs.export', array_filter(['dias' => $dias, 'empresa' => $empresaId])) }}"
                   class="ui-btn ui-btn-secondary shrink-0">
                    Exportar CSV (Anthropic)
                </a>
                <noscript><button class="ui-btn ui-btn-secondary">{{ __('messages.apply') }}</button></noscript>
            </form>
        </div>

        {{-- Primary separation KPIs: Anthropic vs Other APIs vs Grand Total --}}
        <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
            <section class="ui-card border-violet-500/40 bg-gradient-to-br from-violet-500/10 via-gray-900 to-gray-900 space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-xs font-semibold uppercase tracking-wider text-violet-300">API Anthropic (Claude)</h2>
                    <span class="ui-badge ui-badge-violet tabular-nums">{{ $anthropicShare }}% do total</span>
                </div>
                <p class="text-2xl sm:text-3xl font-bold text-white tabular-nums break-words">{{ $usd($anthropicUsd) }}</p>
                <div class="grid grid-cols-2 gap-2 pt-2 border-t border-gray-800/80 text-xs">
                    <div class="min-w-0">
                        <span class="text-gray-400 block">Chamadas</span>
                        <strong class="text-gray-100 tabular-nums break-words">{{ $num($anthropicTotals['chamadas']) }}</strong>
                    </div>
                    <div class="min-w-0">
                        <span class="text-gray-400 block">Tokens (in / out)</span>
                        <strong class="text-gray-100 tabular-nums break-words">{{ $num($anthropicTotals['entrada']) }} / {{ $num($anthropicTotals['saida']) }}</strong>
                    </div>
                </div>
                @if ($anthropicTotals['economia_cache_usd'] > 0)
                    <p class="text-xs text-emerald-300">
                        Economia estimada com cache: <strong class="tabular-nums">{{ $usd($anthropicTotals['economia_cache_usd']) }}</strong>
                    </p>
                @endif
            </section>

            <section class="ui-card space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Outras APIs Pagas</h2>
                    <span class="ui-badge ui-badge-neutral tabular-nums">{{ $otherShare }}% do total</span>
                </div>
                <p class="text-2xl sm:text-3xl font-bold text-white tabular-nums break-words">{{ $usd($otherUsd) }}</p>
                <p class="text-xs text-gray-400 pt-2 border-t border-gray-800/80">
                    Google Places, Twilio Lookup e Transcrição de áudio (OpenAI / Groq) ·
                    <strong class="text-gray-200 tabular-nums">{{ $num($otherTotals['chamadas']) }}</strong> chamadas.
                </p>
            </section>

            <section class="ui-card space-y-3 md:col-span-2 xl:col-span-1">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-xs font-semibold uppercase tracking-wider text-gray-400">{{ __('messages.costs_total') }} ({{ $dias }}d)</h2>
                    <span class="ui-badge ui-badge-green">Consolidado</span>
                </div>
                <p class="text-2xl sm:text-3xl font-bold text-white tabular-nums break-words">{{ $usd($totalAllUsd) }}</p>
                <div class="pt-2 border-t border-gray-800/80 space-y-1.5">
                    <div class="ui-progress" role="img" aria-label="Proporção Anthropic {{ $anthropicShare }}% vs Outras APIs {{ $otherShare }}%">
                        <div class="ui-progress-bar bg-violet-500" style="width: {{ min(100, $anthropicShare) }}%"></div>
                    </div>
                    <div class="flex justify-between text-[11px] text-gray-400 tabular-nums">
                        <span>Anthropic {{ $anthropicShare }}%</span>
                        <span>Outras APIs {{ $otherShare }}%</span>
                    </div>
                </div>
            </section>
        </div>

        {{-- Dedicated Anthropic Section: By Origin + By Model & Prompt Cache --}}
        <div class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="text-base font-semibold text-white">Detalhamento — API Anthropic (Claude)</h2>
                    <p class="text-xs text-gray-400">Consumo isolado da Anthropic por finalidade, modelo e eficiência do cache de prompt.</p>
                </div>
            </div>

            {{-- Anthropic by purpose/origin (full-width clean grid) --}}
            <section class="ui-card space-y-3">
                <h3 class="text-sm font-semibold text-white">Anthropic por finalidade</h3>
                @if ($anthropicPorOrigem->isEmpty())
                    <p class="text-xs text-gray-400 py-4 text-center">{{ __('messages.costs_empty') }}</p>
                @else
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                        @foreach ($anthropicPorOrigem as $row)
                            @php
                                $rowPct = $anthropicUsd > 0 ? round(($row['usd'] / $anthropicUsd) * 100, 1) : 0;
                            @endphp
                            <div class="p-3 rounded-xl border border-gray-800 bg-gray-950/50 space-y-1.5">
                                <div class="flex items-center justify-between gap-2 text-xs">
                                    <span class="text-gray-200 font-medium truncate">{{ $origem($row['origem']) }}</span>
                                    <span class="text-white font-semibold tabular-nums shrink-0">{{ $usd($row['usd']) }}</span>
                                </div>
                                <div class="ui-progress">
                                    <div class="ui-progress-bar bg-violet-500/80" style="width: {{ max(2, min(100, $rowPct)) }}%"></div>
                                </div>
                                <p class="text-[11px] text-gray-400 tabular-nums">
                                    {{ $num($row['chamadas']) }} chamadas · {{ $num($row['entrada']) }} in / {{ $num($row['saida']) }} out ({{ $rowPct }}%)
                                </p>
                            </div>
                        @endforeach
                    </div>
                @endif
            </section>

            {{-- Anthropic by Claude model + cache --}}
            <section class="ui-card overflow-x-auto p-0">
                <table class="ui-table ui-table-compact">
                    <caption class="ui-table-caption">Modelos Claude &amp; {{ __('messages.costs_cache_title') }}</caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('messages.costs_model') }}</th>
                            <th scope="col" class="text-right">{{ __('messages.costs_calls') }}</th>
                            <th scope="col" class="text-right">Entrada / Saída</th>
                            <th scope="col" class="text-right">Cache (taxa / econ.)</th>
                            <th scope="col" class="text-right">{{ __('messages.costs_cost') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($cache as $row)
                            <tr>
                                <th scope="row">
                                    <span class="font-mono text-xs text-white">{{ $row['modelo'] }}</span>
                                    @if ($row['web_searches'] > 0)
                                        <span class="block text-[11px] text-gray-400">{{ __('messages.costs_web_searches', ['count' => $num($row['web_searches'])]) }}</span>
                                    @endif
                                </th>
                                <td class="text-right tabular-nums">{{ $num($row['chamadas']) }}</td>
                                <td class="text-right tabular-nums text-xs">
                                    {{ $num($row['entrada']) }} / {{ $num($row['saida']) }}
                                    @if ($row['lido'] > 0 || $row['gravado'] > 0)
                                        <span class="block text-[11px] text-gray-400">cache {{ $num($row['lido']) }} lido · {{ $num($row['gravado']) }} grav.</span>
                                    @endif
                                </td>
                                <td class="text-right tabular-nums text-xs">
                                    <span class="text-white font-medium">{{ $percent($row['taxa']) }}</span>
                                    @if ($row['economia_cache_usd'] > 0)
                                        <span class="block text-[11px] text-emerald-300">-{{ $usd($row['economia_cache_usd']) }}</span>
                                    @endif
                                </td>
                                <td class="text-right tabular-nums font-semibold text-white">{{ $usd($row['usd']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="ui-table-empty">{{ __('messages.costs_empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
                <p class="px-4 pb-3 pt-2 text-xs text-gray-400">{{ __('messages.costs_tokens_hint') }} {{ __('messages.costs_cache_hint') }}</p>
            </section>

            {{-- Anthropic spend per company + quota tracking --}}
            <section class="ui-card overflow-x-auto p-0">
                <table class="ui-table ui-table-compact">
                    <caption class="ui-table-caption">Anthropic vs Outras APIs por Empresa (com teto mensal)</caption>
                    <thead>
                        <tr>
                            <th scope="col">Empresa</th>
                            <th scope="col" class="text-right">Agentes / Conv.</th>
                            <th scope="col" class="text-right">Prospecção</th>
                            <th scope="col" class="text-right">Fluxos / Sim.</th>
                            <th scope="col" class="text-right">Total Anthropic</th>
                            <th scope="col" class="text-right">Outras APIs</th>
                            <th scope="col" class="text-right">Teto Mensal</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($anthropicPorEmpresa as $row)
                            <tr>
                                <th scope="row">
                                    <div class="flex items-center gap-2">
                                        <a href="{{ route('admin.costs.index', ['dias' => $dias, 'empresa' => $row['empresa_id']]) }}"
                                           class="font-medium text-white hover:text-violet-300 hover:underline">
                                            {{ $row['empresa'] }}
                                        </a>
                                        <a href="{{ route('admin.tenants.studio', ['empresa' => $row['empresa_id'], 'tab' => 'agentes']) }}"
                                           class="text-[11px] text-gray-400 hover:text-gray-200">
                                            Estúdio →
                                        </a>
                                    </div>
                                    <span class="block text-[11px] text-gray-400 tabular-nums">
                                        {{ $num($row['anthropic_calls']) }} chamadas · {{ $num($row['anthropic_tokens']) }} tokens
                                    </span>
                                </th>
                                <td class="text-right tabular-nums">{{ $usd($row['anthropic_agentes']) }}</td>
                                <td class="text-right tabular-nums">{{ $usd($row['anthropic_prospeccao']) }}</td>
                                <td class="text-right tabular-nums">{{ $usd($row['anthropic_outros']) }}</td>
                                <td class="text-right tabular-nums font-semibold text-violet-300">{{ $usd($row['anthropic_usd']) }}</td>
                                <td class="text-right tabular-nums text-gray-300">{{ $usd($row['other_usd']) }}</td>
                                <td class="text-right tabular-nums">
                                    @if ($row['monthly_limit_usd'] !== null)
                                        @php
                                            $pct = (float) ($row['quota_pct'] ?? 0);
                                            $barColor = $pct >= 100 ? 'bg-red-500' : ($pct >= 80 ? 'bg-amber-400' : 'bg-emerald-500');
                                        @endphp
                                        <div class="inline-flex flex-col items-end gap-1 min-w-[130px]">
                                            <span class="text-xs {{ $pct >= 100 ? 'text-red-300 font-semibold' : ($pct >= 80 ? 'text-amber-300' : 'text-gray-200') }}">
                                                {{ $usd($row['month_anthropic_usd']) }} / {{ $usd($row['monthly_limit_usd']) }}
                                            </span>
                                            <div class="ui-progress w-28">
                                                <div class="ui-progress-bar {{ $barColor }}" style="width: {{ min(100, $pct) }}%"></div>
                                            </div>
                                        </div>
                                    @else
                                        <span class="text-xs text-gray-400">Sem teto ({{ $usd($row['month_anthropic_usd']) }} mês)</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="ui-table-empty">{{ __('messages.costs_empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </section>
        </div>

        {{-- Other Paid APIs (Non-Anthropic) separated cleanly --}}
        <section class="ui-card overflow-x-auto p-0">
            <table class="ui-table">
                <caption class="ui-table-caption">Outras APIs Pagas (fora da Anthropic)</caption>
                <thead>
                    <tr>
                        <th scope="col">{{ __('messages.costs_service') }}</th>
                        <th scope="col" class="text-right">{{ __('messages.costs_calls') }}</th>
                        <th scope="col" class="text-right">{{ __('messages.costs_cost') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($outrasApis['itens'] as $item)
                        <tr>
                            <th scope="row">
                                <span class="text-gray-200">{{ __('messages.cost_service_' . $item['servico']) }}</span>
                                <span class="block text-xs text-gray-400 font-mono">{{ $item['sku'] }}</span>
                            </th>
                            <td class="text-right tabular-nums">{{ $num($item['chamadas']) }}</td>
                            <td class="text-right tabular-nums text-white">{{ $usd($item['usd']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="ui-table-empty">Nenhum gasto em APIs fora da Anthropic neste período.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>

        {{-- Prospecting efficiency per empresa (kept compatible with qualified-lead report) --}}
        <section class="ui-card overflow-x-auto p-0">
            <table class="ui-table ui-table-compact">
                <caption class="ui-table-caption">{{ __('messages.costs_by_empresa') }} — Prospecção &amp; Lead Qualificado</caption>
                <thead>
                    <tr>
                        <th scope="col">{{ __('messages.costs_empresa') }}</th>
                        <th scope="col" class="text-right">{{ __('messages.costs_searches') }}</th>
                        <th scope="col" class="text-right">{{ __('messages.costs_prospecting') }}</th>
                        <th scope="col" class="text-right">{{ __('messages.costs_total') }}</th>
                        <th scope="col" class="text-right">{{ __('messages.costs_qualified') }}</th>
                        <th scope="col" class="text-right">{{ __('messages.costs_per_qualified') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($empresas as $row)
                        <tr>
                            <th scope="row">{{ $row['empresa'] }}</th>
                            <td class="text-right tabular-nums">{{ $row['buscas'] }}</td>
                            <td class="text-right tabular-nums">{{ $usd($row['prospeccao']) }}</td>
                            <td class="text-right tabular-nums">{{ $usd($row['total']) }}</td>
                            <td class="text-right tabular-nums">{{ $row['qualificados'] }}</td>
                            <td class="text-right tabular-nums text-white">{{ $usd($row['por_qualificado']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="ui-table-empty">{{ __('messages.costs_empty') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>

        {{-- Per search --}}
        <section class="ui-card overflow-x-auto p-0">
            <table class="ui-table ui-table-compact">
                <caption class="ui-table-caption">{{ __('messages.costs_by_search') }}</caption>
                <thead>
                    <tr>
                        <th scope="col">{{ __('messages.costs_search') }}</th>
                        <th scope="col" class="text-right">{{ __('messages.costs_results') }}</th>
                        <th scope="col" class="text-right">{{ __('messages.costs_qualified') }}</th>
                        <th scope="col" class="text-right">{{ __('messages.costs_cost') }}</th>
                        <th scope="col" class="text-right">{{ __('messages.costs_per_qualified') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($buscas as $row)
                        <tr>
                            <th scope="row">
                                <span class="text-gray-200">{{ $row['empresa'] }}</span>
                                <span class="block text-xs text-gray-400">#{{ $row['id'] }} · {{ $row['quando']->format('d/m H:i') }} · {{ \Illuminate\Support\Str::limit($row['cliente'], 50) }}</span>
                            </th>
                            <td class="text-right tabular-nums">{{ $row['resultados'] }}</td>
                            <td class="text-right tabular-nums">{{ $row['qualificados'] }}</td>
                            <td class="text-right tabular-nums">
                                {{ $usd($row['custo']) }}
                                @if ($row['parcial'])
                                    <span class="block text-xs text-amber-300">{{ __('messages.costs_partial') }}</span>
                                @elseif ($row['por_servico'])
                                    <span class="block text-xs text-gray-400">
                                        {{ collect($row['por_servico'])->map(fn ($v, $s) => __('messages.cost_service_' . $s) . ' ' . $usd($v))->join(' · ') }}
                                    </span>
                                @endif
                            </td>
                            <td class="text-right tabular-nums text-white">{{ $usd($row['por_qualificado']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="ui-table-empty">{{ __('messages.costs_empty') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>
    </div>
</x-app-layout>
