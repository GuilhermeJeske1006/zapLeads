<div id="leads-table" class="space-y-4">

    @if ($pendingDrafts > 0)
        <a href="{{ route('prospeccao.index', ['passo' => 'abordagens']) }}"
           class="ui-alert ui-alert-warning flex flex-wrap items-center justify-between gap-2 hover:bg-amber-500/15">
            <span>{{ trans_choice('messages.drafts_waiting_review', $pendingDrafts, ['count' => $pendingDrafts]) }}</span>
            <span class="font-medium underline">{{ __('messages.review_now') }}</span>
        </a>
    @endif

    {{-- Ações --}}
    <div class="flex flex-wrap items-center justify-end gap-2">
        <a href="{{ route('prospeccao.index') }}"
           class="ui-btn ui-btn-sm ui-btn-secondary gap-1.5">
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            {{ __('messages.find_customers') }}
        </a>

        <button type="button" wire:click="abrirAddModal"
                class="ui-btn ui-btn-sm ui-btn-primary gap-1.5">
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
            {{ __('messages.add_lead') }}
        </button>

        <details class="relative">
            <summary class="ui-btn ui-btn-sm ui-btn-secondary cursor-pointer">{{ __('Mais ações') }}</summary>
            <div class="ui-card absolute right-0 top-full z-30 mt-2 w-64 max-w-[calc(100vw-2rem)] space-y-3">
                <p class="text-xs text-gray-400">{{ __('Estas ações afetam todos os leads da empresa ativa, incluindo os ocultos pelos filtros.') }}</p>
        <button type="button" wire:click="recalcularScores" wire:confirm="{{ __('messages.rescore_confirm') }}" title="{{ __('messages.rescore_hint') }}"
                class="ui-btn ui-btn-sm ui-btn-secondary gap-1.5">
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
            </svg>
            {{ __('messages.rescore_leads') }}
        </button>

        <button type="button" wire:click="deleteAllLeads" wire:confirm.prompt="{{ __('messages.delete_all_leads_confirm') }}\n\n{{ __('Digite :palavra para confirmar.', ['palavra' => __('EXCLUIR')]) }}|{{ __('EXCLUIR') }}"
                class="ui-btn ui-btn-sm ui-btn-danger-soft gap-1.5">
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/>
            </svg>
            {{ __('messages.delete_all') }}
        </button>
            </div>
        </details>
    </div>

    {{-- Filtros --}}
    <div class="ui-card">
        <div class="flex flex-wrap items-end gap-3">
            <div class="flex-1 min-w-40">
                <label for="leads-search" class="ui-label">{{ __('messages.search_by_name') }}</label>
                <input id="leads-search" wire:model.live.debounce.300ms="search" type="search" placeholder="{{ __('messages.search_by_name_placeholder') }}"
                       class="ui-control">
            </div>

            <div>
                <label for="leads-status" class="ui-label">{{ __('messages.funnel_stage') }}</label>
                <select id="leads-status" wire:model.live="filterStatus"
                        class="ui-control w-auto">
                    <option value="">{{ __('messages.all') }}</option>
                    @foreach (\App\Models\Lead::STATUSES as $val => $meta)
                        <option value="{{ $val }}">{{ \App\Models\Lead::statusLabel($val) }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="leads-origem" class="ui-label">{{ __('messages.lead_origin') }}</label>
                <select id="leads-origem" wire:model.live="filterSource"
                        class="ui-control w-auto">
                    <option value="">{{ __('messages.all') }}</option>
                    @foreach (array_keys(\App\Livewire\Leads\LeadsTable::ORIGENS) as $origem)
                        <option value="{{ $origem }}">{{ __('messages.lead_source_' . $origem) }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="leads-cnpj" class="ui-label">CNPJ</label>
                <select id="leads-cnpj" wire:model.live="filterCnpj"
                        class="ui-control w-auto">
                    <option value="">{{ __('messages.all') }}</option>
                    <option value="ambiguo">{{ __('messages.cnpj_to_choose') }}</option>
                </select>
            </div>

            <div>
                <label for="leads-distance" class="ui-label">{{ __('Distância') }}</label>
                <select id="leads-distance" class="ui-control" wire:change="changeDistance($event.target.value)">
                    <option value="" @selected(!$filterNearby && !$geoFilterEnabled)>{{ __('Sem filtro') }}</option>
                    <option value="company" @selected($filterNearby)>{{ __('Raio da empresa') }}</option>
                    <option value="map" @selected($geoFilterEnabled)>{{ __('Outro local') }}</option>
                </select>
            </div>

            @if ($hasFilters)
                <button type="button" wire:click="limparFiltros"
                        class="text-xs text-gray-300 hover:text-white underline pb-2 rounded">
                    {{ __('messages.clear_filters') }}
                </button>
            @endif
        </div>

        {{-- Filtro por local --}}
        <div class="{{ $geoFilterEnabled ? '' : 'hidden' }} mt-4 pt-4 border-t border-gray-800" data-leads-geo-panel>
            <div class="flex flex-wrap items-center gap-3">
                <div class="flex items-center gap-2 min-w-0">
                    <span class="text-xs text-gray-400 shrink-0">{{ __('messages.geo_center') }}</span>
                    @if ($geoLabel)
                        <span class="text-xs text-amber-300 truncate max-w-full sm:max-w-[520px]" title="{{ $geoLabel }}">{{ $geoLabel }}</span>
                    @else
                        <span class="text-xs text-gray-400">{{ __('messages.geo_center_pick') }}</span>
                    @endif
                </div>

                <div class="ml-auto flex flex-wrap items-end gap-2">
                    <div>
                        <label for="leads-geo-radius" class="ui-label">{{ __('messages.search_radius') }} (km)</label>
                        <input id="leads-geo-radius" wire:model.live="geoRadiusKm" type="number" min="1" max="200" step="0.5" data-leads-geo-radius
                               class="ui-control ui-control-sm w-28">
                    </div>

                    <button type="button" data-leads-geo-locate
                            class="mb-0.5 px-3 py-1.5 text-xs font-medium bg-amber-500/10 hover:bg-amber-500/20 text-amber-200 border border-amber-500/30 rounded-lg transition-colors">
                        {{ __('messages.use_my_location') }}
                    </button>

                    <button type="button" wire:click="resetGeoFilter"
                            class="ui-btn ui-btn-sm ui-btn-secondary mb-0.5">
                        {{ __('messages.reset') }}
                    </button>
                </div>
            </div>

            <p class="mt-2 text-xs text-gray-400">{{ __('messages.geo_map_hint') }}</p>

            <div class="mt-3" style="isolation: isolate; position: relative; z-index: 0;" wire:ignore>
                <div id="leads-geo-map" data-leads-geo-map
                     data-mapbox-token="{{ (string) config('services.mapbox.token') }}"
                     data-mapbox-style="{{ (string) config('services.mapbox.style', 'mapbox/streets-v12') }}"
                     data-center-lat="{{ (string) ($empresa->latitude ?? '') }}"
                     data-center-lng="{{ (string) ($empresa->longitude ?? '') }}"
                     class="h-56 rounded-xl overflow-hidden bg-gray-800"></div>
            </div>
        </div>
    </div>

    <label class="inline-flex min-h-11 items-center gap-2 text-sm text-gray-200">
        <input type="checkbox" wire:model.live="missingPhone" class="rounded">
        {{ __('Sem telefone válido') }}
    </label>

    {{-- Lista --}}
    <div class="ui-card overflow-hidden p-0">

        {{-- Celular e tablet: cards --}}
        <ul class="lg:hidden divide-y divide-gray-800">
            @forelse ($leads as $lead)
                @php
                    $blocked = $lead->isOptedOut() || in_array($lead->telefone_e164, $blockedPhones, true);
                    $waLink = $blocked ? null : \App\Support\Phone::waMeLink($lead->telefone, $empresa->country);
                @endphp
                <li wire:key="lead-card-{{ $lead->id }}" class="p-4 space-y-2">
                    <div class="flex items-start justify-between gap-3">
                        <button type="button" wire:click="$dispatch('open-lead-dossier', { id: {{ $lead->id }} })"
                                class="min-w-0 text-left text-sm font-medium text-white break-words rounded">
                            {{ $lead->nome }}
                        </button>
                        <x-lead-score :score="$lead->lead_score" class="shrink-0" />
                    </div>
                    <p class="text-xs text-gray-400">
                        {{ collect([$lead->municipio(), $lead->distancia_km ? number_format($lead->distancia_km, 1, ',', '') . ' km' : null])->filter()->join(' · ') }}
                    </p>
                    @unless ($lead->telefone_e164)
                        <span class="text-xs text-amber-300">{{ __('Sem telefone válido') }}</span>
                    @endunless
                    @if ($blocked)
                        <span class="block text-xs text-amber-300">{{ __('Pediu para não receber mensagens') }}</span>
                    @endif
                    <x-lead-company :lead="$lead" />
                    @include('livewire.leads.next-task')
                    <div class="flex flex-wrap items-center gap-2">
                        <x-lead-status :status="$lead->status" />
                        <x-contact-badge :status="$lead->enrichment_status" :confidence="$lead->contact_confidence" :origin="$lead->primaryContact?->origem" :confirmed="$lead->dono_confirmado_em !== null" />
                    </div>
                    <div class="flex flex-wrap gap-2 pt-1">
                        @if ($waLink)
                            <a href="{{ $waLink }}" target="_blank" rel="noopener noreferrer"
                               class="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs rounded-lg bg-[#25D366]/10 text-[#25D366] border border-[#25D366]/30">
                                <x-icons.whatsapp class="w-3.5 h-3.5" /> {{ __('messages.whatsapp') }}
                            </a>
                            <button type="button" wire:click="gerarAbordagem({{ $lead->id }})"
                                    class="ui-btn ui-btn-sm ui-btn-soft">
                                {{ __('messages.generate_outreach') }}
                            </button>
                        @endif
                        <button type="button" wire:click="$dispatch('open-lead-dossier', { id: {{ $lead->id }} })"
                                class="ui-btn ui-btn-sm ui-btn-secondary">
                            {{ __('messages.view_dossier') }}
                        </button>
                    </div>
                </li>
            @empty
                <li class="px-4 py-12 text-center text-sm text-gray-400">
                    {{ $hasFilters ? __('messages.no_lead_found') : __('messages.no_leads_yet_cta') }}
                </li>
            @endforelse
        </ul>

        {{-- Desktop: tabela --}}
        <div class="hidden lg:block overflow-x-auto"
             x-data="{ phone: true, locationVisible: true, pref: 'leads.columns.{{ auth()->id() }}.{{ $empresa->id }}',
                 init() {
                     try {
                         const saved = JSON.parse(localStorage.getItem(this.pref))
                         this.phone = saved?.phone !== false
                         this.locationVisible = saved?.locationVisible !== false
                     } catch {}
                 },
                 save() {
                     try { localStorage.setItem(this.pref, JSON.stringify({ phone: this.phone, locationVisible: this.locationVisible })) } catch {}
                 }
             }">
        <details class="px-4 py-2 text-sm text-gray-200">
            <summary class="cursor-pointer py-2">{{ __('Colunas visíveis') }}</summary>
            <div class="flex gap-5 py-2">
                <label><input type="checkbox" x-model="phone" @change="$nextTick(() => save())"> {{ __('messages.phone') }}</label>
                <label><input type="checkbox" x-model="locationVisible" @change="$nextTick(() => save())"> {{ __('messages.location') }}</label>
            </div>
        </details>
        <table class="ui-table ui-table-compact table-fixed min-w-[700px]">
            <colgroup>
                <col class="w-[31%]">
                <col class="w-[20%]" x-show="phone">
                <col class="w-[14%]" x-show="locationVisible">
                <col class="w-[17%]">
                <col class="w-[18%]">
            </colgroup>
            <thead>
                <tr>
                    <th scope="col">{{ __('messages.lead') }}</th>
                    <th x-show="phone" scope="col">{{ __('messages.phone') }}</th>
                    <th x-show="locationVisible" scope="col">{{ __('messages.location') }}</th>
                    <th scope="col">{{ __('messages.funnel_stage') }}</th>
                    <th scope="col">{{ __('messages.actions') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($leads as $lead)
                    @php
                        $blocked = $lead->isOptedOut() || in_array($lead->telefone_e164, $blockedPhones, true);
                        $waLink = $blocked ? null : \App\Support\Phone::waMeLink($lead->telefone, $empresa->country);
                        $website = $lead->website && preg_match('#^https?://#i', $lead->website) ? $lead->website : null;
                    @endphp
                    <tr wire:key="lead-row-{{ $lead->id }}" class="hover:bg-gray-800/30 transition-colors">
                        <td>
                            <div class="flex items-center gap-2.5 min-w-0">
                                <x-lead-score :score="$lead->lead_score" class="shrink-0" />
                                <div class="min-w-0">
                                    <button type="button" wire:click="$dispatch('open-lead-dossier', { id: {{ $lead->id }} })" title="{{ $lead->nome }}"
                                            class="block max-w-full text-left text-white font-medium text-sm truncate hover:text-emerald-200 rounded">
                                        {{ $lead->nome }}
                                    </button>
                                    @if ($lead->endereco)
                                        <p class="text-gray-400 text-xs truncate" title="{{ $lead->endereco }}">{{ $lead->endereco }}</p>
                                    @endif
                                    <x-lead-company :lead="$lead" />
                                    @include('livewire.leads.next-task')
                                </div>
                            </div>
                        </td>

                        <td x-show="phone">
                            <span class="text-gray-300 font-mono text-xs block truncate">{{ \App\Support\Phone::display($lead->telefone, $empresa->country) ?: __('Sem telefone válido') }}</span>
                            <x-contact-badge :status="$lead->enrichment_status" :confidence="$lead->contact_confidence" :origin="$lead->primaryContact?->origem" :confirmed="$lead->dono_confirmado_em !== null" />
                            @if ($blocked)
                                <span class="block text-xs text-amber-300">{{ __('Pediu para não receber mensagens') }}</span>
                            @endif
                            @if ($website)
                                <a href="{{ $website }}" target="_blank" rel="noopener noreferrer nofollow" title="{{ $website }}"
                                   class="block text-xs text-blue-300 hover:text-blue-200 mt-0.5 truncate max-w-full">{{ parse_url($website, PHP_URL_HOST) ?: $website }}</a>
                            @endif
                        </td>

                        <td x-show="locationVisible">
                            <p class="text-gray-300 text-xs truncate">{{ $lead->municipio() ?? '—' }}</p>
                            @if ($lead->distancia_km)
                                <p class="text-xs {{ $lead->is_nearby ? 'text-green-300' : 'text-gray-400' }}">{{ number_format($lead->distancia_km, 1, ',', '') }} km</p>
                            @endif
                        </td>

                        <td>
                            <label for="lead-status-{{ $lead->id }}" class="sr-only">{{ __('messages.funnel_stage_of', ['nome' => $lead->nome]) }}</label>
                            <select id="lead-status-{{ $lead->id }}" x-on:change="const v = $el.value; const ask = @js(['descartado' => __('messages.pipeline_confirm_descartado', ['nome' => $lead->nome]), 'convertido' => __('messages.pipeline_confirm_convertido', ['nome' => $lead->nome])]); ask[v] ? window.appConfirm({ message: ask[v], tone: 'danger' }).then((ok) => ok ? $wire.alterarStatus({{ $lead->id }}, v) : ($el.value = @js($lead->status ?? 'novo'))) : $wire.alterarStatus({{ $lead->id }}, v)"
                                    class="w-full min-w-[6.5rem] text-xs px-1.5 py-1 rounded-md border bg-transparent cursor-pointer {{ \App\Models\Lead::statusClasses($lead->status) }}">
                                @foreach (\App\Models\Lead::STATUSES as $val => $meta)
                                    <option value="{{ $val }}" @selected($lead->status === $val) class="bg-gray-900 text-gray-200">{{ \App\Models\Lead::statusLabel($val) }}</option>
                                @endforeach
                            </select>
                        </td>

                        <td>
                            <div class="flex items-center gap-1">
                                @if ($waLink)
                                    <a href="{{ $waLink }}" target="_blank" rel="noopener noreferrer"
                                       title="{{ __('messages.open_in_my_whatsapp') }}" aria-label="{{ __('messages.open_whatsapp_with', ['numero' => $lead->nome]) }}"
                                       class="inline-flex items-center justify-center w-8 h-8 bg-[#25D366]/10 hover:bg-[#25D366]/20 text-[#25D366] border border-[#25D366]/30 rounded-lg transition-colors">
                                        <x-icons.whatsapp class="w-3.5 h-3.5" />
                                    </a>

                                    <button type="button" wire:click="gerarAbordagem({{ $lead->id }})"
                                            wire:loading.attr="disabled" wire:target="gerarAbordagem({{ $lead->id }})"
                                            title="{{ __('messages.generate_outreach') }}" aria-label="{{ __('messages.generate_outreach_for', ['nome' => $lead->nome]) }}"
                                            class="inline-flex items-center justify-center w-8 h-8 bg-emerald-500/10 hover:bg-emerald-500/20 text-emerald-300 border border-emerald-500/30 rounded-lg transition-colors disabled:opacity-50">
                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                                    </button>
                                @endif

                                <button type="button" wire:click="$dispatch('open-lead-dossier', { id: {{ $lead->id }} })"
                                        title="{{ __('messages.view_dossier') }}" aria-label="{{ __('messages.view_dossier_of', ['nome' => $lead->nome]) }}"
                                        class="inline-flex items-center justify-center w-8 h-8 bg-gray-700 hover:bg-gray-600 text-gray-200 rounded-lg transition-colors">
                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
                                    </svg>
                                </button>

                                <button type="button" wire:click="deleteLead({{ $lead->id }})" wire:confirm="{{ __('messages.delete_lead_confirm', ['nome' => $lead->nome]) }}"
                                        title="{{ __('messages.delete') }}" aria-label="{{ __('messages.delete_lead', ['nome' => $lead->nome]) }}"
                                        class="inline-flex items-center justify-center w-8 h-8 bg-red-500/10 hover:bg-red-500/20 text-red-300 border border-red-500/30 rounded-lg transition-colors">
                                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/>
                                    </svg>
                                </button>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" :colspan="3 + Number(phone) + Number(locationVisible)"  class="ui-table-empty">
                            {{ $hasFilters ? __('messages.no_lead_found') : __('messages.no_leads_yet_cta') }}
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
        </div>

        @if ($leads->hasPages())
            <div class="px-4 py-4 border-t border-gray-800">
                {{ $leads->links() }}
            </div>
        @endif
    </div>

    {{-- Escolher canal --}}
    @teleport('body')
    <div x-data x-show="$wire.showSelectChannelModal" x-trap.noscroll="$wire.showSelectChannelModal" x-cloak class="fixed inset-0 flex items-center justify-center p-4" style="z-index: 9999;"
         role="dialog" aria-modal="true" aria-labelledby="select-channel-title" @keydown.escape.window="$wire.fecharSelectChannelModal()">
        <div class="absolute inset-0 bg-black/70 backdrop-blur-sm" wire:click="fecharSelectChannelModal" aria-hidden="true"></div>
        <div class="ui-card relative w-full max-w-md shadow-2xl overflow-hidden p-0">
            <div class="flex items-center justify-between px-6 py-4 border-b border-gray-800">
                <h3 id="select-channel-title" class="text-base font-semibold text-white flex items-center gap-2">
                    <x-icons.whatsapp class="w-5 h-5 text-emerald-400" />
                    {{ __('messages.choose_channel_title') }}
                </h3>
                <button type="button" wire:click="fecharSelectChannelModal" aria-label="{{ __('messages.close') }}"
                        class="w-8 h-8 flex items-center justify-center text-gray-400 hover:text-white hover:bg-gray-800 rounded-lg transition-colors">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>
            <fieldset class="px-6 py-5 space-y-3">
                <legend class="text-sm text-gray-300">{{ __('messages.choose_outreach_channel') }}</legend>
                <div class="space-y-2">
                    @foreach ($channels as $ch)
                        <label class="flex items-center gap-3 p-3 bg-gray-800 hover:bg-gray-700 border rounded-xl cursor-pointer transition-colors
                                      {{ $selectedChannelId === $ch['id'] ? 'border-emerald-500/60 bg-emerald-500/5' : 'border-gray-700' }}">
                            <input type="radio" wire:model.live="selectedChannelId" value="{{ $ch['id'] }}" class="w-4 h-4 accent-emerald-500">
                            <span>
                                <span class="block text-sm font-medium text-white">{{ $ch['nome'] }}</span>
                                <span class="block text-xs text-gray-400 font-mono">{{ $ch['numero'] }}</span>
                            </span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
            <div class="flex items-center justify-end gap-2 px-6 py-4 border-t border-gray-800">
                <button type="button" wire:click="fecharSelectChannelModal"
                        class="ui-btn ui-btn-secondary">
                    {{ __('messages.cancel') }}
                </button>
                <button type="button" wire:click="confirmarCanal"
                        class="ui-btn ui-btn-primary">
                    {{ __('messages.generate_outreach') }}
                </button>
            </div>
        </div>
    </div>
    @endteleport

    {{-- Adicionar lead --}}
    @teleport('body')
    <div x-data x-show="$wire.showAddModal" x-trap.noscroll="$wire.showAddModal" x-cloak class="fixed inset-0 flex items-center justify-center p-4" style="z-index: 9999;"
         role="dialog" aria-modal="true" aria-labelledby="add-lead-title" @keydown.escape.window="$wire.fecharAddModal()">
        <div class="absolute inset-0 bg-black/70 backdrop-blur-sm" wire:click="fecharAddModal" aria-hidden="true"></div>

        <div class="ui-card relative w-full max-w-lg shadow-2xl overflow-hidden p-0">
            <div class="flex items-center justify-between px-6 py-4 border-b border-gray-800">
                <h3 id="add-lead-title" class="text-base font-semibold text-white">{{ __('messages.add_lead') }}</h3>
                <button type="button" wire:click="fecharAddModal" aria-label="{{ __('messages.close') }}"
                        class="w-8 h-8 flex items-center justify-center text-gray-400 hover:text-white hover:bg-gray-800 rounded-lg transition-colors">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>

            <form wire:submit="salvarLead" class="px-6 py-5 space-y-4">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div class="sm:col-span-2">
                        <label for="add-nome" class="ui-label">{{ __('messages.name') }} <span class="text-red-400" aria-hidden="true">*</span></label>
                        <input id="add-nome" wire:model="addNome" type="text" required placeholder="{{ __('messages.add_lead_name_placeholder') }}"
                               class="ui-control" @error('addNome') aria-invalid="true" @enderror>
                        @error('addNome') <p id="add-nome-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label for="add-telefone" class="ui-label">{{ __('messages.phone') }} <span class="text-red-400" aria-hidden="true">*</span></label>
                        <input id="add-telefone" wire:model.live.blur="addTelefone" type="tel" required placeholder="{{ __('messages.add_lead_phone_placeholder') }}"
                               class="ui-control" @error('addTelefone') aria-invalid="true" @enderror>
                        @if ($international = \App\Support\Phone::normalize($addTelefone, $empresa->country ?: 'BR'))
                            <p class="ui-hint" aria-live="polite">{{ __('Formato internacional') }} · {{ $international }}</p>
                        @endif
                        @error('addTelefone') <p id="add-telefone-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        @if ($matchingLeadId)
                            <div class="mt-2 space-y-2 text-sm text-amber-200">
                                <p>{{ __('Número já cadastrado nesta empresa.') }}</p>
                                <button type="button" class="ui-btn ui-btn-secondary" x-on:click="$wire.fecharAddModal().then(() => $dispatch('open-lead-dossier', { id: {{ $matchingLeadId }} }))">{{ __('Abrir cadastro') }}</button>
                                <label class="flex gap-2"><input type="checkbox" wire:model="sharedPhone">{{ __('Outro contato usa o mesmo número') }}</label>
                            </div>
                        @endif
                    </div>

                    <div>
                        <label for="add-status" class="ui-label">{{ __('messages.funnel_stage') }}</label>
                        <select id="add-status" wire:model="addStatus"
                                class="ui-control">
                            @foreach (\App\Models\Lead::STATUSES as $val => $meta)
                                <option value="{{ $val }}">{{ \App\Models\Lead::statusLabel($val) }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div>
                        <label for="add-cidade" class="ui-label">{{ __('messages.city') }}</label>
                        <input id="add-cidade" wire:model="addCidade" type="text"
                               class="ui-control">
                    </div>

                    <div>
                        <label for="add-endereco" class="ui-label">{{ __('messages.address') }}</label>
                        <input id="add-endereco" wire:model="addEndereco" type="text"
                               class="ui-control">
                    </div>

                    <div class="sm:col-span-2">
                        <label for="add-website" class="ui-label">{{ __('messages.website') }}</label>
                        <input id="add-website" wire:model="addWebsite" type="url" placeholder="https://"
                               class="ui-control" @error('addWebsite') aria-invalid="true" @enderror>
                        @error('addWebsite') <p id="add-website-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" wire:click="fecharAddModal"
                            class="ui-btn ui-btn-secondary">
                        {{ __('messages.cancel') }}
                    </button>
                    <button type="submit"
                            class="ui-btn ui-btn-primary">
                        {{ __('messages.save_lead') }}
                    </button>
                </div>
            </form>
        </div>
    </div>
    @endteleport
</div>
