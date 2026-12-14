@php
    $input = 'w-full px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-sm text-gray-200 focus:outline-none focus:border-green-500';
@endphp

<div class="space-y-6">
    @if ($feedback !== '')
        <div class="px-4 py-3 rounded-xl bg-emerald-500/10 border border-emerald-500/30 text-emerald-300 text-sm">
            {{ $feedback }}
        </div>
    @endif

    <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 flex flex-wrap items-center justify-between gap-4">
        <div>
            <h2 class="text-sm font-semibold text-white">Motor de Agentes Configuráveis</h2>
            <p class="text-xs text-gray-400 mt-1">
                Atendimento — Global: <strong class="text-gray-200">{{ $globalEnabled ? 'ATIVA' : 'DESLIGADA' }}</strong> ·
                Tenant: <strong class="text-gray-200">{{ $empresa->agent_engine_ativo ? 'ATIVO' : 'LEGADO' }}</strong>
                <span class="mx-2 text-gray-600">|</span>
                Prospecção — Global: <strong class="text-gray-200">{{ $prospectingGlobalEnabled ? 'ATIVA' : 'DESLIGADA' }}</strong> ·
                Tenant: <strong class="text-gray-200">{{ $empresa->agent_prospecting_ativo ? 'ADAPTADOR' : 'LEGADO' }}</strong>
            </p>
        </div>
        @if ($canAdmin)
            <div class="flex flex-wrap gap-2">
                <button type="button" wire:click="createFromLegacy"
                        class="px-4 py-2 rounded-xl text-xs font-medium bg-gray-800 hover:bg-gray-700 text-gray-200 border border-gray-700">
                    Clonar do Bot Legado
                </button>
                <button type="button" wire:click="toggleEngine"
                        class="px-4 py-2 rounded-xl text-xs font-medium {{ $empresa->agent_engine_ativo ? 'bg-amber-600 hover:bg-amber-500' : 'bg-green-600 hover:bg-green-500' }} text-white">
                    {{ $empresa->agent_engine_ativo ? 'Voltar para Bot Legado' : 'Ativar Motor de Agentes' }}
                </button>
                <button type="button" wire:click="toggleProspectingAdapter"
                        class="px-4 py-2 rounded-xl text-xs font-medium {{ $empresa->agent_prospecting_ativo ? 'bg-amber-600 hover:bg-amber-500' : 'bg-gray-800 hover:bg-gray-700 border border-gray-700' }} text-white">
                    {{ $empresa->agent_prospecting_ativo ? 'Prospecção: Voltar ao Legado' : 'Ativar Adaptador Prospecção' }}
                </button>
            </div>
        @endif
    </section>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-4">
            <h3 class="text-sm font-semibold text-white">Agentes ({{ $agents->count() }})</h3>
            <div class="space-y-2">
                @forelse ($agents as $agent)
                    <div wire:key="agent-{{ $agent->id }}"
                         class="p-3 rounded-xl border {{ $selectedAgentId === $agent->id ? 'border-green-500/50 bg-green-500/5' : 'border-gray-800 bg-gray-950/40' }} flex items-center justify-between gap-2">
                        <button type="button" wire:click="selectAgent({{ $agent->id }})" class="text-left flex-1 min-w-0">
                            <p class="text-sm font-medium text-white truncate">{{ $agent->nome }}</p>
                            <p class="text-xs text-gray-400">{{ $agent->tipo }} · {{ $agent->ativo ? 'ativo' : 'inativo' }}</p>
                        </button>
                        @if ($canAdmin)
                            <button type="button" wire:click="toggleActive({{ $agent->id }})"
                                    class="text-xs px-2.5 py-1 rounded-lg bg-gray-800 text-gray-300 hover:bg-gray-700">
                                {{ $agent->ativo ? 'Pausar' : 'Ativar' }}
                            </button>
                        @endif
                    </div>
                @empty
                    <p class="text-xs text-gray-500">Nenhum agente criado ainda.</p>
                @endforelse
            </div>

            @if ($canAdmin)
                <form wire:submit="createAgent" class="pt-4 border-t border-gray-800 space-y-3">
                    <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Novo Agente</h4>
                    <div>
                        <input type="text" wire:model="novoNome" placeholder="Nome (ex.: Consultor Comercial)" class="{{ $input }}">
                        @error('novoNome') <p class="text-xs text-red-400 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <select wire:model="novoTipo" class="{{ $input }}">
                            <option value="atendimento">Atendimento (Supervisor)</option>
                            <option value="prospeccao">Prospecção (Adaptador)</option>
                            <option value="especialista">Especialista (Delegável)</option>
                        </select>
                    </div>
                    <div>
                        <textarea rows="2" wire:model="novasInstrucoes" placeholder="Instruções iniciais do agente..." class="{{ $input }}"></textarea>
                        @error('novasInstrucoes') <p class="text-xs text-red-400 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <button type="submit" class="w-full py-2 rounded-xl bg-green-600 hover:bg-green-500 text-white text-sm font-medium">
                        Criar Agente
                    </button>
                </form>
            @endif
        </section>

        <section class="lg:col-span-2 bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-5">
            @if ($selected)
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h3 class="text-sm font-semibold text-white">Configuração — {{ $selected->nome }}</h3>
                        <p class="text-xs text-gray-400">Versões publicadas são imutáveis; salve rascunho e publique quando estiver pronto.</p>
                    </div>
                    @if ($canAdmin)
                        <div class="flex gap-2">
                            <button type="button" wire:click="saveDraft" class="px-4 py-2 rounded-xl bg-gray-800 hover:bg-gray-700 text-gray-200 text-xs font-medium border border-gray-700">
                                Salvar Rascunho
                            </button>
                            <button type="button" wire:click="publish" class="px-4 py-2 rounded-xl bg-green-600 hover:bg-green-500 text-white text-xs font-medium">
                                Publicar Versão
                            </button>
                        </div>
                    @endif
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs text-gray-400 mb-1">Objetivo</label>
                        <input type="text" wire:model="objetivo" class="{{ $input }}">
                    </div>
                    <div>
                        <label class="block text-xs text-gray-400 mb-1">Tom de voz</label>
                        <input type="text" wire:model="tom" class="{{ $input }}">
                    </div>
                    <div class="md:col-span-2">
                        <label class="block text-xs text-gray-400 mb-1">Instruções</label>
                        <textarea rows="4" wire:model="instrucoes" class="{{ $input }}"></textarea>
                        @error('instrucoes') <p class="text-xs text-red-400 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-xs text-gray-400 mb-1">Tier IA</label>
                        <select wire:model="tier" class="{{ $input }}">
                            <option value="quality">Quality</option>
                            <option value="fast">Fast</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs text-gray-400 mb-1">Idioma</label>
                        <select wire:model="idioma" class="{{ $input }}">
                            <option value="pt_BR">Português (BR)</option>
                            <option value="es">Espanhol</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs text-gray-400 mb-1">Máx. caracteres</label>
                        <input type="number" wire:model="maxCaracteres" min="80" max="1000" class="{{ $input }}">
                    </div>
                    <div>
                        <label class="block text-xs text-gray-400 mb-1">Máx. steps / tools / delegações</label>
                        <div class="grid grid-cols-3 gap-2">
                            <input type="number" wire:model="maxSteps" min="1" max="8" class="{{ $input }}" title="Max steps">
                            <input type="number" wire:model="maxToolCalls" min="0" max="5" class="{{ $input }}" title="Max tool calls">
                            <input type="number" wire:model="maxDelegations" min="0" max="3" class="{{ $input }}" title="Max delegations">
                        </div>
                    </div>
                </div>

                <div class="flex flex-wrap gap-6 text-xs text-gray-300">
                    <label class="flex items-center gap-2"><input type="checkbox" wire:model="catalogo"> Incluir catálogo</label>
                    <label class="flex items-center gap-2"><input type="checkbox" wire:model="handoff"> Permitir handoff humano</label>
                </div>

                @if ($availableTools->isNotEmpty())
                    <div>
                        <p class="text-xs text-gray-400 mb-1.5">Ferramentas autorizadas</p>
                        <div class="flex flex-wrap gap-3 text-xs text-gray-300">
                            @foreach ($availableTools as $tool)
                                <label class="flex items-center gap-1.5">
                                    <input type="checkbox" value="{{ $tool->name }}" wire:model="ferramentas">
                                    {{ $tool->name }}
                                </label>
                            @endforeach
                        </div>
                    </div>
                @endif

                @if ($availableBases->isNotEmpty())
                    <div>
                        <p class="text-xs text-gray-400 mb-1.5">Bases de conhecimento</p>
                        <div class="flex flex-wrap gap-3 text-xs text-gray-300">
                            @foreach ($availableBases as $kb)
                                <label class="flex items-center gap-1.5">
                                    <input type="checkbox" value="{{ $kb->id }}" wire:model="baseConhecimentoIds">
                                    {{ $kb->nome }}
                                </label>
                            @endforeach
                        </div>
                    </div>
                @endif

                @if ($availableDelegates->isNotEmpty())
                    <div>
                        <p class="text-xs text-gray-400 mb-1.5">Especialistas delegáveis</p>
                        <div class="flex flex-wrap gap-3 text-xs text-gray-300">
                            @foreach ($availableDelegates as $del)
                                <label class="flex items-center gap-1.5">
                                    <input type="checkbox" value="{{ $del->id }}" wire:model="delegadosPermitidos">
                                    {{ $del->nome }} (#{{ $del->id }})
                                </label>
                            @endforeach
                        </div>
                    </div>
                @endif

                <div class="pt-4 border-t border-gray-800 space-y-2">
                    <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Histórico de Versões</h4>
                    @foreach ($versions as $v)
                        <div wire:key="version-{{ $v->id }}" class="flex items-center justify-between text-xs py-1.5 border-b border-gray-800/60">
                            <span class="text-gray-200">v{{ $v->versao }} · <strong>{{ $v->status }}</strong></span>
                            @if ($canAdmin && $v->status === 'archived')
                                <button type="button" wire:click="rollback({{ $v->versao }})"
                                        class="px-2.5 py-1 rounded-lg bg-gray-800 hover:bg-gray-700 text-amber-300">
                                    Rollback para v{{ $v->versao }}
                                </button>
                            @endif
                        </div>
                    @endforeach
                </div>
            @else
                <p class="text-sm text-gray-500">Selecione ou crie um agente para editar sua configuração.</p>
            @endif
        </section>
    </div>
</div>
