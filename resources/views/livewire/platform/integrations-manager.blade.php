@php
    $input = 'w-full px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-sm text-gray-200 focus:outline-none focus:border-green-500';
    $riskLabels = [
        'read_only' => 'Somente leitura',
        'write_safe' => 'Escrita segura (idempotente)',
        'write_critical' => 'Escrita crítica (exige aprovação)',
    ];
    $approvalLabels = [
        'pending' => 'Pendente',
        'approved' => 'Aprovada',
        'rejected' => 'Rejeitada',
        'expired' => 'Expirada',
        'executed' => 'Executada',
    ];
@endphp

<div class="space-y-6">
    @if ($feedback !== '')
        <div class="px-4 py-3 rounded-xl bg-emerald-500/10 border border-emerald-500/30 text-emerald-300 text-sm">
            {{ $feedback }}
        </div>
    @endif
    @error('feedback')
        <div class="px-4 py-3 rounded-xl bg-red-500/10 border border-red-500/30 text-red-300 text-sm">
            {{ $message }}
        </div>
    @enderror

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-4">
            <h2 class="text-sm font-semibold text-white">Integrações HTTP ({{ $integrations->count() }})</h2>
            <div class="space-y-2">
                @forelse ($integrations as $int)
                    <div wire:key="int-{{ $int->id }}" class="p-3 rounded-xl border border-gray-800 flex flex-wrap items-center justify-between gap-2 text-xs">
                        <div class="min-w-0">
                            <p class="text-sm font-medium text-white truncate">{{ $int->nome }} <span class="text-xs text-gray-400">({{ $int->ativo ? 'Ativa' : 'Pausada' }})</span></p>
                            <p class="text-gray-400 truncate">{{ $int->base_url }} · {{ $int->auth_type }}</p>
                        </div>
                        @if ($canAdmin)
                            <div class="flex gap-2">
                                <button type="button" wire:click="testIntegration({{ $int->id }})" wire:loading.attr="disabled"
                                        class="px-3 py-1.5 rounded-lg bg-gray-800 hover:bg-gray-700 text-gray-200">
                                    Testar
                                </button>
                                <button type="button" wire:click="toggleIntegration({{ $int->id }})"
                                        @if ($int->ativo) wire:confirm="Pausar a integração '{{ $int->nome }}'?" @endif
                                        class="px-3 py-1.5 rounded-lg bg-gray-800 hover:bg-gray-700 text-amber-300">
                                    {{ $int->ativo ? 'Pausar' : 'Ativar' }}
                                </button>
                            </div>
                        @endif
                    </div>
                @empty
                    <p class="text-xs text-gray-400">Nenhuma integração cadastrada.</p>
                @endforelse
            </div>

            @if ($canAdmin)
                <form wire:submit="createIntegration" class="pt-4 border-t border-gray-800 space-y-3">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Nova Integração</h3>
                    <div>
                        <label for="int-nome" class="block text-xs text-gray-400 mb-1">Nome da integração</label>
                        <input id="int-nome" type="text" wire:model="intNome" placeholder="Ex.: ERP Estoque" class="{{ $input }}">
                    </div>
                    <div>
                        <label for="int-url" class="block text-xs text-gray-400 mb-1">URL base (HTTPS obrigatório)</label>
                        <input id="int-url" type="url" wire:model="intBaseUrl" placeholder="https://api.cliente.example" class="{{ $input }}">
                        @error('intBaseUrl') <p class="text-xs text-red-400 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label for="int-auth" class="block text-xs text-gray-400 mb-1">Autenticação</label>
                            <select id="int-auth" wire:model.live="intAuthType" class="{{ $input }}">
                                <option value="none">Sem autenticação</option>
                                <option value="bearer">Bearer Token</option>
                                <option value="api_key">API Key (Header)</option>
                            </select>
                        </div>
                        <div>
                            <label for="int-health" class="block text-xs text-gray-400 mb-1">Rota de healthcheck</label>
                            <input id="int-health" type="text" wire:model="intHealthPath" placeholder="/health" class="{{ $input }}">
                        </div>
                    </div>
                    @if ($intAuthType === 'api_key')
                        <div>
                            <label for="int-header" class="block text-xs text-gray-400 mb-1">Nome do Header</label>
                            <input id="int-header" type="text" wire:model="intAuthHeader" placeholder="X-API-Key" class="{{ $input }}">
                        </div>
                    @endif
                    @if ($intAuthType !== 'none')
                        <div>
                            <label for="int-secret" class="block text-xs text-gray-400 mb-1">Token / Chave (armazenado criptografado)</label>
                            <input id="int-secret" type="password" wire:model="intSecretToken" placeholder="••••••••" class="{{ $input }}">
                        </div>
                    @endif
                    <button type="submit" wire:loading.attr="disabled" class="w-full py-2 rounded-xl bg-green-600 hover:bg-green-500 text-white text-sm font-medium">
                        Salvar Integração
                    </button>
                </form>
            @endif
        </section>

        <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-4">
            <h2 class="text-sm font-semibold text-white">Ferramentas ({{ $tools->count() }})</h2>
            <div class="space-y-2">
                @forelse ($tools as $tool)
                    <div wire:key="tool-{{ $tool->id }}" class="p-3 rounded-xl border border-gray-800 flex items-center justify-between gap-2 text-xs">
                        <div class="min-w-0">
                            <p class="text-sm font-medium text-white truncate">{{ $tool->name }} <span class="text-gray-400">({{ $riskLabels[$tool->risk] ?? $tool->risk }})</span></p>
                            <p class="text-gray-400">{{ $tool->description }} · {{ $tool->ativo ? 'Ativa' : 'Pausada' }}</p>
                        </div>
                        @if ($canAdmin)
                            <button type="button" wire:click="toggleTool({{ $tool->id }})"
                                    @if ($tool->ativo) wire:confirm="Pausar a ferramenta '{{ $tool->name }}'?" @endif
                                    class="shrink-0 px-3 py-1.5 rounded-lg bg-gray-800 hover:bg-gray-700 text-gray-200">
                                {{ $tool->ativo ? 'Pausar' : 'Ativar' }}
                            </button>
                        @endif
                    </div>
                @empty
                    <p class="text-xs text-gray-400">Nenhuma ferramenta registrada.</p>
                @endforelse
            </div>

            @if ($canAdmin)
                <form wire:submit="registerTool" class="pt-4 border-t border-gray-800 space-y-3">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Registrar Ferramenta</h3>
                    <div>
                        <label for="tool-name" class="block text-xs text-gray-400 mb-1">Nome técnico (snake_case)</label>
                        <input id="tool-name" type="text" wire:model="toolName" placeholder="ex.: consultar_estoque" class="{{ $input }}">
                        @error('toolName') <p class="text-xs text-red-400 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="tool-desc" class="block text-xs text-gray-400 mb-1">Descrição para o agente</label>
                        <input id="tool-desc" type="text" wire:model="toolDescription" placeholder="Consulta disponibilidade de um SKU no ERP" class="{{ $input }}">
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label for="tool-handler" class="block text-xs text-gray-400 mb-1">Tipo de execução</label>
                            <select id="tool-handler" wire:model.live="toolHandlerType" class="{{ $input }}">
                                <option value="internal">Interna (CRM / Handoff)</option>
                                <option value="http">HTTP (Integração externa)</option>
                            </select>
                        </div>
                        <div>
                            <label for="tool-risk" class="block text-xs text-gray-400 mb-1">Política de risco</label>
                            <select id="tool-risk" wire:model="toolRisk" class="{{ $input }}">
                                <option value="read_only">Somente leitura</option>
                                <option value="write_safe">Escrita segura</option>
                                <option value="write_critical">Escrita crítica (aprovação)</option>
                            </select>
                        </div>
                    </div>
                    @if ($toolHandlerType === 'http')
                        <div class="grid grid-cols-1 md:grid-cols-3 gap-2">
                            <div>
                                <label for="tool-int" class="block text-xs text-gray-400 mb-1">Integração</label>
                                <select id="tool-int" wire:model="toolIntegrationId" class="{{ $input }}">
                                    <option value="">Selecione...</option>
                                    @foreach ($integrations as $int)
                                        <option value="{{ $int->id }}">{{ $int->nome }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label for="tool-method" class="block text-xs text-gray-400 mb-1">Método</label>
                                <select id="tool-method" wire:model="toolHttpMethod" class="{{ $input }}">
                                    <option value="GET">GET</option>
                                    <option value="POST">POST</option>
                                    <option value="PUT">PUT</option>
                                    <option value="PATCH">PATCH</option>
                                    <option value="DELETE">DELETE</option>
                                </select>
                            </div>
                            <div>
                                <label for="tool-path" class="block text-xs text-gray-400 mb-1">Caminho (path)</label>
                                <input id="tool-path" type="text" wire:model="toolHttpPath" placeholder="/products/stock" class="{{ $input }}">
                            </div>
                        </div>
                    @else
                        <div>
                            <label for="tool-internal-action" class="block text-xs text-gray-400 mb-1">Ação interna</label>
                            <select id="tool-internal-action" wire:model="toolInternalAction" class="{{ $input }}">
                                <option value="search_contacts">search_contacts (Buscar contatos)</option>
                                <option value="create_lead">create_lead (Criar lead)</option>
                                <option value="handoff">handoff (Transferir para humano)</option>
                            </select>
                        </div>
                    @endif
                    <div>
                        <label for="tool-schema" class="block text-xs text-gray-400 mb-1">JSON Schema de entrada</label>
                        <textarea id="tool-schema" rows="2" wire:model="toolInputSchemaJson" class="{{ $input }} font-mono text-xs"></textarea>
                        @error('toolInputSchemaJson') <p class="text-xs text-red-400 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <button type="submit" wire:loading.attr="disabled" class="w-full py-2 rounded-xl bg-green-600 hover:bg-green-500 text-white text-sm font-medium">
                        Registrar Ferramenta
                    </button>
                </form>

                @if ($agents->isNotEmpty() && $tools->isNotEmpty())
                    <form wire:submit="attachTool" class="pt-4 border-t border-gray-800 space-y-2">
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Vincular Ferramenta a Agente</h3>
                        <div class="flex flex-wrap gap-2">
                            <select aria-label="Selecionar agente" wire:model="attachAgentId" class="flex-1 min-w-[140px] px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-xs text-gray-200">
                                <option value="">Agente...</option>
                                @foreach ($agents as $a) <option value="{{ $a->id }}">{{ $a->nome }}</option> @endforeach
                            </select>
                            <select aria-label="Selecionar ferramenta" wire:model="attachToolId" class="flex-1 min-w-[140px] px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-xs text-gray-200">
                                <option value="">Ferramenta...</option>
                                @foreach ($tools as $t) <option value="{{ $t->id }}">{{ $t->name }}</option> @endforeach
                            </select>
                            <button type="submit" class="px-4 py-2 rounded-xl bg-gray-800 hover:bg-gray-700 text-xs text-white border border-gray-700">Vincular</button>
                        </div>
                    </form>
                @endif

                @if ($bindings->isNotEmpty())
                    <div class="pt-3 border-t border-gray-800 space-y-1.5">
                        <p class="text-xs font-semibold uppercase tracking-wider text-gray-400">Vínculos Ativos</p>
                        @foreach ($bindings as $b)
                            <div wire:key="bind-{{ $b->agent_id }}-{{ $b->tool_id }}" class="flex items-center justify-between text-xs py-1">
                                <span class="text-gray-300">{{ $b->agent_nome }} → <strong class="text-white">{{ $b->tool_name }}</strong></span>
                                <button type="button" wire:click="detachTool({{ $b->agent_id }}, {{ $b->tool_id }})"
                                        wire:confirm="Desvincular '{{ $b->tool_name }}' de '{{ $b->agent_nome }}'?"
                                        class="px-2.5 py-1 rounded-lg bg-red-600/20 text-red-300 hover:bg-red-600/30">
                                    Desvincular
                                </button>
                            </div>
                        @endforeach
                    </div>
                @endif
            @endif
        </section>
    </div>

    <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-3">
        <h2 class="text-sm font-semibold text-white">Aprovações de Ações Críticas ({{ $approvals->count() }})</h2>
        @forelse ($approvals as $ap)
            <div wire:key="approval-{{ $ap->id }}" class="p-3 rounded-xl border border-gray-800 flex flex-wrap items-center justify-between gap-2 text-xs">
                <div>
                    <p class="text-white font-medium">#{{ $ap->id }} · {{ $approvalLabels[$ap->status] ?? $ap->status }}</p>
                    <p class="text-gray-400">Expira em: {{ $ap->expires_at?->format('d/m/Y H:i') ?? '—' }}</p>
                </div>
                @if ($canAdmin && $ap->status === 'pending')
                    <div class="flex gap-2">
                        <button type="button" wire:click="approveRequest({{ $ap->id }})" class="px-3 py-1.5 rounded-lg bg-green-600 hover:bg-green-500 text-white">Aprovar</button>
                        <button type="button" wire:click="rejectRequest({{ $ap->id }})" wire:confirm="Rejeitar esta solicitação crítica?" class="px-3 py-1.5 rounded-lg bg-red-600 hover:bg-red-500 text-white">Rejeitar</button>
                    </div>
                @elseif ($canAdmin && $ap->status === 'approved')
                    <div class="flex gap-2">
                        <button type="button" wire:click="executeApprovedRequest({{ $ap->id }})" wire:loading.attr="disabled" wire:confirm="Executar a ação crítica aprovada agora?" class="px-3 py-1.5 rounded-lg bg-indigo-600 hover:bg-indigo-500 text-white">Executar Aprovada</button>
                    </div>
                @endif
            </div>
        @empty
            <p class="text-xs text-gray-400">Nenhuma solicitação de aprovação registrada.</p>
        @endforelse
    </section>

    <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-3">
        <h2 class="text-sm font-semibold text-white">Execuções Ambíguas — Reconciliação ({{ $ambiguousRuns->count() }})</h2>
        @forelse ($ambiguousRuns as $run)
            <div wire:key="ambiguous-{{ $run->id }}" class="p-3 rounded-xl border border-amber-500/30 bg-amber-500/5 flex flex-wrap items-center justify-between gap-2 text-xs">
                <div>
                    <p class="text-white font-medium">ToolRun #{{ $run->id }} · {{ $run->tool_name }}</p>
                    <p class="text-gray-400">Chave: {{ $run->idempotency_key ?? '—' }} · Erro: {{ $run->erro ?? 'falha ambígua' }}</p>
                </div>
                @if ($canAdmin)
                    <div class="flex gap-2">
                        <button type="button" wire:click="reconcileToolRun({{ $run->id }}, 'succeeded')" wire:confirm="Confirmar que a ação externa foi concluída com sucesso (bloqueia retentativas)?" class="px-3 py-1.5 rounded-lg bg-green-600 hover:bg-green-500 text-white">Confirmar Sucesso</button>
                        <button type="button" wire:click="reconcileToolRun({{ $run->id }}, 'failed')" wire:confirm="Marcar como falha confirmada e liberar a chave de idempotência para nova tentativa?" class="px-3 py-1.5 rounded-lg bg-red-600 hover:bg-red-500 text-white">Marcar Falha</button>
                    </div>
                @endif
            </div>
        @empty
            <p class="text-xs text-gray-400">Nenhuma execução ambígua pendente de reconciliação.</p>
        @endforelse
    </section>
</div>
