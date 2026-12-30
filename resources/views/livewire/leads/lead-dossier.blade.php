<div>
@if ($lead)
    @php
        $ai = $lead->ai_insights ?? [];
        $dossie = $lead->dossie ?? [];
        $country = $empresa->country ?? 'BR';
        $blocked = $lead->isOptedOut() || in_array($lead->telefone_e164, $blockedPhones, true);
        $waLink = $blocked ? null : \App\Support\Phone::waMeLink($lead->telefone, $country);
        $mapsLink = (isset($dossie['google_maps']) && str_starts_with($dossie['google_maps'], 'https://') ? $dossie['google_maps'] : null)
            ?? (($lead->latitude && $lead->longitude) ? 'https://www.google.com/maps?q=' . $lead->latitude . ',' . $lead->longitude : null);
        $anos = $lead->data_abertura ? (int) $lead->data_abertura->diffInYears(now()) : null;
        $reviews = array_slice($dossie['reviews'] ?? [], 0, 3);
        // Links typed by users or read from the web: only http(s) becomes a link.
        $httpUrl = fn (?string $url) => $url && preg_match('#^https?://#i', $url) ? $url : null;
        $website = $httpUrl($lead->website);
        $decisorFonte = $httpUrl($dossie['decisor_fonte'] ?? null);
    @endphp

    <div class="fixed inset-0 z-40 flex justify-end"
         role="dialog" aria-modal="true" aria-labelledby="dossier-title"
         x-data x-trap.noscroll="true" @keydown.escape.window="$wire.fechar()"
         @if ($busy) wire:poll.3s @endif>

        <div class="absolute inset-0 bg-black/60" wire:click="fechar" aria-hidden="true"></div>

        <aside class="relative flex flex-col w-full sm:max-w-lg h-full bg-gray-900 border-l border-gray-800 shadow-2xl">

            {{-- Cabeçalho --}}
            <header class="flex items-start gap-3 px-5 py-4 border-b border-gray-800">
                <div class="w-10 h-10 rounded-full bg-linear-to-br from-emerald-500 to-teal-600 flex items-center justify-center text-sm font-bold text-white shrink-0" aria-hidden="true">
                    {{ mb_strtoupper(mb_substr($lead->nome, 0, 1)) }}
                </div>
                <div class="min-w-0 flex-1">
                    <h2 id="dossier-title" class="text-base font-semibold text-white break-words">{{ $lead->nome }}</h2>
                    <p class="text-xs text-gray-400 break-words">
                        {{ collect([$dossie['segmento'] ?? null, $lead->endereco ?: $lead->cidade])->filter()->join(' · ') }}
                    </p>
                </div>
                <button type="button" wire:click="fechar" aria-label="{{ __('messages.close') }}"
                        class="w-9 h-9 flex items-center justify-center text-gray-400 hover:text-white hover:bg-gray-800 rounded-lg transition-colors">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                    </svg>
                </button>
            </header>

            <div class="flex-1 overflow-y-auto px-5 py-4 space-y-4">

                {{-- Status --}}
                <div class="flex flex-wrap items-center gap-3">
                    <label for="dossier-status" class="text-xs text-gray-400">{{ __('messages.funnel_stage') }}</label>
                    <select id="dossier-status" x-on:change="const v = $el.value; const ask = @js(['descartado' => __('messages.pipeline_confirm_descartado', ['nome' => $lead->nome]), 'convertido' => __('messages.pipeline_confirm_convertido', ['nome' => $lead->nome])]); ask[v] ? window.appConfirm({ message: ask[v], tone: 'danger' }).then((ok) => ok ? $wire.alterarStatus(v) : ($el.value = @js($lead->status ?? 'novo'))) : $wire.alterarStatus(v)"
                            class="text-sm px-2.5 py-1.5 rounded-lg border bg-gray-900    {{ \App\Models\Lead::statusClasses($lead->status) }}">
                        @foreach (\App\Models\Lead::STATUSES as $value => $meta)
                            <option value="{{ $value }}" @selected($lead->status === $value) class="bg-gray-900 text-gray-200">{{ \App\Models\Lead::statusLabel($value) }}</option>
                        @endforeach
                    </select>
                    @if ($lead->isOptedOut())
                        <span class="ui-badge ui-badge-red">{{ __('messages.opted_out_badge') }}</span>
                    @endif
                </div>
                @if ($lead->reuniao_quando)
                    <p class="text-sm text-violet-300 break-words">{{ __('messages.meeting_agreed', ['quando' => $lead->reuniao_quando]) }}</p>
                @endif

                <x-score-breakdown :lead="$lead->toArray()" />

                @php
                    $quality = app(\App\Services\Prospecting\LeadQuality::class)->summary($lead, manual: true);
                    $nextAction = app(\App\Services\Prospecting\OpportunityFollowUp::class)->next($lead);
                    $hasPermission = app(\App\Services\Prospecting\ContactPermissionService::class)->allows($empresa->id, $lead->telefone_e164);
                @endphp
                <section class="bg-gray-800/60 rounded-xl p-4 space-y-3" aria-labelledby="dossier-quality">
                    <h3 id="dossier-quality" class="text-sm font-semibold text-white">{{ __('prospecting.quality') }}</h3>
                    <dl class="text-sm text-gray-300 space-y-1">
                        <div><dt class="inline">{{ __('prospecting.fit') }}:</dt> <dd class="inline">{{ $quality['fit'] ?? '—' }}</dd></div>
                        <div><dt class="inline">{{ __('prospecting.contact') }}:</dt> <dd class="inline">{{ $quality['contact_confidence'] ?? '—' }}</dd></div>
                        <div><dt class="inline">{{ __('prospecting.interest') }}:</dt> <dd class="inline">{{ __('prospecting.'.$quality['interest']) }}</dd></div>
                        <div><dt class="inline">{{ __('prospecting.next_action') }}:</dt> <dd class="inline">{{ __('prospecting.action_'.$nextAction['kind']) }}</dd></div>
                        @if ($lead->jornada_estado)
                            <div><dt class="inline">{{ __('autonomy.journey') }}:</dt> <dd class="inline">{{ __('autonomy.journey_'.$lead->jornada_estado) }}@if ($lead->jornada_desde) <span class="text-gray-400">· {{ __('autonomy.journey_since', ['data' => $lead->jornada_desde->setTimezone($empresa->timezone ?: config('app.timezone'))->format('d/m H:i')]) }}</span>@endif</dd></div>
                        @endif
                    </dl>
                    @if ($quality['reason'])
                        <p class="text-xs text-yellow-300">{{ __(\App\Services\Prospecting\OutreachException::messageKeyFor($quality['reason'])) }}</p>
                    @endif
                    @if ($quality['interest'] !== 'confirmed')
                        <form wire:submit="registrarInteresse" class="space-y-2">
                            <label for="interest-evidence" class="ui-label">{{ __('prospecting.interest_evidence') }}</label>
                            <textarea id="interest-evidence" wire:model="interestEvidence" maxlength="2000" required class="ui-control" @error('interestEvidence') aria-invalid="true" aria-describedby="interest-evidence-error" @enderror></textarea>
                            @error('interestEvidence') <p id="interest-evidence-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                            <button type="submit" class="text-sm text-emerald-300 underline" wire:loading.attr="disabled">{{ __('prospecting.register_interest') }}</button>
                        </form>
                    @endif
                </section>

                @php $permissions = app(\App\Services\Prospecting\ContactPermissionService::class)->summary($empresa->id, $lead->telefone_e164); @endphp
                <details class="bg-gray-800/60 rounded-xl p-4 space-y-3">
                    <summary class="cursor-pointer text-sm font-semibold text-white">{{ __('prospecting.permission_title') }}</summary>
                    <p class="text-xs text-gray-400">{{ __('prospecting.permission_help') }}</p>
                    <dl class="text-xs text-gray-300 space-y-1" aria-label="{{ __('autonomy.permission_by_purpose') }}">
                        @foreach (\App\Models\ContactPermission::PURPOSES as $purpose)
                            @php $permission = $permissions[$purpose] ?? null; @endphp
                            <div>
                                <dt class="inline font-medium">{{ __('autonomy.purpose_'.$purpose) }}:</dt>
                                <dd class="inline">
                                    @if (!$permission && $purpose === \App\Models\ContactPermission::PURPOSE_PROSPECTING
                                        && app(\App\Services\Prospecting\ContactPermissionService::class)->legitimateInterest($empresa->id, $lead->telefone_e164))
                                        <span class="text-emerald-300">{{ __('autonomy.permission_legit_interest') }}</span>
                                    @elseif (!$permission)
                                        {{ __('autonomy.permission_none') }}
                                    @elseif ($permission->isActive())
                                        <span class="text-emerald-300">{{ __('autonomy.permission_granted') }}</span>
                                        · {{ __('autonomy.source_'.$permission->source) }} · {{ __('autonomy.base_'.($permission->base_legal ?? 'consentimento')) }} · {{ $permission->granted_at?->format('d/m/Y') }}
                                        @if ($permission->versao_texto) · {{ __('autonomy.text_version', ['versao' => $permission->versao_texto]) }} @endif
                                    @else
                                        <span class="text-red-300">{{ __('autonomy.permission_revoked_on', ['data' => $permission->revoked_at?->format('d/m/Y') ?? '—']) }}</span>
                                    @endif
                                </dd>
                            </div>
                        @endforeach
                    </dl>
                    @if ($hasPermission)
                        <button type="button" wire:click="revogarPermissao" wire:confirm="{{ __('prospecting.permission_revoke') }}?" class="text-sm text-red-300 underline">{{ __('prospecting.permission_revoke') }}</button>
                    @else
                        <form wire:submit="registrarPermissao" class="space-y-2">
                            <label for="permission-source" class="ui-label">{{ __('prospecting.permission_source') }}</label>
                            <select id="permission-source" wire:model.live="permissionSource" class="ui-control">
                                @foreach (\App\Models\ContactPermission::MANUAL_SOURCES as $source)
                                    <option value="{{ $source }}">{{ __('autonomy.source_'.$source) }}</option>
                                @endforeach
                            </select>
                            <fieldset class="space-y-1">
                                <legend class="ui-label">{{ __('autonomy.permission_purposes') }}</legend>
                                @foreach (\App\Models\ContactPermission::COMMERCIAL_PURPOSES as $purpose)
                                    <label class="flex items-center gap-2 text-sm text-gray-300">
                                        <input type="checkbox" wire:model="permissionPurposes" value="{{ $purpose }}">
                                        {{ __('autonomy.purpose_'.$purpose) }}
                                    </label>
                                @endforeach
                            </fieldset>
                            <label for="permission-evidence" class="ui-label">{{ __('prospecting.permission_evidence') }}</label>
                            <textarea id="permission-evidence" wire:model="permissionEvidence" maxlength="2000" required class="ui-control" @error('permissionEvidence') aria-invalid="true" aria-describedby="permission-evidence-error" @enderror></textarea>
                            @error('permissionEvidence') <p id="permission-evidence-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                            @if (in_array($permissionSource, \App\Models\ContactPermission::SOURCES_WITH_TEXT, true))
                                <label for="permission-text" class="ui-label">{{ __('autonomy.permission_text') }}</label>
                                <textarea id="permission-text" wire:model="permissionText" maxlength="4000" required class="ui-control"></textarea>
                                <label for="permission-version" class="ui-label">{{ __('autonomy.permission_text_version') }}</label>
                                <input id="permission-version" type="text" wire:model="permissionTextVersion" maxlength="30" required class="ui-control">
                            @endif
                            <button type="submit" class="text-sm text-emerald-300 underline" wire:loading.attr="disabled">{{ __('prospecting.permission_save') }}</button>
                        </form>
                    @endif
                </details>

                @if (!empty($dossie['enrichment']['steps']))
                    <details class="bg-gray-800/60 rounded-xl p-4 space-y-3">
                        <summary class="cursor-pointer text-sm font-semibold text-white">{{ __('prospecting.enrichment_diagnostics') }}</summary>
                        @foreach ($dossie['enrichment']['steps'] as $step => $result)
                            <p class="text-xs text-gray-300">
                                {{ __('prospecting.step_' . $step) }}:
                                {{ __('prospecting.step_status_' . $result['status']) }}
                                @if (!empty($result['reason'])) · {{ __('prospecting.step_reason_' . $result['reason']) }} @endif
                                @if (!empty($result['checked_at'])) · {{ $result['checked_at'] }} @endif
                            </p>
                        @endforeach
                    </details>
                @endif

                {{-- Empresa (CNPJ) --}}
                <section aria-labelledby="dossier-empresa" class="bg-gray-800/60 rounded-xl p-4 space-y-3">
                    <h3 id="dossier-empresa" class="text-xs font-semibold text-gray-300">{{ __('messages.company_registry') }}</h3>

                    @if ($lead->cnpj)
                        <div>
                            <p class="text-sm text-white break-words">{{ $lead->razao_social ?? __('messages.company_loading') }}</p>
                            <p class="text-xs text-gray-400">
                                CNPJ <span class="font-mono">{{ \App\Support\Cnpj::format($lead->cnpj) }}</span>
                                @if ($lead->is_mei) · MEI @elseif ($lead->porte) · {{ $lead->porte }} @endif
                            </p>
                            @if (!empty($dossie['capital_social']) || !empty($dossie['filiais']))
                                <p class="text-xs text-gray-400">
                                    {{ collect([
                                        empty($dossie['capital_social']) ? null : __('messages.company_capital', ['valor' => 'R$ ' . number_format($dossie['capital_social'], 2, ',', '.')]),
                                        empty($dossie['filiais']) ? null : __('messages.company_branches', ['count' => $dossie['filiais']]),
                                    ])->filter()->join(' · ') }}
                                </p>
                            @endif
                            @if ($lead->cnpj_match_metodo)
                                <p class="text-xs text-gray-400">{{ __('messages.cnpj_found_by_' . $lead->cnpj_match_metodo) }}</p>
                            @endif
                            @if (isset($dossie['contato_receita_ignorado']))
                                <p class="text-xs text-amber-300 mt-1">{{ __('messages.registry_contact_ignored_' . $dossie['contato_receita_ignorado']) }}</p>
                            @endif
                        </div>

                        @if ($socios->isNotEmpty())
                            <div>
                                <p class="text-xs text-gray-400">{{ __('messages.partners') }}</p>
                                <ul class="mt-1 space-y-0.5">
                                    @foreach ($socios as $socio)
                                        <li class="text-sm text-gray-200 break-words">
                                            {{ $socio->nome }}@if ($socio->qualificacao) <span class="text-gray-400">· {{ $socio->qualificacao }}</span>@endif
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    @elseif ($lead->cnpj_match_status === 'ambiguo')
                        <p class="text-sm text-amber-200">{{ __('messages.cnpj_ambiguous') }}</p>
                        <ul class="space-y-2">
                            @foreach ($lead->cnpj_candidatos ?? [] as $candidato)
                                <li class="flex items-start justify-between gap-3 rounded-lg border border-gray-700 p-3">
                                    <div class="min-w-0 text-sm">
                                        <p class="text-white break-words">{{ $candidato['nome_fantasia'] ?: $candidato['razao_social'] }}</p>
                                        @if ($candidato['nome_fantasia'] && $candidato['razao_social'])
                                            <p class="text-xs text-gray-400 break-words">{{ $candidato['razao_social'] }}</p>
                                        @endif
                                        <p class="text-xs text-gray-400 break-words">
                                            {{ collect([$candidato['endereco'], \Illuminate\Support\Str::title($candidato['municipio'] ?? '')])->filter()->join(' · ') }}
                                        </p>
                                        <p class="text-xs text-gray-400">
                                            CNPJ <span class="font-mono">{{ \App\Support\Cnpj::format($candidato['cnpj']) }}</span>
                                            · {{ __('messages.cnpj_match_points', ['pontos' => $candidato['score']]) }}
                                            @if (!empty($candidato['evidencias']))
                                                · {{ collect($candidato['evidencias'])->map(fn ($e) => __('messages.cnpj_evidence_' . $e))->join(', ') }}
                                            @endif
                                        </p>
                                    </div>
                                    <button type="button" wire:click="escolherEmpresa(@js($candidato['cnpj']))" wire:loading.attr="disabled"
                                            class="ui-btn ui-btn-sm ui-btn-primary shrink-0">
                                        {{ __('messages.choose_this_company') }}
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                        <button type="button" wire:click="nenhumaEmpresa" wire:loading.attr="disabled"
                                class="text-xs text-gray-400 hover:text-gray-200 underline rounded">
                            {{ __('messages.none_of_these_companies') }}
                        </button>
                    @else
                        <p class="text-sm text-gray-400">
                            {{ $lead->cnpj_match_status === 'nao_encontrado' ? __('messages.cnpj_not_found') : __('messages.cnpj_not_searched') }}
                        </p>
                    @endif
                </section>

                {{-- Decisor --}}
                <section aria-labelledby="dossier-decisor" class="bg-gray-800/60 rounded-xl p-4">
                    <h3 id="dossier-decisor" class="text-xs font-semibold text-gray-300">{{ __('messages.decision_maker') }}</h3>
                    @if ($lead->decisor_nome)
                        <p class="mt-1 text-sm text-white">
                            {{ $lead->decisor_nome }}
                            @if ($lead->decisor_cargo) <span class="text-gray-400">· {{ $lead->decisor_cargo }}</span> @endif
                        </p>
                        @if ($lead->dono_confirmado_em)
                            <p class="text-xs text-emerald-300 mt-0.5">{{ __('messages.owner_confirmed_hint') }}</p>
                        @endif
                        <p class="text-xs text-gray-400 mt-0.5">
                            @if (isset($dossie['decisor_fonte']))
                                {{ __('messages.decision_maker_source_web') }}
                                @if ($decisorFonte)
                                    <a href="{{ $decisorFonte }}" target="_blank" rel="noopener noreferrer nofollow" class="text-blue-300 hover:text-blue-200 underline break-all">{{ parse_url($decisorFonte, PHP_URL_HOST) }}</a>
                                @endif
                            @else
                                {{ __('messages.decision_maker_source_registry') }}
                            @endif
                        </p>
                    @else
                        <p class="mt-1 text-sm text-gray-400">{{ __('messages.decision_maker_unknown') }}</p>
                    @endif
                </section>

                @if (!empty($dossie['outras_empresas']) || !empty($dossie['homonimos_ignorados']))
                    <section aria-labelledby="dossier-outras" class="bg-gray-800/60 rounded-xl p-4 space-y-2">
                        <h3 id="dossier-outras" class="text-xs font-semibold text-gray-300">{{ __('messages.owner_companies') }}</h3>
                        @if (!empty($dossie['outras_empresas']))
                            <p class="text-xs text-gray-400">{{ __('messages.owner_companies_hint') }}</p>
                            <ul class="space-y-2">
                                @foreach ($dossie['outras_empresas'] as $outra)
                                    <li class="rounded-lg border border-gray-700 p-3 text-sm">
                                        <p class="text-white break-words">{{ $outra['nome'] }}@if ($outra['mei']) <span class="text-gray-400">· MEI</span>@endif</p>
                                        <p class="text-xs text-gray-400 break-words">{{ $outra['pessoa'] }} · {{ \Illuminate\Support\Str::title($outra['municipio']) }}/{{ $outra['uf'] }}</p>
                                        <p class="text-xs text-gray-400">CNPJ <span class="font-mono">{{ \App\Support\Cnpj::format($outra['cnpj']) }}</span></p>
                                        <p class="text-xs {{ $outra['confianca'] === 'confirmada' ? 'text-emerald-300' : 'text-amber-300' }}">
                                            {{ __('messages.owner_company_' . $outra['confianca'], ['evidencias' => collect($outra['evidencias'])->map(fn ($e) => __('messages.owner_evidence_' . $e))->join(', ')]) }}
                                        </p>
                                        @if ($outra['telefones'])
                                            <p class="text-xs text-gray-300 font-mono">{{ collect($outra['telefones'])->map(fn ($t) => \App\Support\Phone::display($t, $country))->join(' · ') }}</p>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                        @if (!empty($dossie['homonimos_ignorados']))
                            <p class="text-xs text-gray-400">{{ __('messages.owner_namesakes', ['count' => $dossie['homonimos_ignorados']]) }}</p>
                        @endif
                    </section>
                @endif

                @if ($mesmoDono->isNotEmpty())
                    <section aria-labelledby="dossier-mesmo-dono" class="bg-amber-950/40 border border-amber-800 rounded-xl p-4 space-y-2">
                        <h3 id="dossier-mesmo-dono" class="text-xs font-semibold text-amber-200">{{ __('messages.same_owner_leads') }}</h3>
                        <p class="text-xs text-amber-200">{{ __('messages.same_owner_warning') }}</p>
                        <ul class="space-y-1">
                            @foreach ($mesmoDono as $outroLead)
                                <li class="text-sm">
                                    <button type="button" wire:click="abrir({{ $outroLead->id }})" class="text-gray-100 underline break-words text-left">{{ $outroLead->nome }}</button>
                                    <span class="text-xs text-gray-400">· {{ __('messages.status_' . ($outroLead->status ?? 'novo')) }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif

                {{-- Contatos --}}
                <section aria-labelledby="dossier-contatos" class="bg-gray-800/60 rounded-xl p-4 space-y-3">
                    <div class="flex items-center justify-between gap-2">
                        <h3 id="dossier-contatos" class="text-xs font-semibold text-gray-300">{{ __('messages.contacts_found') }}</h3>
                        @unless (\App\Services\Enrichment\LeadEnrichmentService::isClosed($lead))
                            <button type="button" wire:click="buscarContatos"
                                    @disabled(in_array($lead->enrichment_status, ['pending', 'running'], true))
                                    class="text-xs text-emerald-300 hover:text-emerald-200 disabled:opacity-50 disabled:cursor-not-allowed rounded">
                                {{ $lead->enriched_at ? __('messages.find_contacts_again') : __('messages.find_contacts') }}
                            </button>
                        @endunless
                    </div>

                    <x-contact-badge :status="$lead->enrichment_status" :confidence="$lead->contact_confidence" :origin="$contatos->firstWhere('is_primary', true)?->origem" :confirmed="$lead->dono_confirmado_em !== null" />
                    @if ($lead->estrategia)
                        <p class="text-xs text-gray-300">{{ __('messages.strategy_' . $lead->estrategia) }}</p>
                    @endif

                    <ul class="space-y-3">
                        @forelse ($contatos as $contato)
                            @php
                                $isPhone = $contato->isPhone();
                                $shown = $isPhone ? \App\Support\Phone::display($contato->valor_e164 ?? $contato->valor, $country) : $contato->valor;
                                $waContact = !$blocked && $isPhone && !in_array($contato->valor_e164, $blockedPhones, true)
                                    && ($contato->tipo === 'whatsapp' || in_array($contato->line_type, ['mobile', 'fixed_or_mobile'], true))
                                    ? \App\Support\Phone::waMeLink($contato->valor_e164 ?? $contato->valor, $country) : null;
                            @endphp
                            <li class="flex items-start justify-between gap-3 text-sm">
                                <div class="min-w-0">
                                    <p class="text-gray-100 break-words">
                                        <span class="text-gray-400">{{ __('messages.contact_type_' . $contato->tipo) }}:</span>
                                        <span class="font-mono">{{ $shown }}</span>
                                        @if ($contato->is_primary) <span class="text-xs text-emerald-300">· {{ __('messages.primary_contact') }}</span> @endif
                                        @if ($contato->dono_confirmado_em)
                                            <span class="text-xs text-emerald-300" title="{{ __('messages.owner_confirmed_hint') }}">· {{ __('messages.owner_confirmed') }}</span>
                                        @elseif ($contato->provavel_decisor)
                                            <span class="text-xs text-violet-300">· {{ __('messages.probable_decision_maker') }}</span>
                                        @endif
                                    </p>
                                    <p class="text-xs text-gray-400 break-words">
                                        {{ __('messages.contact_origin_label', ['origem' => __('messages.contact_origin_' . $contato->origem)]) }}@if ($contato->evidencia) — {{ $contato->evidencia }}@endif
                                    </p>
                                    @if ($isPhone && $contato->tem_whatsapp !== null)
                                        <p class="text-xs {{ $contato->tem_whatsapp ? 'text-emerald-300' : 'text-amber-300' }} break-words">
                                            {{ $contato->tem_whatsapp ? __('messages.whatsapp_checked') : __('messages.whatsapp_checked_none') }}@if ($contato->business_name) · {{ __('messages.whatsapp_business_profile', ['nome' => $contato->business_name]) }}@endif
                                        </p>
                                    @endif
                                </div>
                                <div class="flex items-center gap-2 shrink-0">
                                    @if ($isPhone)
                                        <span class="text-xs tabular-nums text-gray-300" title="{{ __('messages.whatsapp_confidence_hint') }}">
                                            {{ $contato->confianca }}<span class="sr-only"> {{ __('messages.of_100') }}</span>
                                        </span>
                                    @endif
                                    @if ($waContact)
                                        <a href="{{ $waContact }}" target="_blank" rel="noopener noreferrer"
                                           aria-label="{{ __('messages.open_whatsapp_with', ['numero' => $shown]) }}"
                                           class="inline-flex items-center justify-center w-8 h-8 rounded-lg bg-[#25D366]/10 hover:bg-[#25D366]/20 text-[#25D366] border border-[#25D366]/30">
                                            <x-icons.whatsapp class="w-4 h-4" />
                                        </a>
                                    @elseif ($isPhone)
                                        <a href="tel:{{ $contato->valor_e164 ?? $contato->valor }}"
                                           class="ui-btn ui-btn-sm ui-btn-secondary">
                                            {{ __('messages.call') }}
                                        </a>
                                    @elseif ($contato->tipo === 'email')
                                        <a href="mailto:{{ $contato->valor }}" class="text-xs text-blue-300 hover:text-blue-200 underline">{{ __('messages.send_email') }}</a>
                                    @endif
                                </div>
                            </li>
                        @empty
                            <li class="text-sm text-gray-400">{{ __('messages.no_contacts_yet') }}</li>
                        @endforelse
                    </ul>
                </section>

                {{-- Sinais --}}
                @php
                    $sinais = array_values(array_filter([
                        !empty($ai['rating']) ? __('messages.signal_rating', ['nota' => number_format((float) $ai['rating'], 1, ',', ''), 'total' => (int) ($ai['user_ratings_total'] ?? 0)]) : null,
                        empty($lead->website) ? __('messages.signal_no_site') : null,
                        $lead->porte ? __('messages.signal_size', ['porte' => $lead->porte]) : null,
                        $anos !== null ? trans_choice('messages.signal_years', $anos, ['anos' => $anos]) : null,
                        $lead->distancia_km !== null ? __('messages.signal_distance', ['km' => number_format((float) $lead->distancia_km, 1, ',', '')]) : null,
                    ]));
                @endphp
                <section aria-labelledby="dossier-sinais" class="bg-gray-800/60 rounded-xl p-4 space-y-2">
                    <h3 id="dossier-sinais" class="text-xs font-semibold text-gray-300">{{ __('messages.signals') }}</h3>
                    @if ($sinais)
                        <ul class="flex flex-wrap gap-1.5">
                            @foreach ($sinais as $sinal)
                                <li class="text-xs px-2 py-0.5 rounded-full bg-gray-900 border border-gray-700 text-gray-200">{{ $sinal }}</li>
                            @endforeach
                        </ul>
                    @endif
                    @if (!empty($dossie['resumo']) || !empty($dossie['sobre']))
                        <p class="text-sm text-gray-300">{{ \Illuminate\Support\Str::limit($dossie['resumo'] ?? $dossie['sobre'], 280) }}</p>
                    @endif
                    @if ($reviews)
                        <details class="text-sm">
                            <summary class="cursor-pointer select-none text-xs text-gray-300 rounded">
                                {{ trans_choice('messages.signal_reviews', count($reviews), ['count' => count($reviews)]) }}
                            </summary>
                            <ul class="mt-2 space-y-2">
                                @foreach ($reviews as $review)
                                    <li class="text-gray-300 border-l-2 border-gray-700 pl-3">
                                        @if (!empty($review['nota'])) <span class="text-yellow-300">★ {{ $review['nota'] }}</span> @endif
                                        {{ \Illuminate\Support\Str::limit($review['texto'], 220) }}
                                        @if (!empty($review['quando'])) <span class="text-xs text-gray-400">· {{ $review['quando'] }}</span> @endif
                                    </li>
                                @endforeach
                            </ul>
                        </details>
                    @endif
                    @if (!$sinais && empty($dossie['resumo']) && empty($dossie['sobre']) && !$reviews)
                        <p class="text-sm text-gray-400">{{ __('messages.signals_empty') }}</p>
                    @endif
                </section>

                {{-- Mensagens sugeridas --}}
                <section aria-labelledby="dossier-mensagens" class="bg-gray-800/60 rounded-xl p-4 space-y-3">
                    <h3 id="dossier-mensagens" class="text-xs font-semibold text-gray-300">{{ __('messages.suggested_messages') }}</h3>

                    @if ($draft?->status === 'generating')
                        <p class="flex items-center gap-2 text-sm text-gray-300">
                            <svg class="w-4 h-4 animate-spin text-emerald-400" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/>
                            </svg>
                            {{ __('messages.outreach_generating', ['nome' => $lead->nome]) }}
                        </p>
                    @elseif ($draft?->status === 'approved')
                        <p class="text-sm text-gray-300">{{ __('messages.outreach_scheduled', ['when' => $draft->scheduled_for?->setTimezone($empresa->timezone ?: config('app.timezone'))->format('d/m H:i')]) }}</p>
                        <p class="text-sm text-gray-100 whitespace-pre-line">{{ $draft->texto_final }}</p>
                    @elseif ($draft)
                        @if (!$draft->isFollowUp() && count($draft->variantes ?? []) > 1)
                            <div class="flex flex-wrap gap-1.5" role="group" aria-label="{{ __('messages.outreach_angles') }}">
                                @foreach ($draft->variantes as $variante)
                                    @php $chosen = $draft->variante_escolhida === $variante['angulo']; @endphp
                                    <button type="button" wire:click="escolherVariante(@js($variante['angulo']))" aria-pressed="{{ $chosen ? 'true' : 'false' }}"
                                            class="px-2.5 py-1 text-xs rounded-lg border transition-colors
                                                   {{ $chosen ? 'bg-emerald-600/20 border-emerald-500 text-emerald-200' : 'bg-gray-900 border-gray-700 text-gray-300 hover:bg-gray-700' }}">
                                        {{ __('messages.outreach_angle_' . $variante['angulo']) }}
                                    </button>
                                @endforeach
                            </div>
                        @endif
                        <p class="text-sm text-gray-100 whitespace-pre-line">{{ $draft->texto_final }}</p>
                        @if ($draft->dor_hipotese)
                            <p class="text-xs text-gray-400"><span class="text-gray-300">{{ __('messages.outreach_pain_hypothesis') }}:</span> {{ $draft->dor_hipotese }}</p>
                        @endif
                        <a href="{{ route('prospeccao.index', ['passo' => 'abordagens']) }}"
                           class="inline-flex text-xs text-emerald-300 hover:text-emerald-200 underline rounded">
                            {{ __('messages.edit_and_send_in_queue') }}
                        </a>
                    @else
                        <p class="text-sm text-gray-400">{{ __('messages.suggested_messages_empty') }}</p>
                        <button type="button" wire:click="gerarAbordagem" wire:loading.attr="disabled" wire:target="gerarAbordagem"
                                class="ui-btn ui-btn-sm ui-btn-primary">
                            {{ __('messages.generate_outreach') }}
                        </button>
                    @endif
                </section>

                {{-- Campos personalizados do tenant --}}
                @if ($customFieldDefs->isNotEmpty())
                    <section aria-labelledby="dossier-custom-fields" class="bg-gray-800/60 rounded-xl p-4 space-y-3">
                        <h3 id="dossier-custom-fields" class="text-xs font-semibold text-gray-300">{{ __('Campos Personalizados') }}</h3>
                        <form wire:submit="saveCustomFields" class="space-y-2.5">
                            @foreach ($customFieldDefs as $cf)
                                <div wire:key="dossier-cf-{{ $cf->id }}">
                                    @if ($cf->field_type === 'boolean')
                                        <label class="inline-flex items-center gap-2 text-xs text-gray-200">
                                            <input type="checkbox" wire:model="customFieldValues.{{ $cf->key }}">
                                            {{ $cf->label }}
                                        </label>
                                    @elseif ($cf->field_type === 'enum')
                                        <label for="dossier-cf-{{ $cf->key }}" class="block text-xs text-gray-400 mb-1">{{ $cf->label }}</label>
                                        <select id="dossier-cf-{{ $cf->key }}" wire:model="customFieldValues.{{ $cf->key }}" class="ui-control ui-control-sm">
                                            <option value="">{{ __('Selecione...') }}</option>
                                            @foreach ((array) $cf->options as $opt)
                                                <option value="{{ $opt }}">{{ $opt }}</option>
                                            @endforeach
                                        </select>
                                    @else
                                        <label for="dossier-cf-{{ $cf->key }}" class="block text-xs text-gray-400 mb-1">{{ $cf->label }}</label>
                                        <input id="dossier-cf-{{ $cf->key }}"
                                               type="{{ $cf->field_type === 'date' ? 'date' : (in_array($cf->field_type, ['integer', 'number'], true) ? 'number' : 'text') }}"
                                               @if ($cf->field_type === 'number') step="any" @endif
                                               wire:model="customFieldValues.{{ $cf->key }}"
                                               class="w-full px-3 py-1.5 bg-gray-900 border border-gray-700 rounded-lg text-xs text-gray-200">
                                    @endif
                                </div>
                            @endforeach
                            @error('customFieldValues') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                            <button type="submit" wire:loading.attr="disabled" class="ui-btn ui-btn-sm ui-btn-primary">
                                {{ __('Salvar campos') }}
                            </button>
                        </form>
                    </section>
                @endif

                {{-- Linha do tempo --}}
                <section aria-labelledby="dossier-timeline" class="bg-gray-800/60 rounded-xl p-4">
                    <h3 id="dossier-timeline" class="text-xs font-semibold text-gray-300 mb-3">{{ __('messages.timeline') }}</h3>
                    <ol class="relative border-l border-gray-700 ml-1.5 space-y-3">
                        @foreach ($timeline as $event)
                            <li class="pl-4 relative">
                                <span class="absolute -left-[5px] top-1.5 w-2.5 h-2.5 rounded-full bg-emerald-500" aria-hidden="true"></span>
                                <p class="text-sm text-gray-100">{{ $event['text'] }}</p>
                                <p class="text-xs text-gray-400">
                                    <time datetime="{{ $event['when']->toIso8601String() }}">{{ $event['when']->setTimezone($empresa->timezone ?: config('app.timezone'))->format('d/m/Y H:i') }}</time>
                                </p>
                            </li>
                        @endforeach
                    </ol>
                </section>
            </div>

            {{-- Ações --}}
            <footer class="flex flex-wrap items-center gap-2 px-5 py-3 border-t border-gray-800 bg-gray-900">
                @if ($blocked)
                    <span class="text-sm text-amber-300">{{ __('Pediu para não receber mensagens') }}</span>
                @endif
                @if ($waLink)
                    <a href="{{ $waLink }}" target="_blank" rel="noopener noreferrer"
                       class="inline-flex items-center gap-2 px-3 py-2 text-sm rounded-xl bg-[#25D366]/10 hover:bg-[#25D366]/20 text-[#25D366] border border-[#25D366]/30">
                        <x-icons.whatsapp class="w-4 h-4" />
                        {{ __('messages.open_in_my_whatsapp') }}
                    </a>
                @endif
                @if ($waitingReply)
                    <button type="button" wire:click="registrarResposta" title="{{ __('messages.outreach_he_replied_hint') }}"
                            class="ui-btn ui-btn-soft">
                        {{ __('messages.lead_replied') }}
                    </button>
                @endif
                @if ($website)
                    <a href="{{ $website }}" target="_blank" rel="noopener noreferrer nofollow"
                       class="ui-btn ui-btn-secondary">
                        {{ __('messages.view_site') }}
                    </a>
                @endif
                @if ($mapsLink)
                    <a href="{{ $mapsLink }}" target="_blank" rel="noopener noreferrer"
                       class="ui-btn ui-btn-secondary">
                        {{ __('messages.view_on_maps') }}
                    </a>
                @endif
            </footer>
        </aside>
    </div>
@endif
</div>
