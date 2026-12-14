@php
    $input = 'w-full px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-sm text-gray-200 focus:outline-none focus:border-green-500';
    $statusLabels = [
        'draft' => 'Rascunho',
        'published' => 'Publicado',
        'archived' => 'Arquivado',
        'succeeded' => 'Sucesso',
        'fallback' => 'Fallback legado',
        'failed' => 'Falha',
        'running' => 'Em execução',
        'waiting_approval' => 'Aguardando aprovação',
    ];
    $tipoLabels = [
        'atendimento' => 'Atendimento',
        'prospeccao' => 'Prospecção',
        'especialista' => 'Especialista',
    ];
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
                <button type="button" wire:click="createFromLegacy" wire:loading.attr="disabled"
                        class="px-4 py-2 rounded-xl text-xs font-medium bg-gray-800 hover:bg-gray-700 text-gray-200 border border-gray-700">
                    Clonar do Bot Legado
                </button>
                <button type="button" wire:click="toggleEngine" wire:loading.attr="disabled"
                        wire:confirm="{{ $empresa->agent_engine_ativo ? 'Desativar o Motor de Agentes e voltar para o Bot Legado?' : 'Ativar o Motor de Agentes para esta empresa?' }}"
                        class="px-4 py-2 rounded-xl text-xs font-medium {{ $empresa->agent_engine_ativo ? 'bg-amber-600 hover:bg-amber-500' : 'bg-green-600 hover:bg-green-500' }} text-white">
                    {{ $empresa->agent_engine_ativo ? 'Voltar para Bot Legado' : 'Ativar Motor de Agentes' }}
                </button>
                <button type="button" wire:click="toggleProspectingAdapter" wire:loading.attr="disabled"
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
                            <p class="text-xs text-gray-400">{{ $tipoLabels[$agent->tipo] ?? $agent->tipo }} · {{ $agent->ativo ? 'Ativo' : 'Pausado' }}</p>
                        </button>
                        @if ($canAdmin)
                            <button type="button" wire:click="toggleActive({{ $agent->id }})"
                                    @if ($agent->ativo) wire:confirm="Pausar o agente '{{ $agent->nome }}'?" @endif
                                    class="text-xs px-3 py-1.5 rounded-lg bg-gray-800 text-gray-300 hover:bg-gray-700">
                                {{ $agent->ativo ? 'Pausar' : 'Ativar' }}
                            </button>
                        @endif
                    </div>
                @empty
                    <p class="text-xs text-gray-400">Nenhum agente criado ainda.</p>
                @endforelse
            </div>

            @if ($canAdmin)
                <form wire:submit="createAgent" class="pt-4 border-t border-gray-800 space-y-3">
                    <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Novo Agente</h4>
                    <div>
                        <label for="agent-new-name" class="block text-xs text-gray-400 mb-1">Nome do agente</label>
                        <input id="agent-new-name" type="text" wire:model="novoNome" placeholder="Ex.: Consultor Comercial" class="{{ $input }}">
                        @error('novoNome') <p class="text-xs text-red-400 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="agent-new-type" class="block text-xs text-gray-400 mb-1">Papel do agente</label>
                        <select id="agent-new-type" wire:model="novoTipo" class="{{ $input }}">
                            <option value="atendimento">Atendimento (Supervisor)</option>
                            <option value="prospeccao">Prospecção (Adaptador)</option>
                            <option value="especialista">Especialista (Delegável)</option>
                        </select>
                    </div>
                    <div>
                        <label for="agent-new-instructions" class="block text-xs text-gray-400 mb-1">Instruções iniciais</label>
                        <textarea id="agent-new-instructions" rows="2" wire:model="novasInstrucoes" placeholder="Descreva o papel e as regras do agente..." class="{{ $input }}"></textarea>
                        @error('novasInstrucoes') <p class="text-xs text-red-400 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <button type="submit" wire:loading.attr="disabled" class="w-full py-2 rounded-xl bg-green-600 hover:bg-green-500 text-white text-sm font-medium">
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
                            <button type="button" wire:click="saveDraft" wire:loading.attr="disabled" class="px-4 py-2 rounded-xl bg-gray-800 hover:bg-gray-700 text-gray-200 text-xs font-medium border border-gray-700">
                                Salvar Rascunho
                            </button>
                            <button type="button" wire:click="publish" wire:loading.attr="disabled" class="px-4 py-2 rounded-xl bg-green-600 hover:bg-green-500 text-white text-xs font-medium">
                                Publicar Versão
                            </button>
                        </div>
                    @endif
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <div>
                        <label for="agent-objetivo" class="block text-xs text-gray-400 mb-1">Objetivo</label>
                        <input id="agent-objetivo" type="text" wire:model="objetivo" class="{{ $input }}">
                    </div>
                    <div>
                        <label for="agent-tom" class="block text-xs text-gray-400 mb-1">Tom de voz</label>
                        <input id="agent-tom" type="text" wire:model="tom" class="{{ $input }}">
                    </div>
                    <div class="md:col-span-2">
                        <label for="agent-instrucoes" class="block text-xs text-gray-400 mb-1">Instruções</label>
                        <textarea id="agent-instrucoes" rows="4" wire:model="instrucoes" class="{{ $input }}"></textarea>
                        @error('instrucoes') <p class="text-xs text-red-400 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="agent-tier" class="block text-xs text-gray-400 mb-1">Tier IA</label>
                        <select id="agent-tier" wire:model="tier" class="{{ $input }}">
                            <option value="quality">Quality (Alta qualidade)</option>
                            <option value="fast">Fast (Rápido / Econômico)</option>
                        </select>
                    </div>
                    <div>
                        <label for="agent-idioma" class="block text-xs text-gray-400 mb-1">Idioma</label>
                        <select id="agent-idioma" wire:model="idioma" class="{{ $input }}">
                            <option value="pt_BR">Português (BR)</option>
                            <option value="es">Espanhol</option>
                        </select>
                    </div>
                    <div>
                        <label for="agent-max-chars" class="block text-xs text-gray-400 mb-1">Máx. caracteres</label>
                        <input id="agent-max-chars" type="number" wire:model="maxCaracteres" min="80" max="1000" class="{{ $input }}">
                    </div>
                    <div>
                        <span class="block text-xs text-gray-400 mb-1">Limites (steps / tools / delegações)</span>
                        <div class="grid grid-cols-3 gap-2">
                            <input type="number" aria-label="Máximo de passos" wire:model="maxSteps" min="1" max="8" class="{{ $input }}" title="Max steps">
                            <input type="number" aria-label="Máximo de chamadas de ferramentas" wire:model="maxToolCalls" min="0" max="5" class="{{ $input }}" title="Max tool calls">
                            <input type="number" aria-label="Máximo de delegações" wire:model="maxDelegations" min="0" max="3" class="{{ $input }}" title="Max delegations">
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

                <div class="pt-4 border-t border-gray-800 space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Simulador Shadow Mode (sem envio externo)</h4>
                        <div class="flex items-center gap-2">
                            <label for="sim-version" class="text-xs text-gray-400">Versão:</label>
                            <select id="sim-version" wire:model="simVersionId" class="px-2.5 py-1.5 bg-gray-800 border border-gray-700 rounded-lg text-xs text-gray-200">
                                @foreach ($versions as $v)
                                    <option value="{{ $v->id }}">v{{ $v->versao }} ({{ $statusLabels[$v->status] ?? $v->status }})</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <form wire:submit="simulateSelected" class="flex flex-wrap gap-2">
                        <label for="sim-mensagem" class="sr-only">Mensagem simulada de cliente</label>
                        <input id="sim-mensagem" type="text" wire:model="simMensagem" placeholder="Digite uma mensagem simulada de cliente..." class="flex-1 min-w-[220px] {{ $input }}">
                        <button type="submit" wire:loading.attr="disabled" wire:target="simulateSelected"
                                class="px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-medium disabled:opacity-60">
                            <span wire:loading.remove wire:target="simulateSelected">Testar em Shadow Mode</span>
                            <span wire:loading wire:target="simulateSelected">Simulando...</span>
                        </button>
                    </form>
                    @error('simMensagem') <p class="text-xs text-red-400">{{ $message }}</p> @enderror

                    @if ($simResultado)
                        <div class="p-3.5 rounded-xl bg-gray-950 border border-gray-800 space-y-2 text-xs">
                            <div class="flex flex-wrap items-center gap-3 text-gray-400">
                                <span>Status: <strong class="{{ $simResultado['ok'] ? 'text-emerald-300' : 'text-red-300' }}">{{ $simResultado['ok'] ? 'OK' : 'Falha' }}</strong></span>
                                <span>Versão: <strong class="text-gray-200">v{{ $simResultado['versao'] }} ({{ $statusLabels[$simResultado['versao_status']] ?? $simResultado['versao_status'] }})</strong></span>
                                <span>Handoff: <strong class="{{ $simResultado['handoff'] ? 'text-amber-300' : 'text-gray-200' }}">{{ $simResultado['handoff'] ? 'Sim' : 'Não' }}</strong></span>
                                <span>Latência: <strong class="text-gray-200">{{ $simResultado['latencia_ms'] }}ms</strong></span>
                            </div>
                            @if (!empty($simResultado['mensagem']))
                                <p class="text-gray-100 whitespace-pre-line">{{ $simResultado['mensagem'] }}</p>
                            @endif
                            @if (!empty($simResultado['erro']))
                                <p class="text-red-400">Erro: {{ $simResultado['erro'] }}</p>
                            @endif
                            @if (!empty($simResultado['knowledge_hits']))
                                <p class="text-gray-400">
                                    Conhecimento recuperado:
                                    {{ collect($simResultado['knowledge_hits'])->map(fn ($h) => "{$h['titulo']} ({$h['source_ref']})")->implode(', ') }}
                                </p>
                            @endif
                            @if (!empty($simResultado['tool_requested']))
                                <p class="text-amber-300">
                                    Ferramenta solicitada (não executada em shadow): {{ $simResultado['tool_requested']['name'] }}
                                </p>
                            @endif
                            @if (!empty($simResultado['delegate_requested']))
                                <p class="text-indigo-300">
                                    Delegação solicitada (não executada em shadow): agente #{{ $simResultado['delegate_requested']['agent_id'] }}
                                </p>
                            @endif
                        </div>
                    @endif
                </div>

                <div class="pt-4 border-t border-gray-800 space-y-2">
                    <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Histórico de Versões</h4>
                    @foreach ($versions as $v)
                        <div wire:key="version-{{ $v->id }}" class="flex items-center justify-between text-xs py-1.5 border-b border-gray-800/60">
                            <span class="text-gray-200">v{{ $v->versao }} · <strong>{{ $statusLabels[$v->status] ?? $v->status }}</strong></span>
                            @if ($canAdmin && $v->status === 'archived')
                                <button type="button" wire:click="rollback({{ $v->versao }})"
                                        wire:confirm="Aplicar rollback para a versão v{{ $v->versao }}?"
                                        class="px-3 py-1.5 rounded-lg bg-gray-800 hover:bg-gray-700 text-amber-300">
                                    Rollback para v{{ $v->versao }}
                                </button>
                            @endif
                        </div>
                    @endforeach
                </div>

                <div class="pt-4 border-t border-gray-800 space-y-2">
                    <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Execuções Recentes ({{ $recentRuns->count() }})</h4>
                    @forelse ($recentRuns as $run)
                        <div wire:key="arun-{{ $run->id }}" class="flex flex-wrap items-center justify-between gap-2 text-xs py-1.5 border-b border-gray-800/60">
                            <span class="text-gray-200">
                                #{{ $run->id }} · <strong>{{ $statusLabels[$run->status] ?? $run->status }}</strong>
                                @if ($run->handoff) · <span class="text-amber-300">Handoff</span> @endif
                                @if ($run->latencia_ms !== null) · {{ $run->latencia_ms }}ms @endif
                                @if ($run->erro) · <span class="text-red-400">{{ $run->erro }}</span> @endif
                            </span>
                            <span class="text-gray-400">{{ $run->created_at?->format('d/m H:i') }}</span>
                        </div>
                    @empty
                        <p class="text-xs text-gray-400">Nenhuma execução real registrada para este agente ainda.</p>
                    @endforelse
                </div>
            @else
                <p class="text-sm text-gray-400">Selecione ou crie um agente para editar sua configuração.</p>
            @endif
        </section>
    </div>
</div>
