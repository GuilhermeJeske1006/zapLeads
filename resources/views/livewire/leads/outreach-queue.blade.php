<div class="ui-card overflow-hidden p-0"
     @if ($drafts->contains('status', 'generating')) wire:poll.2s @endif>

    <div class="flex flex-wrap items-center justify-between gap-3 px-5 py-4 border-b border-gray-800">
        <div>
            <h3 class="text-sm font-semibold text-white">{{ __('messages.outreach_queue_title') }}</h3>
            <p class="text-xs text-gray-400 mt-0.5">{{ __('messages.outreach_queue_subtitle') }}</p>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            @foreach ($channels as $channel)
                <span class="text-xs text-gray-400" title="{{ $channel->nome }} · {{ $channel->numero }}">
                    @if ($channels->count() > 1) {{ $channel->nome }}: @endif
                    {{ __('messages.daily_limit_usage', ['used' => $usedToday[$channel->id], 'limit' => $dailyCaps[$channel->id]]) }}
                    @if ($dailyCaps[$channel->id] < $channel->limite_diario_prospeccao)
                        · {{ __('messages.daily_limit_warmup') }}
                    @endif
                </span>
            @endforeach

            @if (count($selecionados) > 0)
                <button wire:click="aprovarSelecionados" wire:loading.attr="disabled"
                        class="ui-btn ui-btn-sm ui-btn-primary">
                    {{ __('messages.send_selected_via_api', ['count' => count($selecionados)]) }}
                </button>
            @endif
        </div>
    </div>

    @foreach ($channels->filter->isProspectingPaused() as $channel)
        <div role="alert" class="px-5 py-3 border-b border-gray-800 bg-amber-500/10 text-sm text-amber-200">
            {{ __('messages.channel_paused_banner', ['canal' => $channel->nome, 'motivo' => __('messages.channel_pause_reason_' . $channel->pausa_motivo)]) }}
            <a href="{{ route('empresa.edit') }}#whatsapp" class="underline hover:text-amber-100 rounded">{{ __('messages.channel_paused_manage') }}</a>
        </div>
    @endforeach

    @forelse ($drafts as $draft)
        @php
            $lead = $draft->lead;
            $plan = $plans[$draft->id] ?? null;
            $waBase = empty($assistedBlocks[$draft->id])
                ? \App\Support\Phone::waMeLink($lead->telefone, $empresa->country) : null;
        @endphp

        <div wire:key="outreach-draft-{{ $draft->id }}" class="px-5 py-4 border-b border-gray-800/60 last:border-b-0">

            @if ($draft->status === 'generating')
                <div class="flex items-center gap-3 text-sm text-gray-400">
                    <svg class="w-4 h-4 animate-spin text-emerald-400 shrink-0" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/>
                    </svg>
                    {{ __('messages.outreach_generating', ['nome' => $lead->nome]) }}
                </div>

            @elseif ($draft->status === 'approved')
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="min-w-0">
                        <p class="text-sm font-medium text-white truncate">{{ $lead->nome }}</p>
                        <p class="text-xs text-gray-400">
                            {{ __('messages.outreach_scheduled', ['when' => $draft->scheduled_for->setTimezone($timezone)->format('d/m H:i')]) }}
                            @if ($draft->whatsappChannel) · {{ $draft->whatsappChannel->nome }} @endif
                        </p>
                    </div>
                    <button wire:click="pular({{ $draft->id }})"
                            wire:confirm="{{ __('messages.outreach_cancel_confirm', ['nome' => $lead->nome]) }}"
                            class="ui-btn ui-btn-sm ui-btn-secondary">
                        {{ __('messages.cancel_send') }}
                    </button>
                </div>

            @elseif ($draft->status === 'failed')
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="min-w-0">
                        <p class="text-sm font-medium text-white truncate">{{ $lead->nome }}</p>
                        <p class="text-xs text-red-400">{{ __(\App\Services\Prospecting\OutreachException::messageKeyFor((string) $draft->erro)) }}</p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        @include('livewire.leads.partials.next-steps', ['steps' => $nextSteps[$draft->id], 'leadId' => $lead->id])
                        <button wire:click="tentarDeNovo({{ $draft->id }})"
                                class="ui-btn ui-btn-sm ui-btn-secondary">
                            {{ __('messages.try_again') }}
                        </button>
                        <button wire:click="pular({{ $draft->id }})"
                                wire:confirm="{{ __('messages.outreach_discard_confirm', ['nome' => $lead->nome]) }}"
                                class="ui-btn ui-btn-sm ui-btn-secondary">
                            {{ __('messages.discard') }}
                        </button>
                    </div>
                </div>

            @else
                <div class="flex items-start gap-3" x-data="{ texto: @js((string) $draft->texto_final) }">
                    <input type="checkbox" wire:model.live="selecionados" value="{{ $draft->id }}"
                           @disabled($plan['mode'] === 'blocked' || in_array($draft->id, $abertos, true))
                           aria-label="{{ __('messages.select_lead', ['nome' => $lead->nome]) }}"
                           class="mt-1 rounded border-gray-600 bg-gray-800 text-emerald-500 disabled:opacity-40">

                    <div class="flex-1 min-w-0 space-y-2">
                        <div class="flex flex-wrap items-baseline gap-x-2">
                            <p class="text-sm font-medium text-white">{{ $lead->nome }}</p>
                            <p class="text-xs text-gray-400 font-mono">{{ $lead->telefone }}</p>
                            @if ($lead->municipio())
                                <p class="text-xs text-gray-400">{{ $lead->municipio() }}</p>
                            @endif
                            @if ($draft->isFollowUp())
                                <span class="text-xs px-1.5 py-0.5 rounded bg-sky-500/15 text-sky-300 border border-sky-500/30">
                                    {{ __('messages.outreach_follow_up_step', ['step' => $draft->etapa, 'total' => count(\App\Services\Prospecting\FollowUpCadence::STEPS), 'goal' => __('messages.outreach_goal_' . $draft->variante_escolhida)]) }}
                                </span>
                            @endif
                            @if ($draft->indicacao)
                                <span class="text-xs px-1.5 py-0.5 rounded bg-violet-500/15 text-violet-300 border border-violet-500/30">
                                    {{ __('messages.outreach_referred_contact') }}
                                </span>
                            @endif
                        </div>

                        @if (!$draft->isFollowUp() && count($draft->variantes ?? []) > 1)
                            <div class="flex flex-wrap gap-1.5" role="group" aria-label="{{ __('messages.outreach_angles') }}">
                                @foreach ($draft->variantes as $variante)
                                    @php $chosen = $draft->variante_escolhida === $variante['angulo']; @endphp
                                    <button type="button"
                                            @click="texto = @js($variante['mensagem']); $wire.escolherVariante({{ $draft->id }}, @js($variante['angulo']))"
                                            aria-pressed="{{ $chosen ? 'true' : 'false' }}"
                                            class="px-2.5 py-1 text-xs rounded-lg border transition-colors
                                                   {{ $chosen ? 'bg-emerald-600/20 border-emerald-500 text-emerald-300' : 'bg-gray-800 border-gray-700 text-gray-300 hover:bg-gray-700' }}">
                                        {{ __('messages.outreach_angle_' . $variante['angulo']) }}
                                    </button>
                                @endforeach
                            </div>
                        @endif

                        @php $gancho = $draft->variante((string) $draft->variante_escolhida)['gancho_usado'] ?? null; @endphp
                        @if ($draft->dor_hipotese || $gancho)
                            <div class="text-xs text-gray-400 space-y-0.5">
                                @if ($gancho)
                                    <p><span class="text-gray-300">{{ __('messages.outreach_fact_used') }}:</span> {{ $gancho }}</p>
                                @endif
                                @if ($draft->dor_hipotese)
                                    <p><span class="text-gray-300">{{ __('messages.outreach_pain_hypothesis') }}:</span> {{ $draft->dor_hipotese }}</p>
                                @endif
                            </div>
                        @endif

                        <textarea x-model="texto" @change="$wire.salvarTexto({{ $draft->id }}, texto)" rows="3" maxlength="1000"
                                  aria-label="{{ __('messages.outreach_message_for', ['nome' => $lead->nome]) }}"
                                  class="ui-control resize-y"></textarea>

                        <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                            <span :class="texto.length > 300 ?'text-amber-400' : 'text-gray-400'">
                                <span x-text="texto.length"></span>/300
                                <span x-show="texto.length > 300" x-cloak>· {{ __('messages.outreach_length_advice') }}</span>
                            </span>

                            @if ($plan['mode'] === 'session')
                                <span class="text-emerald-400">{{ __('messages.delivery_session_open') }}</span>
                            @elseif ($plan['mode'] === 'free')
                                <span class="text-emerald-400">{{ __('messages.delivery_free') }}</span>
                            @elseif ($plan['mode'] === 'template')
                                <span class="text-gray-400">{{ __('messages.delivery_template', ['nome' => $plan['template']]) }}</span>
                            @else
                                <span class="text-amber-400">{{ __($plan['reason']) }}</span>
                            @endif
                        </div>

                        @if ($plan['mode'] === 'template')
                            <details class="text-xs text-gray-400">
                                <summary class="cursor-pointer select-none">{{ __('messages.delivery_template_preview') }}</summary>
                                <p class="mt-2 whitespace-pre-line bg-gray-800/60 rounded-lg p-3 text-gray-200">{{ $plan['preview'] }}</p>
                            </details>
                        @endif

                        @if (in_array($draft->id, $abertos, true))
                            <div class="ui-alert ui-alert-warning space-y-2" role="status" wire:key="outreach-sent-{{ $draft->id }}">
                                <p>{{ __('messages.outreach_confirm_sent') }}</p>
                                <div class="flex flex-wrap gap-2">
                                    <button type="button" @click="$wire.enviadoPeloMeuWhatsApp({{ $draft->id }}, texto)"
                                            class="ui-btn ui-btn-sm ui-btn-primary">
                                        {{ __('messages.outreach_i_sent') }}
                                    </button>
                                    <button type="button" wire:click="naoEnviei({{ $draft->id }})"
                                            class="ui-btn ui-btn-sm ui-btn-secondary">
                                        {{ __('messages.outreach_i_did_not_send') }}
                                    </button>
                                </div>
                            </div>
                        @else
                            <div class="flex flex-wrap gap-2 pt-1" wire:key="outreach-actions-{{ $draft->id }}">
                                @include('livewire.leads.partials.next-steps', ['steps' => $nextSteps[$draft->id], 'leadId' => $lead->id])

                                <button @click="if (texto.length > 300 && ! await window.appConfirm(@js(__('messages.outreach_long_confirm')))) return; $wire.enviarPelaApi({{ $draft->id }}, texto)"
                                        @disabled($plan['mode'] === 'blocked')
                                        class="ui-btn ui-btn-sm ui-btn-primary">
                                    {{ __('messages.send_via_api') }}
                                </button>

                                @if ($waBase)
                                    {{-- The href is rebuilt on click: the text may have been typed a moment ago. --}}
                                    <a :href="@js($waBase) + '?text=' + encodeURIComponent(texto)" href="{{ $waBase }}"
                                       target="_blank" rel="noopener noreferrer"
                                       @click="$el.href = @js($waBase) + '?text=' + encodeURIComponent(texto); $wire.abriuMeuWhatsApp({{ $draft->id }}, texto)"
                                       class="px-3 py-1.5 text-xs font-medium bg-[#25D366]/10 hover:bg-[#25D366]/20 text-[#25D366]
                                              border border-[#25D366]/30 rounded-lg transition-colors">
                                        {{ __('messages.open_in_my_whatsapp') }}
                                    </a>
                                @endif

                                @if ($draft->isFollowUp())
                                    <button wire:click="respondeu({{ $draft->id }})"
                                            title="{{ __('messages.outreach_he_replied_hint') }}"
                                            class="ui-btn ui-btn-sm ui-btn-secondary">
                                        {{ __('messages.lead_replied') }}
                                    </button>
                                @endif

                                <button wire:click="pular({{ $draft->id }})"
                                        wire:confirm="{{ __('messages.outreach_skip_confirm', ['nome' => $lead->nome]) }}"
                                        class="ui-btn ui-btn-sm ui-btn-secondary">
                                    {{ __('messages.skip') }}
                                </button>
                            </div>
                        @endif
                    </div>
                </div>
            @endif
        </div>
    @empty
        <p class="px-5 py-6 text-sm text-gray-400">{{ __('messages.outreach_queue_empty') }}</p>
    @endforelse

    <details class="px-5 py-3 border-t border-gray-800 text-xs text-gray-400">
        <summary class="cursor-pointer select-none">{{ __('messages.advanced_settings') }}</summary>
        <label class="mt-3 flex items-start gap-2 cursor-pointer" wire:key="auto-send-{{ $empresa->prospeccao_envio_automatico ? 1 : 0 }}">
            <input type="checkbox" wire:click="alternarEnvioAutomatico" @checked($empresa->prospeccao_envio_automatico)
                   @if (!$empresa->prospeccao_envio_automatico) wire:confirm="{{ __('messages.autopilot_auto_send_confirm') }}" @endif
                   class="mt-0.5 rounded border-gray-600 bg-gray-800 text-emerald-500">
            <span>
                <span class="text-gray-200">{{ __('messages.outreach_auto_send') }}</span>
                <span class="block mt-0.5">{{ __('messages.outreach_auto_send_hint') }}</span>
            </span>
        </label>
    </details>
</div>
