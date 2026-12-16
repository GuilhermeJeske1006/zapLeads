@php
    $percent = fn (?float $rate) => $rate === null ? '—' : round($rate * 100) . '%';
    $selectClass = 'ui-control ui-control-sm w-auto';
    $topo = max(1, $funil['buscados']);
@endphp

<div class="space-y-6">
    {{-- Funnel --}}
    <section aria-labelledby="funnel-title" class="ui-card">
        <div class="flex flex-wrap items-end justify-between gap-3 mb-5">
            <div>
                <h2 id="funnel-title" class="text-sm font-semibold text-white">{{ __('messages.funnel_title') }}</h2>
                <p class="text-xs text-gray-400 mt-0.5">{{ __('messages.funnel_subtitle') }}</p>
            </div>
            <div class="flex flex-wrap gap-3">
                <div>
                    <label for="funnel-periodo" class="ui-label">{{ __('messages.funnel_period') }}</label>
                    <select id="funnel-periodo" wire:model.live="periodo" @disabled($buscaId !== '') class="{{ $selectClass }} disabled:opacity-50">
                        @foreach (\App\Livewire\Dashboard\ProspectingMetrics::PERIODS as $p)
                            <option value="{{ $p }}">{{ __('messages.funnel_period_' . $p) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="min-w-0 w-full sm:w-auto">
                    <label for="funnel-busca" class="ui-label">{{ __('messages.funnel_search') }}</label>
                    <select id="funnel-busca" wire:model.live="buscaId" class="ui-control ui-control-sm w-full sm:w-auto sm:max-w-64">
                        <option value="">{{ __('messages.funnel_all_searches') }}</option>
                        @foreach ($searches as $s)
                            <option value="{{ $s->id }}">{{ $s->created_at->setTimezone($timezone)->format('d/m') }} · {{ \Illuminate\Support\Str::limit($s->tipo_cliente, 40) }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
        </div>

        @if ($funil['buscados'] === 0)
            <p class="text-sm text-gray-400 text-center py-6">
                {{ __('messages.funnel_empty') }}
                <a href="{{ route('prospeccao.index') }}" class="text-emerald-400 hover:text-emerald-300 underline rounded">{{ __('messages.funnel_empty_cta') }}</a>
            </p>
        @else
            <ol class="space-y-2.5">
                @foreach (\App\Services\Metrics\FunnelReport::STAGES as $i => $stage)
                    @php
                        $count = $funil[$stage];
                        $previous = $i > 0 ? $funil[\App\Services\Metrics\FunnelReport::STAGES[$i - 1]] : null;
                    @endphp
                    <li class="grid grid-cols-[1fr_auto] gap-x-3 gap-y-1 items-center sm:grid-cols-[minmax(7rem,10rem)_1fr_auto]">
                        <span class="text-sm text-gray-300">{{ __('messages.funnel_stage_' . $stage) }}</span>
                        <div class="col-span-2 row-start-2 h-4 sm:h-6 sm:col-span-1 sm:row-start-auto bg-gray-800 rounded-md overflow-hidden" aria-hidden="true">
                            <div class="h-full bg-emerald-500/70 rounded-md" style="width: {{ max($count > 0 ? 2 : 0, round($count / $topo * 100)) }}%"></div>
                        </div>
                        <span class="text-sm tabular-nums text-white text-right sm:min-w-24">
                            {{ $count }}
                            @if ($previous !== null)
                                <span class="text-xs text-gray-400">· {{ $previous > 0 ? $percent($count / $previous) : '—' }}</span>
                            @endif
                        </span>
                    </li>
                @endforeach
            </ol>
            <p class="text-xs text-gray-400 mt-4">{{ __('messages.funnel_hint') }}</p>
        @endif
    </section>

    <section class="ui-card space-y-3" aria-labelledby="segments-title">
        <h3 id="segments-title" class="text-sm font-semibold text-white">{{ __('prospecting.segments_title') }}</h3>
        <label for="metric-segment" class="sr-only">{{ __('prospecting.segments_title') }}</label>
        <select id="metric-segment" wire:model.live="segmento" class="ui-control">
            @foreach (['source', 'city', 'cnae', 'size'] as $dimension)
                <option value="{{ $dimension }}">{{ __('prospecting.segment_' . $dimension) }}</option>
            @endforeach
        </select>
        <p class="text-xs text-gray-400">{{ __('prospecting.segment_cost_hint') }}</p>
        <div class="overflow-x-auto">
            <table class="ui-table ui-table-compact">
                <thead><tr>
                    @foreach (['segment', 'leads', 'attended', 'won', 'cost_per_attended', 'cost_per_won'] as $column)
                        <th scope="col">{{ __('prospecting.metric_' . $column) }}</th>
                    @endforeach
                </tr></thead>
                <tbody>
                    @forelse ($segments as $row)
                        <tr>
                            <th scope="row">{{ $row['segment'] }}</th>
                            <td>{{ $row['leads'] }}</td><td>{{ $row['attended'] }}</td><td>{{ $row['won'] }}</td>
                            @foreach (['cost_per_attended', 'cost_per_won'] as $cost)
                                <td>{{ $row[$cost] === null ? '—' : 'US$ ' . number_format($row[$cost], 4) }}</td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="6">{{ __('messages.ab_no_sends') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    {{-- A/B --}}
    <section aria-labelledby="ab-title" class="ui-card">
        <h3 id="ab-title" class="text-sm font-semibold text-white">{{ __('messages.ab_title') }}</h3>
        <p class="text-xs text-gray-400 mt-0.5 mb-4">{{ __('prospecting.commercial_ab_hint') }}</p>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
            <div class="lg:col-span-2 overflow-x-auto">
                <table class="ui-table ui-table-compact">
                    <caption class="sr-only">{{ __('messages.ab_by_angle') }}</caption>
                    <thead>
                        <tr>
                            <th scope="col">{{ __('messages.outreach_angles') }}</th>
                            <th scope="col" class="text-right">{{ __('messages.ab_sent') }}</th>
                            <th scope="col" class="text-right">{{ __('prospecting.commercial_positive') }}</th>
                            <th scope="col" class="text-right">{{ __('messages.ab_rate') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($angles as $angle => $row)
                            <tr>
                                <th scope="row">
                                    {{ __('messages.outreach_angle_' . $angle) }}
                                    @if ($winner === $angle)
                                        <span class="ui-badge ui-badge-green ml-1 inline-flex">{{ __('messages.ab_winner') }}</span>
                                    @elseif ($winner === null && $row['envios'] < \App\Services\Prospecting\AngleExperiment::MIN_SENDS)
                                        <span class="block text-xs text-gray-400">{{ __('messages.ab_collecting', ['sent' => $row['envios'], 'min' => \App\Services\Prospecting\AngleExperiment::MIN_SENDS]) }}</span>
                                    @endif
                                </th>
                                <td class="text-right tabular-nums">{{ $row['envios'] }}</td>
                                <td class="text-right tabular-nums">{{ $row['respostas'] }}</td>
                                <td class="text-right tabular-nums text-white">{{ $percent($row['taxa']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="space-y-5">
                <div>
                    <h4 class="text-xs font-medium text-gray-300 mb-2">{{ __('messages.ab_by_channel') }}</h4>
                    @forelse ($canais as $row)
                        <p class="flex justify-between gap-3 text-sm py-1">
                            <span class="text-gray-300">{{ __('messages.ab_channel_' . $row['canal']) }}</span>
                            <span class="tabular-nums text-white">{{ $percent($row['taxa']) }} <span class="text-xs text-gray-400">({{ $row['respostas'] }}/{{ $row['envios'] }})</span></span>
                        </p>
                    @empty
                        <p class="text-xs text-gray-400">{{ __('messages.ab_no_sends') }}</p>
                    @endforelse
                </div>
                <div>
                    <h4 class="text-xs font-medium text-gray-300 mb-2">{{ __('messages.ab_by_template') }}</h4>
                    @forelse ($templates as $row)
                        <p class="flex justify-between gap-3 text-sm py-1">
                            <span class="text-gray-300 truncate">{{ $row['template'] }}</span>
                            <span class="tabular-nums text-white shrink-0">{{ $percent($row['taxa']) }} <span class="text-xs text-gray-400">({{ $row['respostas'] }}/{{ $row['envios'] }})</span></span>
                        </p>
                    @empty
                        <p class="text-xs text-gray-400">{{ __('messages.ab_no_templates') }}</p>
                    @endforelse
                </div>
            </div>
        </div>
    </section>
</div>
