@php
    $input = 'ui-control';
    $statusLabels = [
        'draft' => 'Rascunho',
        'published' => 'Publicado',
        'archived' => 'Arquivado',
        'succeeded' => 'Sucesso',
        'fallback' => __('Fallback legado'),
        'failed' => 'Falha',
        'running' => __('Em execução'),
        'waiting_approval' => __('Aguardando aprovação'),
    ];
    $tipoLabels = [
        'atendimento' => 'Atendimento',
        'prospeccao' => __('Prospecção'),
        'especialista' => 'Especialista',
    ];
@endphp

<div class="space-y-6">
    @if ($feedback !== '')
        <div class="ui-alert ui-alert-success" role="status">
            {{ $feedback }}
        </div>
    @endif

    <section class="ui-card flex flex-wrap items-center justify-between gap-4">
        <div>
            <h2 class="text-sm font-semibold text-white">{{ __('Motor de Agentes Configuráveis') }}</h2>
            <p class="text-xs text-gray-400 mt-1">
                {{ __('Atendimento — Global:') }} <strong class="text-gray-200">{{ $globalEnabled ? __('ATIVA') : __('DESLIGADA') }}</strong> ·
                Tenant: <strong class="text-gray-200">{{ $empresa->agent_engine_ativo ? __('ATIVO') : __('LEGADO') }}</strong>
                <span class="mx-2 text-gray-500">|</span>
                {{ __('Prospecção — Global:') }} <strong class="text-gray-200">{{ $prospectingGlobalEnabled ? __('ATIVA') : __('DESLIGADA') }}</strong> ·
                Tenant: <strong class="text-gray-200">{{ $empresa->agent_prospecting_ativo ? __('ADAPTADOR') : __('LEGADO') }}</strong>
            </p>
        </div>
        @if ($canAdmin)
            <div class="flex flex-wrap gap-2">
                <button type="button" wire:click="createFromLegacy" wire:loading.attr="disabled"
                        class="ui-btn ui-btn-sm ui-btn-secondary">
                    {{ __('Clonar do Bot Legado') }}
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
        <section class="ui-card space-y-4">
            <h3 class="text-sm font-semibold text-white">Agentes ({{ $agents->count() }})</h3>
            <div class="space-y-2">
                @forelse ($agents as $agent)
                    <div wire:key="agent-{{ $agent->id }}"
                         class="p-3 rounded-xl border {{ $selectedAgentId === $agent->id ? 'border-green-500/50 bg-green-500/5' : 'border-gray-800 bg-gray-950/40' }} flex items-center justify-between gap-2">
                        <button type="button" wire:click="selectAgent({{ $agent->id }})" class="text-left flex-1 min-w-0">
                            <p class="text-sm font-medium text-white truncate">{{ $agent->nome }}</p>
                            <p class="text-xs text-gray-400">{{ $tipoLabels[$agent->tipo] ?? $agent->tipo }} · {{ $agent->ativo ? __('Ativo') : __('Pausado') }}</p>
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
                    <p class="text-xs text-gray-400">{{ __('Nenhum agente criado ainda.') }}</p>
                @endforelse
            </div>

            @if ($canAdmin)
                <form wire:submit="createAgent" class="pt-4 border-t border-gray-800 space-y-3">
                    <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-400">{{ __('Novo Agente') }}</h4>
                    <div>
                        <label for="agent-new-name" class="ui-label">{{ __('Nome do agente') }}</label>
                        <input id="agent-new-name" type="text" wire:model="novoNome" placeholder="{{ __('Ex.: Consultor Comercial') }}" class="{{ $input }}" @error('novoNome') aria-invalid="true" aria-describedby="agent-new-name-error" @enderror>
                        @error('novoNome') <p id="agent-new-name-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="agent-new-type" class="ui-label">{{ __('Papel do agente') }}</label>
                        <select id="agent-new-type" wire:model="novoTipo" class="{{ $input }}">
                            <option value="atendimento">{{ __('Atendimento (Supervisor)') }}</option>
                            <option value="prospeccao">{{ __('Prospecção (Adaptador)') }}</option>
                            <option value="especialista">{{ __('Especialista (Delegável)') }}</option>
                        </select>
                    </div>
                    <div>
                        <label for="agent-new-instructions" class="ui-label">{{ __('Instruções iniciais') }}</label>
                        <textarea id="agent-new-instructions" rows="2" wire:model="novasInstrucoes" placeholder="{{ __('Descreva o papel e as regras do agente...') }}" class="{{ $input }}" @error('novasInstrucoes') aria-invalid="true" aria-describedby="agent-new-instructions-error" @enderror></textarea>
                        @error('novasInstrucoes') <p id="agent-new-instructions-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <button type="submit" wire:loading.attr="disabled" class="ui-btn ui-btn-primary w-full">
                        {{ __('Criar Agente') }}
                    </button>
                </form>
            @endif
        </section>

        <section class="ui-card lg:col-span-2 space-y-5">
            @if ($selected)
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h3 class="text-sm font-semibold text-white">Configuração — {{ $selected->nome }}</h3>
                        <p class="text-xs text-gray-400">Versões publicadas são imutáveis; salve rascunho e publique quando estiver pronto.</p>
                    </div>
                    @if ($canAdmin)
                        <div class="flex gap-2">
                            <button type="button" wire:click="saveDraft" wire:loading.attr="disabled" class="ui-btn ui-btn-sm ui-btn-secondary">
                                {{ __('Salvar Rascunho') }}
                            </button>
                            <button type="button" wire:click="publish" wire:loading.attr="disabled" class="ui-btn ui-btn-sm ui-btn-primary">
                                {{ __('Publicar Versão') }}
                            </button>
                        </div>
                    @endif
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    <div>
                        <label for="agent-objetivo" class="ui-label">{{ __('Objetivo') }}</label>
                        <input id="agent-objetivo" type="text" wire:model="objetivo" class="{{ $input }}">
                    </div>
                    <div>
                        <label for="agent-tom" class="ui-label">{{ __('Tom de voz') }}</label>
                        <input id="agent-tom" type="text" wire:model="tom" class="{{ $input }}">
                    </div>
                    <div class="md:col-span-2">
                        <label for="agent-instrucoes" class="ui-label">{{ __('Instruções') }}</label>
                        <textarea id="agent-instrucoes" rows="4" wire:model="instrucoes" class="{{ $input }}" @error('instrucoes') aria-invalid="true" aria-describedby="agent-instrucoes-error" @enderror></textarea>
                        @error('instrucoes') <p id="agent-instrucoes-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="agent-tier" class="ui-label">{{ __('Tier IA') }}</label>
                        <select id="agent-tier" wire:model="tier" class="{{ $input }}">
                            <option value="quality">Quality (Alta qualidade)</option>
                            <option value="fast">Fast (Rápido / Econômico)</option>
                        </select>
                    </div>
                    <div>
                        <label for="agent-idioma" class="ui-label">{{ __('Idioma') }}</label>
                        <select id="agent-idioma" wire:model="idioma" class="{{ $input }}">
                            <option value="pt_BR">Português (BR)</option>
                            <option value="es">Espanhol</option>
                        </select>
                    </div>
                    <div>
                        <label for="agent-max-chars" class="ui-label">{{ __('Máx. caracteres') }}</label>
                        <input id="agent-max-chars" type="number" wire:model="maxCaracteres" min="80" max="1000" class="{{ $input }}">
                    </div>
                    <div>
                        <span class="block text-xs text-gray-400 mb-1">{{ __('Limites (steps / tools / delegações)') }}</span>
                        <div class="grid grid-cols-3 gap-2">
                            <input type="number" aria-label="{{ __('Máximo de passos') }}" wire:model="maxSteps" min="1" max="8" class="{{ $input }}" title="Max steps">
                            <input type="number" aria-label="{{ __('Máximo de chamadas de ferramentas') }}" wire:model="maxToolCalls" min="0" max="5" class="{{ $input }}" title="Max tool calls">
                            <input type="number" aria-label="{{ __('Máximo de delegações') }}" wire:model="maxDelegations" min="0" max="3" class="{{ $input }}" title="Max delegations">
                        </div>
                    </div>
                </div>

                <div class="flex flex-wrap gap-6 text-xs text-gray-300">
                    <label class="flex items-center gap-2"><input type="checkbox" wire:model="catalogo"> {{ __('Incluir catálogo') }}</label>
                    <label class="flex items-center gap-2"><input type="checkbox" wire:model="handoff"> {{ __('Permitir handoff humano') }}</label>
                </div>

                @if ($availableTools->isNotEmpty())
                    <div>
                        <p class="text-xs text-gray-400 mb-1.5">{{ __('Ferramentas autorizadas') }}</p>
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
                        <p class="text-xs text-gray-400 mb-1.5">{{ __('Bases de conhecimento') }}</p>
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
                        <p class="text-xs text-gray-400 mb-1.5">{{ __('Especialistas delegáveis') }}</p>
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
                        <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-400">{{ __('Simulador Shadow Mode (sem envio externo)') }}</h4>
                        <div class="flex items-center gap-2">
                            <label for="sim-version" class="text-xs text-gray-400">{{ __('Versão:') }}</label>
                            <select id="sim-version" wire:model="simVersionId" class="ui-control ui-control-sm w-auto">
                                @foreach ($versions as $v)
                                    <option value="{{ $v->id }}">v{{ $v->versao }} ({{ $statusLabels[$v->status] ?? $v->status }})</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <form wire:submit="simulateSelected" class="flex flex-wrap gap-2">
                        <label for="sim-mensagem" class="sr-only">{{ __('Mensagem simulada de cliente') }}</label>
                        <input id="sim-mensagem" type="text" wire:model="simMensagem" placeholder="{{ __('Digite uma mensagem simulada de cliente...') }}" class="flex-1 min-w-[220px] {{ $input }}" @error('simMensagem') aria-invalid="true" aria-describedby="sim-mensagem-error" @enderror>
                        <button type="submit" wire:loading.attr="disabled" wire:target="simulateSelected"
                                class="px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-medium disabled:opacity-60">
                            <span wire:loading.remove wire:target="simulateSelected">{{ __('Testar em Shadow Mode') }}</span>
                            <span wire:loading wire:target="simulateSelected">{{ __('Simulando...') }}</span>
                        </button>
                    </form>
                    @error('simMensagem') <p id="sim-mensagem-error" class="ui-error" role="alert">{{ $message }}</p> @enderror

                    @if ($simResultado)
                        <div class="p-3.5 rounded-xl bg-gray-950 border border-gray-800 space-y-2 text-xs">
                            <div class="flex flex-wrap items-center gap-3 text-gray-400">
                                <span>{{ __('Status:') }} <strong class="{{ $simResultado['ok'] ? 'text-emerald-300' : 'text-red-300' }}">{{ $simResultado['ok'] ? 'OK' : __('Falha') }}</strong></span>
                                <span>{{ __('Versão:') }} <strong class="text-gray-200">v{{ $simResultado['versao'] }} ({{ $statusLabels[$simResultado['versao_status']] ?? $simResultado['versao_status'] }})</strong></span>
                                <span>Handoff: <strong class="{{ $simResultado['handoff'] ? 'text-amber-300' : 'text-gray-200' }}">{{ $simResultado['handoff'] ? 'Sim' : 'Não' }}</strong></span>
                                <span>{{ __('Latência:') }} <strong class="text-gray-200">{{ $simResultado['latencia_ms'] }}ms</strong></span>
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
                    <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-400">{{ __('Histórico de Versões') }}</h4>
                    @foreach ($versions as $v)
                        <div wire:key="version-{{ $v->id }}" class="flex items-center justify-between text-xs py-1.5 border-b border-gray-800/60">
                            <span class="text-gray-200">v{{ $v->versao }} · <strong>{{ $statusLabels[$v->status] ?? $v->status }}</strong></span>
                            @if ($canAdmin && $v->status === 'archived')
                                <button type="button" wire:click="rollback({{ $v->versao }})"
                                        wire:confirm="Aplicar rollback para a versão v{{ $v->versao }}?"
                                        class="ui-btn ui-btn-sm ui-btn-secondary text-amber-300">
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
                        <p class="text-xs text-gray-400">{{ __('Nenhuma execução real registrada para este agente ainda.') }}</p>
                    @endforelse
                </div>
            @else
                <p class="text-sm text-gray-400">{{ __('Selecione ou crie um agente para editar sua configuração.') }}</p>
            @endif
        </section>
    </div>

    @if ($canAdmin)
        <section class="ui-card space-y-4">
            <div>
                <h3 class="text-sm font-semibold text-white">Personalidade da IA (Bot Legado / Fallback)</h3>
                <p class="text-xs text-gray-400 mt-1">
                    Instruções usadas quando o Motor de Agentes Configuráveis está desativado ou entra em fallback para esta empresa.
                </p>
            </div>
            <form wire:submit="saveAiPersona" class="space-y-3">
                <div>
                    <label for="admin-ai-persona" class="ui-label">Instruções da persona legada</label>
                    <textarea id="admin-ai-persona" rows="4" wire:model="aiPersona"
                              placeholder="Ex.: Você é a Ana, atendente da {{ $empresa->nome }}. Seja objetiva e foque em entender a necessidade do cliente."
                              class="{{ $input }}" @error('aiPersona') aria-invalid="true" aria-describedby="admin-ai-persona-error" @enderror></textarea>
                    @error('aiPersona') <p id="admin-ai-persona-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    <p class="text-xs text-gray-400 mt-1">Máximo de 2000 caracteres.</p>
                </div>
                <div class="flex justify-end">
                    <button type="submit" wire:loading.attr="disabled" wire:target="saveAiPersona" class="ui-btn ui-btn-sm ui-btn-primary">
                        Salvar Personalidade Legada
                    </button>
                </div>
            </form>
        </section>
    @endif
</div>
