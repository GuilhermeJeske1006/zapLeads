@php
    $input = 'w-full px-3 py-2 bg-gray-800 border border-gray-700 rounded-lg text-sm text-gray-100 placeholder-gray-500 focus:outline-none focus-visible:ring-2 focus-visible:ring-green-400';
    $label = 'block text-xs font-medium text-gray-400 mb-1';
    $card = 'bg-gray-900 border border-gray-800 rounded-2xl p-4';
    $secondary = 'px-3 py-1.5 text-xs text-gray-200 bg-gray-800 hover:bg-gray-700 rounded-lg transition-colors disabled:opacity-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-400';
    $primary = 'px-3 py-1.5 text-sm font-medium bg-green-600 hover:bg-green-500 text-white rounded-lg transition-colors disabled:opacity-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-green-400';
@endphp

<div class="space-y-4">
    <p class="text-sm text-gray-400">{{ __('simulator.subtitle') }}</p>

    @if ($erro)
        <div role="alert" class="px-4 py-3 bg-red-500/10 border border-red-500/30 rounded-xl text-sm text-red-300">{{ $erro }}</div>
    @endif

    <div class="grid grid-cols-1 gap-4 xl:grid-cols-[20rem_minmax(0,1fr)_18rem] items-start">

        {{-- Setup --}}
        <form wire:submit="iniciar" class="{{ $card }} space-y-3">
            <h2 class="text-sm font-semibold text-white">{{ __('simulator.setup') }}</h2>

            <div>
                <label for="sim-lead-id" class="{{ $label }}">{{ __('simulator.real_lead') }}</label>
                <select id="sim-lead-id" wire:model.live="leadId" class="{{ $input }}">
                    <option value="">{{ __('simulator.none') }}</option>
                    @foreach ($leads as $item)
                        <option value="{{ $item->id }}">{{ $item->nome }}</option>
                    @endforeach
                </select>
            </div>

            @foreach (['nome' => 'lead_name', 'segmento' => 'segment', 'cidade' => 'city', 'decisor' => 'decision_maker', 'resumo' => 'summary', 'gancho' => 'hook', 'dor' => 'pain'] as $campo => $chave)
                <div>
                    <label for="sim-{{ $campo }}" class="{{ $label }}">{{ __("simulator.{$chave}") }}</label>
                    <input id="sim-{{ $campo }}" type="text" wire:model="lead.{{ $campo }}" class="{{ $input }}">
                    @error("lead.{$campo}") <p class="text-xs text-red-400 mt-1">{{ $message }}</p> @enderror
                </div>
            @endforeach

            <div>
                <label for="sim-estrategia" class="{{ $label }}">{{ __('simulator.strategy') }}</label>
                <select id="sim-estrategia" wire:model="lead.estrategia" class="{{ $input }}">
                    <option value="direto">{{ __('simulator.strategy_direto') }}</option>
                    <option value="pedir_indicacao">{{ __('simulator.strategy_pedir_indicacao') }}</option>
                </select>
            </div>

            <details class="rounded-lg border border-gray-800 p-3">
                <summary class="text-xs font-medium text-gray-300 cursor-pointer">{{ __('simulator.offer_section') }}</summary>
                <div class="space-y-3 mt-3">
                    @foreach (['oferta_principal' => 'offer', 'problema_que_resolve' => 'problem', 'diferencial' => 'differential', 'oferta_de_entrada' => 'entry_offer', 'ai_persona' => 'persona'] as $campo => $chave)
                        <div>
                            <label for="sim-{{ $campo }}" class="{{ $label }}">{{ __("simulator.{$chave}") }}</label>
                            <textarea id="sim-{{ $campo }}" rows="2" wire:model="profile.{{ $campo }}" class="{{ $input }}"></textarea>
                        </div>
                    @endforeach
                </div>
            </details>

            <label class="flex items-center gap-2 text-sm text-gray-300">
                <input type="checkbox" wire:model="agenda" class="rounded border-gray-700 bg-gray-800 text-green-600 focus:ring-green-400">
                {{ __('simulator.agenda') }}
            </label>

            <div class="flex flex-wrap gap-2">
                <button type="submit" class="{{ $primary }}" wire:loading.attr="disabled">{{ __('simulator.start') }}</button>
                @if ($estado)
                    <button type="button" wire:click="recomecar" class="{{ $secondary }}">{{ __('simulator.restart') }}</button>
                @endif
            </div>
        </form>

        {{-- Conversation --}}
        <div class="space-y-4 min-w-0">
            <div wire:loading.flex wire:target="iniciar,enviar,responder,semResposta,tentarDeNovo" role="status"
                 class="items-center gap-3 px-4 py-3 bg-gray-900 border border-green-600/30 rounded-xl text-sm text-green-300">
                <svg class="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24" aria-hidden="true">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/>
                </svg>
                {{ __('simulator.thinking') }}
            </div>

            @if (!$estado)
                <div class="{{ $card }} text-center text-sm text-gray-400 py-16">{{ __('simulator.empty') }}</div>
            @else
                @foreach ($estado['drafts'] as $draft)
                    <div wire:key="sim-draft-{{ $draft['id'] }}" class="{{ $card }} space-y-3">
                        <h2 class="text-sm font-semibold text-white">
                            {{ __('simulator.drafts') }} ·
                            {{ $draft['indicacao'] ? __('simulator.step_referral') : ($draft['etapa'] ? __('simulator.step_follow_up', ['step' => $draft['etapa']]) : __('simulator.step_first')) }}
                        </h2>

                        @if ($draft['status'] === 'failed')
                            <p class="text-sm text-red-400">{{ __(\App\Services\Prospecting\OutreachException::messageKeyFor((string) $draft['erro'])) }}</p>
                            <div class="flex gap-2">
                                <button type="button" wire:click="tentarDeNovo({{ $draft['id'] }})" class="{{ $secondary }}">{{ __('simulator.retry') }}</button>
                                <button type="button" wire:click="pular({{ $draft['id'] }})" class="{{ $secondary }}">{{ __('simulator.skip') }}</button>
                            </div>
                        @elseif ($draft['status'] === 'generating')
                            <p class="text-sm text-gray-400">{{ __('simulator.generating') }}</p>
                        @else
                            @if (count($draft['variantes']) > 1)
                                <div class="flex flex-wrap gap-2">
                                    @foreach ($draft['variantes'] as $variante)
                                        <button type="button"
                                                wire:click="escolherAngulo({{ $draft['id'] }}, @js($variante['angulo']), @js($variante['mensagem']))"
                                                aria-pressed="{{ ($angulos[$draft['id']] ?? null) === $variante['angulo'] ? 'true' : 'false' }}"
                                                class="px-3 py-1.5 text-xs rounded-full border transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-green-400
                                                       {{ ($angulos[$draft['id']] ?? null) === $variante['angulo'] ? 'bg-green-600/20 border-green-600/40 text-green-300' : 'border-gray-700 text-gray-300 hover:bg-gray-800' }}">
                                            {{ __('messages.outreach_angle_' . $variante['angulo']) }}
                                        </button>
                                    @endforeach
                                </div>
                            @endif
                            <label for="sim-texto-{{ $draft['id'] }}" class="sr-only">{{ __('simulator.message') }}</label>
                            <textarea id="sim-texto-{{ $draft['id'] }}" rows="4" wire:model="textos.{{ $draft['id'] }}" class="{{ $input }}"></textarea>
                            @if ($draft['dor'])
                                <p class="text-xs text-gray-500">{{ __('simulator.pain') }}: {{ $draft['dor'] }}</p>
                            @endif
                            <div class="flex gap-2">
                                <button type="button" wire:click="enviar({{ $draft['id'] }})" class="{{ $primary }}" wire:loading.attr="disabled">{{ __('simulator.send') }}</button>
                                <button type="button" wire:click="pular({{ $draft['id'] }})" class="{{ $secondary }}">{{ __('simulator.skip') }}</button>
                            </div>
                        @endif
                    </div>
                @endforeach

                @if ($ativa)
                    <div class="bg-gray-900 border border-gray-800 rounded-2xl overflow-hidden">
                        @if (count($estado['conversations']) > 1)
                            <div class="flex flex-wrap gap-2 px-4 pt-3">
                                @foreach ($estado['conversations'] as $item)
                                    <button type="button" wire:click="$set('conversa', '{{ $item['telefone'] }}')"
                                            class="px-3 py-1 text-xs rounded-full border focus:outline-none focus-visible:ring-2 focus-visible:ring-green-400
                                                   {{ $conversa === $item['telefone'] ? 'bg-green-600/20 border-green-600/40 text-green-300' : 'border-gray-700 text-gray-400' }}">
                                        {{ $item['label'] }}
                                    </button>
                                @endforeach
                            </div>
                        @endif

                        <div class="h-96 overflow-y-auto p-4 space-y-2 bg-gray-950/60" aria-live="polite"
                             wire:key="sim-chat-{{ $ativa['telefone'] }}-{{ count($ativa['messages']) }}" x-init="$el.scrollTop = $el.scrollHeight">
                            @foreach ($ativa['messages'] as $mensagem)
                                <div class="flex {{ $mensagem['lead'] ? 'justify-start' : 'justify-end' }}">
                                    <div class="max-w-[80%] px-3 py-2 rounded-2xl text-sm whitespace-pre-line break-words {{ $mensagem['lead'] ? 'bg-gray-800 text-gray-100' : 'bg-green-700 text-white' }}">
                                        @if (!empty($mensagem['imagem']))<img src="{{ $mensagem['imagem'] }}" alt="" class="rounded-lg mb-1 max-w-full">@endif
                                        {{ $mensagem['texto'] }}
                                        <span class="block text-right text-[10px] opacity-60 mt-1">{{ $mensagem['hora'] }}@if ($mensagem['status'] === 'failed') · ✕ @endif</span>
                                    </div>
                                </div>
                            @endforeach
                        </div>

                        <div class="p-4 border-t border-gray-800 space-y-3">
                            @if ($ativa['blocked'])
                                <p class="text-sm text-amber-300">{{ __('simulator.blocked') }}</p>
                            @else
                                <p class="text-xs font-medium text-gray-400">{{ __('simulator.reply_as') }}</p>
                                <div class="flex flex-wrap gap-2">
                                    @foreach (__('simulator.quick_replies') as $pronta)
                                        <button type="button" wire:click="responder(@js($pronta))" wire:loading.attr="disabled" class="{{ $secondary }} text-left">{{ $pronta }}</button>
                                    @endforeach
                                </div>
                                <form wire:submit="responder" class="flex gap-2">
                                    <label for="sim-resposta" class="sr-only">{{ __('simulator.reply_placeholder') }}</label>
                                    <input id="sim-resposta" type="text" wire:model="resposta" placeholder="{{ __('simulator.reply_placeholder') }}" class="{{ $input }}">
                                    <button type="submit" class="{{ $primary }}" wire:loading.attr="disabled">{{ __('simulator.reply') }}</button>
                                </form>
                                <label for="sim-perfil" class="sr-only">{{ __('simulator.profile_name') }}</label>
                                <input id="sim-perfil" type="text" wire:model="perfilNome" placeholder="{{ __('simulator.profile_name') }}" class="{{ $input }}">
                            @endif
                            <button type="button" wire:click="semResposta" wire:loading.attr="disabled" class="{{ $secondary }}">{{ __('simulator.no_reply') }}</button>
                        </div>
                    </div>
                @endif
            @endif
        </div>

        {{-- State --}}
        <div class="space-y-4">
            @if ($estado)
                <div class="{{ $card }} space-y-3">
                    <h2 class="text-sm font-semibold text-white">{{ __('simulator.state') }}</h2>
                    <div>
                        <p class="{{ $label }}">{{ __('simulator.funnel') }}</p>
                        <ol class="space-y-1">
                            @foreach (\App\Models\Lead::STATUSES as $status => $meta)
                                <li class="px-2 py-1 rounded-lg border text-xs {{ $estado['lead']['status'] === $status ? \App\Models\Lead::statusClasses($status) . ' font-semibold' : 'border-transparent text-gray-500' }}"
                                    @if ($estado['lead']['status'] === $status) aria-current="step" @endif>
                                    {{ \App\Models\Lead::statusLabel($status) }}
                                </li>
                            @endforeach
                        </ol>
                    </div>
                    <dl class="text-xs space-y-1 text-gray-300">
                        @if ($estado['lead']['estrategia'])
                            <div class="flex justify-between gap-2"><dt class="text-gray-500">{{ __('simulator.strategy_short') }}</dt><dd class="text-right">{{ __('simulator.strategy_' . $estado['lead']['estrategia']) }}</dd></div>
                        @endif
                        <div class="flex justify-between"><dt class="text-gray-500">{{ __('simulator.owner') }}</dt><dd>{{ __($estado['lead']['dono_confirmado'] ? 'simulator.yes' : 'simulator.no') }}</dd></div>
                        <div class="flex justify-between"><dt class="text-gray-500">{{ __('simulator.opted_out') }}</dt><dd>{{ __($estado['lead']['opted_out'] ? 'simulator.yes' : 'simulator.no') }}</dd></div>
                        @foreach ($estado['meetings'] as $meeting)
                            <div class="flex justify-between"><dt class="text-gray-500">{{ __('simulator.meeting') }}</dt><dd>{{ $meeting['quando'] }}@if ($meeting['cancelada']) ({{ __('simulator.cancelled') }}) @endif</dd></div>
                        @endforeach
                        @if (count($estado['meetings']))
                            <p class="pt-2 text-gray-400">{{ __('calendar.simulation_hint') }}</p>
                            <a href="{{ route('agenda.index', ['source' => 'simulation']) }}" class="inline-flex min-h-11 items-center text-green-400 underline">{{ __('calendar.view_simulation') }}</a>
                        @endif
                        @if ($estado['lead']['reuniao_quando'])
                            <div class="flex justify-between gap-2"><dt class="text-gray-500">{{ __('simulator.agreed') }}</dt><dd class="text-right">{{ $estado['lead']['reuniao_quando'] }}</dd></div>
                        @endif
                        @if ($estado['cadence'])
                            <div class="flex justify-between gap-2"><dt class="text-gray-500">{{ __('simulator.cadence') }}</dt><dd class="text-right">{{ __('simulator.cadence_' . $estado['cadence']['status'], ['step' => $estado['cadence']['step']]) }}</dd></div>
                        @endif
                        <div class="flex justify-between gap-2"><dt class="text-gray-500">{{ __('simulator.cost') }}</dt><dd>US$ {{ number_format($estado['cost'], 4, ',', '.') }}</dd></div>
                    </dl>
                </div>

                @if ($estado['contacts'])
                    <div class="{{ $card }}">
                        <h2 class="text-sm font-semibold text-white mb-2">{{ __('simulator.contacts') }}</h2>
                        <ul class="space-y-2 text-xs text-gray-300">
                            @foreach ($estado['contacts'] as $contato)
                                <li>
                                    {{ $contato['numero'] }} · {{ $contato['confianca'] }}
                                    @if ($contato['primary']) <span class="text-green-400">({{ __('simulator.primary') }})</span> @endif
                                    <span class="block text-gray-500">{{ $contato['origens'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            @endif

            <div class="{{ $card }}">
                <h2 class="text-sm font-semibold text-white mb-2">{{ __('simulator.events') }}</h2>
                <ul class="space-y-1 text-xs text-gray-300">
                    @forelse ($eventos as $evento)
                        <li>{{ $evento['tipo'] === 'owner_alert' ? __('simulator.event_owner_' . $evento['dados']['motivo']) : __('simulator.event_' . $evento['tipo'], $evento['dados']) }}</li>
                    @empty
                        <li class="text-gray-500">{{ __('simulator.no_events') }}</li>
                    @endforelse
                </ul>
            </div>
        </div>
    </div>
</div>
