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
    $publishedVersion = $selected?->publishedVersion();
@endphp

<div class="space-y-6">
    @if ($feedback !== '')
        <div class="ui-alert ui-alert-success" role="status" aria-live="polite">
            {{ $feedback }}
        </div>
    @endif

    {{-- Clean Engine Status Bar --}}
    <section class="ui-card flex flex-wrap items-center justify-between gap-4">
        <div class="space-y-1">
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="text-sm font-semibold text-white">{{ __('Motor de Agentes Configuráveis') }}</h2>
                <span class="ui-badge {{ $empresa->agent_engine_ativo ? 'ui-badge-green' : 'ui-badge-neutral' }}">
                    {{ $empresa->agent_engine_ativo ? 'Ativo nesta empresa' : 'Usando Bot Legado' }}
                </span>
                @if (!$globalEnabled)
                    <span class="ui-badge ui-badge-amber">Flag global desligada (AGENT_ENGINE_ENABLED)</span>
                @endif
            </div>
            <p class="text-xs text-gray-400">
                Quando ativo, as conversas de atendimento desta empresa usam o agente publicado abaixo (com fallback seguro se houver erro).
            </p>
        </div>
        @if ($canAdmin)
            <div class="flex flex-wrap items-center gap-2">
                <button type="button" wire:click="toggleEngine" wire:loading.attr="disabled"
                        wire:confirm="{{ $empresa->agent_engine_ativo ? 'Desativar o Motor de Agentes e voltar para o Bot Legado?' : 'Ativar o Motor de Agentes para esta empresa?' }}"
                        class="ui-btn ui-btn-sm {{ $empresa->agent_engine_ativo ? 'ui-btn-secondary text-amber-300' : 'ui-btn-primary' }}">
                    {{ $empresa->agent_engine_ativo ? 'Voltar para Bot Legado' : 'Ativar Motor de Agentes' }}
                </button>
                <button type="button" wire:click="openCreatePanel" class="ui-btn ui-btn-sm ui-btn-accent">
                    + Novo Agente
                </button>
            </div>
        @endif
    </section>

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
        {{-- Left Column: Agent List --}}
        <section class="ui-card lg:col-span-4 space-y-4">
            <div class="flex items-center justify-between gap-2">
                <h3 class="text-sm font-semibold text-white">Agentes ({{ $agents->count() }})</h3>
                @if ($canAdmin)
                    <button type="button" wire:click="createFromLegacy" wire:loading.attr="disabled"
                            class="text-xs text-gray-400 hover:text-white transition-colors">
                        Clonar do legado
                    </button>
                @endif
            </div>

            <div class="space-y-2">
                @forelse ($agents as $agent)
                    @php $isSelected = !$showCreatePanel && $selectedAgentId === $agent->id; @endphp
                    <div wire:key="agent-{{ $agent->id }}"
                         class="p-3 rounded-xl border transition-colors {{ $isSelected ? 'border-violet-500/60 bg-violet-500/10' : 'border-gray-800 bg-gray-950/40 hover:border-gray-700' }} flex items-center justify-between gap-2">
                        <button type="button" wire:click="selectAgent({{ $agent->id }})" class="text-left flex-1 min-w-0 space-y-1">
                            <div class="flex items-center gap-2">
                                <p class="text-sm font-semibold text-white truncate">{{ $agent->nome }}</p>
                                @if ($agent->published_version_id)
                                    <span class="w-2 h-2 rounded-full bg-emerald-400 shrink-0" title="Publicado"></span>
                                @else
                                    <span class="w-2 h-2 rounded-full bg-amber-400 shrink-0" title="Somente rascunho"></span>
                                @endif
                            </div>
                            <p class="text-xs text-gray-400">
                                {{ $tipoLabels[$agent->tipo] ?? $agent->tipo }} ·
                                {{ $agent->ativo ? __('Ativo') : __('Pausado') }}
                                @if (($openChats[$agent->id] ?? 0) > 0)
                                    · {{ $openChats[$agent->id] }} {{ $openChats[$agent->id] === 1 ? 'conversa aberta' : 'conversas abertas' }}
                                @endif
                            </p>
                        </button>
                        @if ($canAdmin)
                            <button type="button" wire:click="toggleActive({{ $agent->id }})"
                                    @if ($agent->ativo) wire:confirm="Pausar o agente '{{ $agent->nome }}'?" @endif
                                    class="ui-btn ui-btn-sm ui-btn-secondary shrink-0">
                                {{ $agent->ativo ? 'Pausar' : 'Ativar' }}
                            </button>
                        @endif
                    </div>
                @empty
                    <div class="p-4 rounded-xl border border-dashed border-gray-800 text-center space-y-2">
                        <p class="text-xs text-gray-300">{{ __('Nenhum agente criado ainda.') }}</p>
                        <p class="text-[11px] text-gray-400">Use um modelo pronto ao lado para criar e publicar em 1 clique.</p>
                    </div>
                @endforelse
            </div>

            @if ($canAdmin && !$showCreatePanel)
                <button type="button" wire:click="openCreatePanel" class="ui-btn ui-btn-secondary w-full">
                    + Criar Novo Agente
                </button>
            @endif
        </section>

        {{-- Right Column: Create Panel OR Streamlined Editor --}}
        <section class="ui-card lg:col-span-8 space-y-5">
            @if ($showCreatePanel && $canAdmin)
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-800 pb-4">
                    <div>
                        <h3 class="text-base font-semibold text-white">Novo Agente para {{ $empresa->nome }}</h3>
                        <p class="text-xs text-gray-400 mt-0.5">Escolha um modelo pronto (opcional), ajuste as instruções e clique em Criar e Publicar.</p>
                    </div>
                    @if ($selected)
                        <button type="button" wire:click="closeCreatePanel" class="ui-btn ui-btn-sm ui-btn-ghost">
                            Cancelar
                        </button>
                    @endif
                </div>

                {{-- AI Text/Audio Agent Generator --}}
                <div class="p-4 rounded-xl border border-violet-500/30 bg-violet-500/5 space-y-3"
                     x-data="{
                         listening: false,
                         speechSupported: ('SpeechRecognition' in window || 'webkitSpeechRecognition' in window),
                         speechError: '',
                         rec: null,
                         toggleMic() {
                             if (!this.speechSupported) { this.speechError = 'Navegador sem ditado ao vivo; envie um áudio ou digite.'; return; }
                             if (this.listening && this.rec) { this.rec.stop(); this.listening = false; return; }
                             this.speechError = '';
                             const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
                             const r = new SR();
                             r.lang = 'pt-BR'; r.continuous = true; r.interimResults = false;
                             r.onresult = (e) => {
                                 let txt = '';
                                 for (let i = e.resultIndex; i < e.results.length; i++) if (e.results[i].isFinal) txt += e.results[i][0].transcript + ' ';
                                 if (txt.trim()) { const cur = $wire.get('aiAgentBriefing') || ''; $wire.set('aiAgentBriefing', (cur ? cur.trim() + ' ' : '') + txt.trim()); }
                             };
                             r.onerror = () => { this.listening = false; };
                             r.onend = () => { this.listening = false; };
                             this.rec = r; r.start(); this.listening = true;
                         }
                     }">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wider text-violet-300">Gerar Agente por Texto ou Áudio (IA)</p>
                            <p class="text-[11px] text-gray-400">Fale ou descreva o papel do agente e a IA monta e publica as instruções automaticamente.</p>
                        </div>
                        <div class="flex flex-wrap gap-1.5">
                            <button type="button" @click="toggleMic()" class="ui-btn ui-btn-sm" :class="listening ? 'ui-btn-danger' : 'ui-btn-accent'">
                                <span x-text="listening ? 'Parar Microfone' : 'Falar'"></span>
                            </button>
                            <label for="agent-ai-audio" class="ui-btn ui-btn-sm ui-btn-secondary cursor-pointer">
                                <span wire:loading.remove wire:target="aiAudioFile">Áudio</span>
                                <span wire:loading wire:target="aiAudioFile">...</span>
                                <input id="agent-ai-audio" type="file" wire:model="aiAudioFile" accept="audio/*,.ogg,.mp3,.wav,.m4a,.webm" class="sr-only">
                            </label>
                        </div>
                    </div>
                    <div>
                        <label for="agent-ai-briefing" class="sr-only">Descrição do agente por texto ou áudio</label>
                        <textarea id="agent-ai-briefing" rows="2" wire:model="aiAgentBriefing"
                                  placeholder="Ex.: Crie um agente vendedor simpático para tirar dúvidas sobre planos, perguntar porte da empresa e encaminhar orçamento ao consultor."
                                  class="{{ $input }}"
                                  @error('aiAgentBriefing') aria-invalid="true" aria-describedby="agent-ai-briefing-err" @enderror></textarea>
                        @error('aiAgentBriefing') <p id="agent-ai-briefing-err" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        <p x-show="speechError" x-cloak x-text="speechError" class="ui-error" role="alert"></p>
                    </div>
                    <div class="flex flex-wrap justify-end gap-2">
                        <button type="button" wire:click="generateDraftFromBriefing" wire:loading.attr="disabled" class="ui-btn ui-btn-sm ui-btn-secondary">
                            <span wire:loading.remove wire:target="generateDraftFromBriefing">Preencher Prévia</span>
                            <span wire:loading wire:target="generateDraftFromBriefing">Gerando...</span>
                        </button>
                        <button type="button" wire:click="generateAndPublishFromBriefing" wire:loading.attr="disabled" class="ui-btn ui-btn-sm ui-btn-primary">
                            <span wire:loading.remove wire:target="generateAndPublishFromBriefing">Gerar e Publicar Agora</span>
                            <span wire:loading wire:target="generateAndPublishFromBriefing">Publicando...</span>
                        </button>
                    </div>
                </div>

                {{-- 1-click starter presets --}}
                <div class="space-y-2">
                    <p class="text-xs font-medium text-gray-400">Começar com um modelo pronto:</p>
                    <div class="flex flex-wrap gap-2">
                        @foreach ($presets as $pKey => $pData)
                            <button type="button" wire:click="applyCreatePreset('{{ $pKey }}')"
                                    class="ui-btn ui-btn-sm ui-btn-secondary">
                                {{ $pData['label'] }}
                            </button>
                        @endforeach
                    </div>
                </div>

                <form wire:submit="createAndPublishAgent" class="space-y-4">
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label for="agent-new-name" class="ui-label">
                                {{ __('Nome do agente') }} <span class="ui-required">*</span>
                            </label>
                            <input id="agent-new-name" type="text" wire:model="novoNome"
                                   placeholder="{{ __('Ex.: Consultor Comercial') }}"
                                   class="{{ $input }}"
                                   @error('novoNome') aria-invalid="true" aria-describedby="agent-new-name-error" @enderror>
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
                            <label for="agent-new-objetivo" class="ui-label">Objetivo (opcional)</label>
                            <input id="agent-new-objetivo" type="text" wire:model="novoObjetivo"
                                   placeholder="Ex.: Tirar dúvidas e qualificar leads."
                                   class="{{ $input }}">
                        </div>
                        <div>
                            <label for="agent-new-tom" class="ui-label">Tom de voz (opcional)</label>
                            <input id="agent-new-tom" type="text" wire:model="novoTom"
                                   placeholder="Ex.: cordial e objetivo"
                                   class="{{ $input }}">
                        </div>
                        <div class="md:col-span-2">
                            <label for="agent-new-instructions" class="ui-label">
                                {{ __('Instruções iniciais') }} <span class="ui-required">*</span>
                            </label>
                            <textarea id="agent-new-instructions" rows="5" wire:model="novasInstrucoes"
                                      placeholder="{{ __('Descreva o papel e as regras do agente...') }}"
                                      class="{{ $input }}"
                                      @error('novasInstrucoes') aria-invalid="true" aria-describedby="agent-new-instructions-error" @enderror></textarea>
                            @error('novasInstrucoes') <p id="agent-new-instructions-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                            <p class="ui-hint">Bases de conhecimento ativas desta empresa serão vinculadas automaticamente.</p>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center justify-end gap-2 pt-3 border-t border-gray-800">
                        <button type="button" wire:click="createAgent" wire:loading.attr="disabled" class="ui-btn ui-btn-secondary">
                            Criar apenas como Rascunho
                        </button>
                        <button type="submit" wire:loading.attr="disabled" class="ui-btn ui-btn-primary">
                            <span wire:loading.remove wire:target="createAndPublishAgent">Criar e Publicar Agora</span>
                            <span wire:loading wire:target="createAndPublishAgent">Criando...</span>
                        </button>
                    </div>
                </form>
            @elseif ($selected)
                {{-- Header with 1-click Save & Publish --}}
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-800 pb-4">
                    <div class="space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <h3 class="text-base font-semibold text-white">{{ $selected->nome }}</h3>
                            @if ($publishedVersion)
                                <span class="ui-badge ui-badge-green">Publicado · v{{ $publishedVersion->versao }}</span>
                            @else
                                <span class="ui-badge ui-badge-amber">Sem versão publicada</span>
                            @endif
                        </div>
                        <p class="text-xs text-gray-400">Edite abaixo e clique em <strong>Salvar e Publicar</strong> para atualizar em 1 clique.</p>
                    </div>
                    @if ($canAdmin)
                        <div class="flex flex-wrap gap-2">
                            <button type="button" wire:click="saveDraft" wire:loading.attr="disabled" class="ui-btn ui-btn-sm ui-btn-secondary">
                                {{ __('Salvar Rascunho') }}
                            </button>
                            <button type="button" wire:click="saveAndPublish" wire:loading.attr="disabled" class="ui-btn ui-btn-sm ui-btn-primary">
                                <span wire:loading.remove wire:target="saveAndPublish">Salvar e Publicar</span>
                                <span wire:loading wire:target="saveAndPublish">Publicando...</span>
                            </button>
                        </div>
                    @endif
                </div>

                {{-- Essential fields --}}
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label for="agent-nome" class="ui-label">Nome do agente</label>
                        <input id="agent-nome" type="text" wire:model="agentNome" class="{{ $input }}"
                               @error('agentNome') aria-invalid="true" aria-describedby="agent-nome-error" @enderror>
                        @error('agentNome') <p id="agent-nome-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="agent-tom" class="ui-label">{{ __('Tom de voz') }}</label>
                        <input id="agent-tom" type="text" wire:model="tom" placeholder="Ex.: cordial, direto e consultivo" class="{{ $input }}">
                    </div>
                    <div class="md:col-span-2">
                        <label for="agent-objetivo" class="ui-label">{{ __('Objetivo') }}</label>
                        <input id="agent-objetivo" type="text" wire:model="objetivo" placeholder="O que este agente deve alcançar na conversa?" class="{{ $input }}">
                    </div>
                    <div class="md:col-span-2">
                        <label for="agent-instrucoes" class="ui-label">{{ __('Instruções') }} (Prompt principal)</label>
                        <textarea id="agent-instrucoes" rows="5" wire:model="instrucoes" class="{{ $input }}"
                                  @error('instrucoes') aria-invalid="true" aria-describedby="agent-instrucoes-error" @enderror></textarea>
                        @error('instrucoes') <p id="agent-instrucoes-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="agent-tier" class="ui-label">Modelo Anthropic (Custo vs Qualidade)</label>
                        <select id="agent-tier" wire:model="tier" class="{{ $input }}">
                            <option value="quality">Sonnet 5.5 — Alta qualidade (US$ 2 / US$ 10 por 1M tokens)</option>
                            <option value="fast">Haiku 4.5 — Rápido e econômico (US$ 1 / US$ 5 por 1M tokens)</option>
                        </select>
                    </div>
                    <div>
                        <label for="agent-idioma" class="ui-label">{{ __('Idioma') }}</label>
                        <select id="agent-idioma" wire:model="idioma" class="{{ $input }}">
                            <option value="pt_BR">Português (BR)</option>
                            <option value="es">Espanhol</option>
                        </select>
                    </div>
                </div>

                <div class="flex flex-wrap gap-6 text-xs text-gray-200 pt-1">
                    <label class="flex items-center gap-2 cursor-pointer">
                        <input type="checkbox" wire:model="catalogo">
                        {{ __('Incluir catálogo de produtos') }}
                    </label>
                    <label class="flex items-center gap-2 cursor-pointer">
                        <input type="checkbox" wire:model="handoff">
                        {{ __('Permitir transferir para humano (handoff)') }}
                    </label>
                </div>

                {{-- Connections: Knowledge + External Tools + Delegates --}}
                <div class="p-4 rounded-xl border border-gray-800 bg-gray-950/40 space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-300">Conexões &amp; Fontes Externas</h4>
                        <a href="{{ route('admin.tenants.studio', ['empresa' => $empresa->id, 'tab' => 'integracoes']) }}"
                           class="text-xs text-violet-300 hover:underline">
                            Gerenciar integrações HTTP →
                        </a>
                    </div>

                    @if ($availableBases->isNotEmpty())
                        <div>
                            <p class="text-xs text-gray-400 mb-2">{{ __('Bases de conhecimento') }}</p>
                            <div class="flex flex-wrap gap-2">
                                @foreach ($availableBases as $kb)
                                    <label class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-gray-800 bg-gray-900 text-xs text-gray-200 cursor-pointer hover:border-gray-700">
                                        <input type="checkbox" value="{{ $kb->id }}" wire:model="baseConhecimentoIds">
                                        {{ $kb->nome }}
                                    </label>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    <div>
                        <p class="text-xs text-gray-400 mb-2">
                            {{ __('Ferramentas autorizadas') }}
                            <span class="text-[11px] text-gray-500">(ao marcar e salvar, autoriza automaticamente no motor e ajusta limites)</span>
                        </p>
                        @if ($availableTools->isNotEmpty())
                            <div class="flex flex-wrap gap-2">
                                @foreach ($availableTools as $tool)
                                    <label class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-gray-800 bg-gray-900 text-xs text-gray-200 cursor-pointer hover:border-gray-700">
                                        <input type="checkbox" value="{{ $tool->name }}" wire:model="ferramentas">
                                        <span class="font-mono">{{ $tool->name }}</span>
                                    </label>
                                @endforeach
                            </div>
                        @else
                            <p class="text-xs text-gray-500">Nenhuma ferramenta cadastrada para esta empresa ainda.</p>
                        @endif
                    </div>

                    @if ($availableDelegates->isNotEmpty())
                        <div>
                            <p class="text-xs text-gray-400 mb-2">{{ __('Especialistas delegáveis') }}</p>
                            <div class="flex flex-wrap gap-2">
                                @foreach ($availableDelegates as $del)
                                    <label class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-gray-800 bg-gray-900 text-xs text-gray-200 cursor-pointer hover:border-gray-700">
                                        <input type="checkbox" value="{{ $del->id }}" wire:model="delegadosPermitidos">
                                        {{ $del->nome }} (#{{ $del->id }})
                                    </label>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>

                {{-- Shadow Mode Simulator --}}
                <div class="p-4 rounded-xl border border-indigo-500/25 bg-indigo-500/5 space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h4 class="text-xs font-semibold uppercase tracking-wider text-indigo-300">{{ __('Simulador Shadow Mode (sem envio externo)') }}</h4>
                            <p class="text-[11px] text-gray-400">Teste a resposta deste agente antes de ativar no WhatsApp real.</p>
                        </div>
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
                                class="ui-btn ui-btn-sm ui-btn-accent">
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
                                <span>{{ __('Latência:') }} <strong class="text-gray-200 tabular-nums">{{ $simResultado['latencia_ms'] }}ms</strong></span>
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

                {{-- Advanced settings, Version history & Recent runs (collapsible for clean UI) --}}
                <details class="ui-collapsible">
                    <summary>
                        <span>Configurações Avançadas, Versões ({{ $versions->count() }}) &amp; Execuções ({{ $recentRuns->count() }})</span>
                        <svg class="ui-chevron" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                        </svg>
                    </summary>
                    <div class="px-4 pb-4 pt-3 border-t border-gray-800 space-y-5">
                        <div class="grid grid-cols-2 sm:grid-cols-5 gap-3">
                            <div>
                                <label for="agent-max-chars" class="ui-label text-xs">Máx. caracteres</label>
                                <input id="agent-max-chars" type="number" wire:model="maxCaracteres" min="80" max="1000" class="ui-control ui-control-sm">
                            </div>
                            <div>
                                <label for="agent-max-steps" class="ui-label text-xs">Passos máx.</label>
                                <input id="agent-max-steps" type="number" wire:model="maxSteps" min="1" max="8" class="ui-control ui-control-sm">
                            </div>
                            <div>
                                <label for="agent-max-tools" class="ui-label text-xs">Chamadas tool</label>
                                <input id="agent-max-tools" type="number" wire:model="maxToolCalls" min="0" max="5" class="ui-control ui-control-sm">
                            </div>
                            <div>
                                <label for="agent-max-delegations" class="ui-label text-xs">Delegações</label>
                                <input id="agent-max-delegations" type="number" wire:model="maxDelegations" min="0" max="3" class="ui-control ui-control-sm">
                            </div>
                            <div>
                                <label for="agent-timeout" class="ui-label text-xs">Timeout (s)</label>
                                <input id="agent-timeout" type="number" wire:model="timeoutSeconds" min="10" max="120" class="ui-control ui-control-sm">
                            </div>
                        </div>

                        <div class="pt-3 border-t border-gray-800 flex flex-wrap items-center justify-between gap-2 text-xs">
                            <span class="text-gray-400">
                                Adaptador de Prospecção — Global: <strong class="text-gray-200">{{ $prospectingGlobalEnabled ? 'ATIVA' : 'DESLIGADA' }}</strong> ·
                                Tenant: <strong class="text-gray-200">{{ $empresa->agent_prospecting_ativo ? 'ADAPTADOR' : 'LEGADO' }}</strong>
                            </span>
                            @if ($canAdmin)
                                <button type="button" wire:click="toggleProspectingAdapter" wire:loading.attr="disabled"
                                        class="ui-btn ui-btn-sm ui-btn-secondary">
                                    {{ $empresa->agent_prospecting_ativo ? 'Prospecção: Voltar ao Legado' : 'Ativar Adaptador Prospecção' }}
                                </button>
                            @endif
                        </div>

                        <div class="pt-3 border-t border-gray-800 space-y-2">
                            <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-400">{{ __('Histórico de Versões') }}</h4>
                            @foreach ($versions as $v)
                                <div wire:key="version-{{ $v->id }}" class="flex items-center justify-between text-xs py-1.5 border-b border-gray-800/60">
                                    <span class="text-gray-200">
                                        v{{ $v->versao }} · <strong>{{ $statusLabels[$v->status] ?? $v->status }}</strong>
                                    </span>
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

                        <div class="pt-3 border-t border-gray-800 space-y-2">
                            <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Execuções Recentes ({{ $recentRuns->count() }})</h4>
                            @forelse ($recentRuns as $run)
                                <div wire:key="arun-{{ $run->id }}" class="flex flex-wrap items-center justify-between gap-2 text-xs py-1.5 border-b border-gray-800/60">
                                    <span class="text-gray-200">
                                        #{{ $run->id }} · <strong>{{ $statusLabels[$run->status] ?? $run->status }}</strong>
                                        @if ($run->handoff) · <span class="text-amber-300">Handoff</span> @endif
                                        @if ($run->latencia_ms !== null) · <span class="tabular-nums">{{ $run->latencia_ms }}ms</span> @endif
                                        @if ((float) ($run->custo_usd ?? 0) > 0) · <span class="text-violet-300 tabular-nums">US$ {{ number_format((float) $run->custo_usd, 5, ',', '.') }}</span> @endif
                                        @if ($run->erro) · <span class="text-red-400">{{ $run->erro }}</span> @endif
                                    </span>
                                    <span class="text-gray-400 tabular-nums">{{ $run->created_at?->format('d/m H:i') }}</span>
                                </div>
                            @empty
                                <p class="text-xs text-gray-400">{{ __('Nenhuma execução real registrada para este agente ainda.') }}</p>
                            @endforelse
                        </div>
                    </div>
                </details>
            @else
                <p class="text-sm text-gray-400">{{ __('Selecione ou crie um agente para editar sua configuração.') }}</p>
            @endif
        </section>
    </div>

    @if ($canAdmin)
        <details class="ui-collapsible">
            <summary>
                <span>Personalidade da IA (Bot Legado / Fallback)</span>
                <svg class="ui-chevron" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                </svg>
            </summary>
            <div class="px-4 pb-4 pt-2 border-t border-gray-800 space-y-3">
                <p class="text-xs text-gray-400">
                    Instruções usadas quando o Motor de Agentes Configuráveis está desativado ou entra em fallback para esta empresa.
                </p>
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
            </div>
        </details>
    @endif
</div>
