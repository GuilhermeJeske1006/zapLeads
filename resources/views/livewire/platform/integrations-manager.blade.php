@php
    $input = 'ui-control';
    $riskLabels = [
        'read_only' => __('Somente leitura'),
        'write_safe' => __('Escrita segura (idempotente)'),
        'write_critical' => __('Escrita crítica (exige aprovação)'),
    ];
    $policyLabels = [
        'auto' => __('Agente executa'),
        'aprovacao' => __('Pede aprovação'),
        'proibida' => __('Proibida ao agente'),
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
        <div class="ui-alert ui-alert-success" role="status">
            {{ $feedback }}
        </div>
    @endif
    @error('feedback')
        <div class="ui-alert ui-alert-error" role="alert">
            {{ $message }}
        </div>
    @enderror
    @error('acao')
        <div class="ui-alert ui-alert-error" role="alert">{{ $message }}</div>
    @enderror

    {{-- Company-specific Anthropic API Key (platform key used strictly as fallback) --}}
    <section class="ui-card border-violet-500/30 space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <h2 class="text-sm font-semibold text-white">Chave da API Anthropic (Claude) — {{ $empresa->nome }}</h2>
                <p class="text-xs text-gray-400 mt-0.5">
                    Cada empresa usa sua própria chave criptografada. A chave da plataforma entra apenas como fallback quando este campo está vazio.
                </p>
            </div>
            @if ($hasCustomAnthropicKey)
                <span class="ui-badge ui-badge-green font-mono">Chave própria: {{ $maskedAnthropicKey }}</span>
            @elseif ($hasFallbackAnthropicKey)
                <span class="ui-badge ui-badge-neutral">Usando fallback da plataforma</span>
            @else
                <span class="ui-badge ui-badge-amber">Sem chave (nem empresa nem fallback)</span>
            @endif
        </div>

        @if ($canAdmin)
            <form wire:submit="saveAnthropicApiKey" class="flex flex-col sm:flex-row items-stretch sm:items-end gap-3">
                <div class="flex-1 min-w-0">
                    <label for="empresa-anthropic-key" class="ui-label">
                        {{ $hasCustomAnthropicKey ? 'Substituir chave da API Anthropic' : 'Definir chave da API Anthropic da empresa' }}
                    </label>
                    <input id="empresa-anthropic-key" type="password"
                           autocomplete="new-password" data-lpignore="true" data-1p-ignore="true" data-bwignore="true" spellcheck="false"
                           wire:model="anthropicApiKey"
                           placeholder="sk-ant-..." class="{{ $input }}"
                           @error('anthropicApiKey') aria-invalid="true" aria-describedby="empresa-anthropic-key-error" @enderror>
                    @error('anthropicApiKey') <p id="empresa-anthropic-key-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                </div>
                <div class="flex flex-wrap items-center gap-2 shrink-0">
                    <button type="submit" wire:loading.attr="disabled" class="ui-btn ui-btn-primary">
                        Salvar Chave
                    </button>
                    @if ($hasCustomAnthropicKey)
                        <button type="button" wire:click="clearAnthropicApiKey"
                                wire:confirm="Remover a chave própria de '{{ $empresa->nome }}' e voltar para o fallback da plataforma?"
                                class="ui-btn ui-btn-danger-soft">
                            Usar Fallback
                        </button>
                    @endif
                </div>
            </form>
        @endif
    </section>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <section class="ui-card space-y-4">
            <h2 class="text-sm font-semibold text-white">Integrações HTTP ({{ $integrations->count() }})</h2>
            <div class="space-y-2">
                @forelse ($integrations as $int)
                    @php $missingCredentials = $int->auth_type !== \App\Models\Integration::AUTH_NONE && !$int->getRawOriginal('credentials_encrypted'); @endphp
                    <div wire:key="int-{{ $int->id }}" class="p-3 rounded-xl border border-gray-800 flex flex-wrap items-center justify-between gap-2 text-xs">
                        <div class="min-w-0">
                            <p class="text-sm font-medium text-white truncate">{{ $int->nome }} <span class="text-xs text-gray-400">({{ $int->ativo ? 'Ativa' : 'Pausada' }})</span></p>
                            <p class="text-gray-400 truncate">{{ $int->base_url }} · {{ $int->auth_type }}</p>
                            @if ($missingCredentials)
                                <p class="mt-1 text-amber-300">Credenciais pendentes. Edite a conexão antes de testar.</p>
                            @else
                                <p class="mt-1 text-gray-300">{{ $int->last_tested_at ? ($int->last_test_ok ? 'Conexão verificada' : 'Falha na conexão') . ' · ' . $int->last_tested_at->format('d/m/Y H:i') : 'Teste pendente' }}</p>
                            @endif
                        </div>
                        @if ($canAdmin)
                            <div class="flex flex-wrap gap-2">
                                <button type="button" @disabled($missingCredentials) wire:click="testIntegration({{ $int->id }})" wire:loading.attr="disabled"
                                        class="ui-btn ui-btn-sm ui-btn-secondary">
                                    {{ __('Testar') }}
                                </button>
                                <button type="button" wire:click="editIntegration({{ $int->id }})"
                                        aria-label="Editar a integração {{ $int->nome }}"
                                        class="ui-btn ui-btn-sm ui-btn-secondary">
                                    {{ __('Editar') }}
                                </button>
                                <button type="button" wire:click="toggleIntegration({{ $int->id }})" @disabled(!$int->ativo && ($missingCredentials || !$int->last_test_ok))
                                        @if ($int->ativo) wire:confirm="Pausar a integração '{{ $int->nome }}'?" @endif
                                        class="ui-btn ui-btn-sm ui-btn-secondary text-amber-300">
                                    {{ $int->ativo ? 'Pausar' : 'Ativar' }}
                                </button>
                                @unless ($int->ativo)
                                    <button type="button" wire:click="deleteIntegration({{ $int->id }})" wire:loading.attr="disabled"
                                            wire:confirm="Excluir a integração '{{ $int->nome }}', suas credenciais e as ferramentas ligadas a ela? Esta ação não pode ser desfeita."
                                            aria-label="Excluir a integração {{ $int->nome }}"
                                            class="ui-btn ui-btn-sm ui-btn-danger-soft">
                                        {{ __('Excluir') }}
                                    </button>
                                @endunless
                            </div>
                        @endif
                    </div>
                @empty
                    <p class="text-xs text-gray-400">{{ __('Nenhuma integração cadastrada.') }}</p>
                @endforelse
            </div>

            @if ($canAdmin)
                @if ($editingIntegrationId || $editingToolId)
                    <x-studio-ai-briefing id="integration-ai-edit" model="aiEditBriefing" audioModel="aiEditAudio"
                        label="{{ $editingIntegrationId && $editingToolId ? 'O que mudar na integração ou na ferramenta em edição?' : ($editingIntegrationId ? 'O que mudar nesta integração?' : 'O que mudar nesta ferramenta?') }}"
                        placeholder="Ex.: Troque a autenticação para API Key no header X-Token e use /status como healthcheck."
                        busy="Ajustando…"
                        :actions="array_filter(['reviseIntegrationWithAi' => $editingIntegrationId ? 'Ajustar integração' : null, 'reviseToolWithAi' => $editingToolId ? 'Ajustar ferramenta' : null])" />
                    <p class="ui-hint">A IA não vê nem altera credenciais. Revise o formulário e salve.</p>
                @else
                    <x-studio-ai-briefing id="integration-ai-briefing" label="Descreva a integração ou ferramenta"
                        placeholder="Ex.: Integre o ERP de estoque com autenticação Bearer. Para consulta, use GET /estoque e receba o SKU."
                        :actions="['generateIntegrationDraft' => 'Gerar prévia da integração', 'generateToolDraft' => 'Gerar prévia da ferramenta']" />
                    <p class="ui-hint">Insira credenciais no campo Token / Chave do formulário.</p>
                @endif
                <form wire:submit="createIntegration" class="pt-4 border-t border-gray-800 space-y-3">
                    <div class="flex items-center justify-between gap-2">
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">{{ $editingIntegrationId ? 'Editar integração' : __('Nova Integração') }}</h3>
                        @if ($editingIntegrationId)
                            <button type="button" wire:click="cancelIntegrationEdit" class="ui-btn ui-btn-sm ui-btn-ghost">{{ __('Cancelar edição') }}</button>
                        @endif
                    </div>
                    <div>
                        <label for="int-nome" class="ui-label">{{ __('Nome da integração') }}</label>
                        <input id="int-nome" type="text" wire:model="intNome" placeholder="{{ __('Ex.: ERP Estoque') }}" class="{{ $input }}">
                    </div>
                    <div>
                        <label for="int-url" class="ui-label">{{ __('URL base (HTTPS obrigatório)') }}</label>
                        <input id="int-url" type="url" wire:model="intBaseUrl" placeholder="https://api.cliente.example" class="{{ $input }}" @error('intBaseUrl') aria-invalid="true" aria-describedby="int-url-error" @enderror>
                        @error('intBaseUrl') <p id="int-url-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label for="int-auth" class="ui-label">{{ __('Autenticação') }}</label>
                            <select id="int-auth" wire:model.live="intAuthType" class="{{ $input }}">
                                <option value="none">{{ __('Sem autenticação') }}</option>
                                <option value="basic">Basic · usuário e senha</option>
                                <option value="bearer">{{ __('Bearer Token') }}</option>
                                <option value="api_key">{{ __('API Key (Header)') }}</option>
                            </select>
                        </div>
                        <div>
                            <label for="int-health" class="ui-label">{{ __('Rota de healthcheck') }}</label>
                            <input id="int-health" type="text" wire:model="intHealthPath" placeholder="/health" class="{{ $input }}">
                        </div>
                    </div>
                    @if ($intAuthType === 'api_key')
                        <div>
                            <label for="int-header" class="ui-label">{{ __('Nome do Header') }}</label>
                            <input id="int-header" type="text" wire:model="intAuthHeader" placeholder="X-API-Key" class="{{ $input }}">
                        </div>
                    @endif
                    @if ($intAuthType === 'basic')
                        <div>
                            <label for="int-user" class="ui-label">{{ __('Usuário da API') }}</label>
                            <input id="int-user" autocomplete="off" wire:model="intUsername" class="{{ $input }}">
                            @error('intUsername') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                            @error('intSecretToken') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                    @endif
                    @if ($intAuthType !== 'none')
                        <div>
                            <label for="int-secret" class="ui-label">{{ $intAuthType === 'basic' ? __('Senha da API') : __('Token / Chave (armazenado criptografado)') }}</label>
                            <input id="int-secret" type="password" wire:model="intSecretToken" placeholder="••••••••" autocomplete="off" class="{{ $input }}"
                                   @if ($editingIntegrationId) aria-describedby="int-secret-hint" @endif>
                            @if ($editingIntegrationId)
                                <p id="int-secret-hint" class="ui-hint">Deixe em branco para manter a credencial salva (exigida se mudar o domínio ou a autenticação).</p>
                            @endif
                        </div>
                    @endif
                    <button type="submit" wire:loading.attr="disabled" class="ui-btn ui-btn-primary w-full">
                        {{ $editingIntegrationId ? 'Salvar alterações' : __('Salvar integração pausada') }}
                    </button>
                </form>
            @endif
        </section>

        <section class="ui-card space-y-4">
            <h2 class="text-sm font-semibold text-white">Ferramentas ({{ $tools->count() }})</h2>
            @if ($canAdmin && $tools->contains('handler_type', 'http'))
                <details class="space-y-3">
                    <summary class="cursor-pointer text-sm text-emerald-300">Simular uma requisição HTTP</summary>
                    <label for="tool-sample" class="ui-label">Use dados fictícios em JSON. A simulação não envia a requisição.</label>
                    <textarea id="tool-sample" rows="2" wire:model="sampleInput" class="{{ $input }} font-mono"></textarea>
                    <div class="flex flex-wrap gap-2">
                        @foreach ($tools->where('handler_type', 'http') as $httpTool)
                            <button type="button" class="ui-btn ui-btn-secondary ui-btn-sm" wire:click="previewTool({{ $httpTool->id }})">{{ $httpTool->name }}</button>
                        @endforeach
                    </div>
                    @error('sampleInput') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                    @if ($samplePreview)
                        <pre class="text-xs text-gray-200 whitespace-pre-wrap break-all" role="status">{{ $samplePreview }}</pre>
                    @endif
                </details>
            @endif
            <div class="space-y-2">
                @forelse ($tools as $tool)
                    <div wire:key="tool-{{ $tool->id }}" class="p-3 rounded-xl border border-gray-800 flex flex-wrap items-center justify-between gap-2 text-xs">
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-baseline gap-x-1.5 gap-y-0.5">
                                <span class="text-sm font-medium text-white break-all">{{ $tool->name }}</span>
                                <span class="text-gray-400">({{ $riskLabels[$tool->risk] ?? $tool->risk }})</span>
                                @php($toolPolicy = $tool->effectivePolicy())
                                <span class="ui-badge {{ $toolPolicy === 'proibida' ? 'ui-badge-red' : ($toolPolicy === 'aprovacao' ? 'ui-badge-amber' : 'ui-badge-neutral') }}">{{ $policyLabels[$toolPolicy] }}</span>
                            </div>
                            <p class="text-gray-400 break-words mt-0.5">{{ $tool->description }} · {{ $tool->ativo ? 'Ativa' : 'Pausada' }}</p>
                        </div>
                        @if ($canAdmin)
                            <div class="flex shrink-0 gap-1.5">
                                <button type="button" wire:click="editTool({{ $tool->id }})" aria-label="Editar a ferramenta {{ $tool->name }}"
                                        class="ui-btn ui-btn-sm ui-btn-secondary">
                                    {{ __('Editar') }}
                                </button>
                                <button type="button" wire:click="toggleTool({{ $tool->id }})"
                                        @if ($tool->ativo) wire:confirm="Pausar a ferramenta '{{ $tool->name }}'?" @endif
                                        class="ui-btn ui-btn-sm ui-btn-secondary">
                                    {{ $tool->ativo ? 'Pausar' : 'Ativar' }}
                                </button>
                                @unless ($tool->ativo)
                                    <button type="button" wire:click="deleteTool({{ $tool->id }})" wire:loading.attr="disabled"
                                            wire:confirm="Excluir a ferramenta '{{ $tool->name }}' e seus vínculos com agentes? Esta ação não pode ser desfeita."
                                            aria-label="Excluir a ferramenta {{ $tool->name }}"
                                            class="ui-btn ui-btn-sm ui-btn-danger-soft">
                                        {{ __('Excluir') }}
                                    </button>
                                @endunless
                            </div>
                        @endif
                    </div>
                @empty
                    <p class="text-xs text-gray-400">{{ __('Nenhuma ferramenta registrada.') }}</p>
                @endforelse
            </div>

            @if ($canAdmin)
                <form wire:submit="registerTool" class="pt-4 border-t border-gray-800 space-y-3">
                    <div class="flex items-center justify-between gap-2">
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">{{ $editingToolId ? 'Editar ferramenta' : __('Registrar Ferramenta') }}</h3>
                        @if ($editingToolId)
                            <button type="button" wire:click="cancelToolEdit" class="ui-btn ui-btn-sm ui-btn-ghost">{{ __('Cancelar edição') }}</button>
                        @endif
                    </div>
                    @unless ($editingToolId)
                        <div class="flex flex-wrap gap-2" aria-label="Modelos de ferramenta">
                            @foreach ($toolPresets as $name => $preset)
                                <button type="button" wire:click="loadToolPreset('{{ $name }}')" wire:loading.attr="disabled" class="ui-btn ui-btn-sm ui-btn-secondary">{{ $preset['label'] }}</button>
                            @endforeach
                        </div>
                    @endunless
                    <div>
                        <label for="tool-name" class="ui-label">Nome técnico (snake_case)</label>
                        <input id="tool-name" type="text" wire:model="toolName" placeholder="ex.: consultar_estoque" class="{{ $input }}"
                               @if ($editingToolId) readonly aria-readonly="true" @endif
                               @error('toolName') aria-invalid="true" aria-describedby="tool-name-error" @enderror>
                        @if ($editingToolId)
                            <p class="ui-hint">O nome não muda: agentes e fluxos chamam a ferramenta por ele.</p>
                        @endif
                        @error('toolName') <p id="tool-name-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="tool-desc" class="ui-label">{{ __('Descrição para o agente') }}</label>
                        <input id="tool-desc" type="text" wire:model="toolDescription" placeholder="{{ __('Consulta disponibilidade de um SKU no ERP') }}" class="{{ $input }}">
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label for="tool-handler" class="ui-label">{{ __('Tipo de execução') }}</label>
                            <select id="tool-handler" wire:model.live="toolHandlerType" class="{{ $input }}">
                                <option value="internal">{{ __('Interna (CRM / Handoff)') }}</option>
                                <option value="http">{{ __('HTTP (Integração externa)') }}</option>
                            </select>
                        </div>
                        <div>
                            <label for="tool-risk" class="ui-label">{{ __('Política de risco') }}</label>
                            <select id="tool-risk" wire:model="toolRisk" class="{{ $input }}">
                                <option value="read_only">{{ __('Somente leitura') }}</option>
                                <option value="write_safe">{{ __('Escrita segura') }}</option>
                                <option value="write_critical">{{ __('Escrita crítica (aprovação)') }}</option>
                            </select>
                        </div>
                        <div>
                            <label for="tool-policy" class="ui-label">{{ __('O agente pode') }}</label>
                            <select id="tool-policy" wire:model="toolPolitica" aria-describedby="tool-policy-hint" class="{{ $input }}">
                                @foreach ($policyLabels as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            <p id="tool-policy-hint" class="text-xs text-gray-400 mt-1">{{ __('Estorno, desconto, cobrança, pagamento, contrato, fiscal e acesso administrativo são sempre proibidos ao agente.') }}</p>
                        </div>
                    </div>
                    @if ($toolHandlerType === 'http')
                        <div class="grid grid-cols-1 md:grid-cols-3 gap-2">
                            <div>
                                <label for="tool-int" class="ui-label">{{ __('Integração') }}</label>
                                <select id="tool-int" wire:model="toolIntegrationId" class="{{ $input }}">
                                    <option value="">{{ __('Selecione...') }}</option>
                                    @foreach ($integrations as $int)
                                        <option value="{{ $int->id }}">{{ $int->nome }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label for="tool-method" class="ui-label">{{ __('Método') }}</label>
                                <select id="tool-method" wire:model="toolHttpMethod" class="{{ $input }}">
                                    <option value="GET">GET</option>
                                    <option value="POST">POST</option>
                                    <option value="PUT">PUT</option>
                                    <option value="PATCH">PATCH</option>
                                    <option value="DELETE">DELETE</option>
                                </select>
                            </div>
                            <div>
                                <label for="tool-path" class="ui-label">{{ __('Caminho (path)') }}</label>
                                <input id="tool-path" type="text" wire:model="toolHttpPath" placeholder="/products/stock" class="{{ $input }}">
                            </div>
                        </div>
                        <div>
                            <label for="tool-map" class="ui-label">Mapear campos para a API (opcional)</label>
                            <p class="ui-hint">Exemplo <code>{"codigo":"sku"}</code>. Use {sku} no caminho ou deixe o campo na consulta GET ou no corpo JSON.</p>
                            <textarea id="tool-map" rows="2" wire:model="toolMapping" class="{{ $input }} font-mono"></textarea>
                            @error('toolMapping') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="tool-return" class="ui-label">Selecionar campos de retorno (opcional)</label>
                            <p class="ui-hint">Exemplo <code>{"estoque":"produto.saldo"}</code>. Só os campos escolhidos chegam ao agente em caso de sucesso. Caminhos ausentes retornam null. Use {} para manter a resposta completa.</p>
                            <textarea id="tool-return" rows="2" wire:model="responseMapping" class="{{ $input }} font-mono"></textarea>
                            @error('responseMapping') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                    @else
                        <div>
                            <label for="tool-internal-action" class="ui-label">{{ __('Ação interna') }}</label>
                            <select id="tool-internal-action" wire:model="toolInternalAction" class="{{ $input }}">
                                <option value="search_contacts">search_contacts (Buscar contatos)</option>
                                <option value="create_lead">create_lead (Criar lead)</option>
                                <option value="handoff">{{ __('handoff (Transferir para humano)') }}</option>
                                <option value="get_lead_context">get_lead_context (Consultar lead da conversa)</option>
                                <option value="update_custom_field">update_custom_field (Atualizar campo)</option>
                                <option value="check_availability">check_availability (Consultar agenda)</option>
                                <option value="book_meeting">book_meeting (Agendar reunião)</option>
                            </select>
                        </div>
                    @endif
                    <div>
                        <label for="tool-schema" class="ui-label">{{ __('JSON Schema de entrada') }}</label>
                        <textarea id="tool-schema" rows="{{ $aiToolDraft || $editingToolId ? 7 : 2 }}" wire:model="toolInputSchemaJson" class="{{ $input }} font-mono text-xs" @error('toolInputSchemaJson') aria-invalid="true" aria-describedby="tool-schema-error" @enderror></textarea>
                        @error('toolInputSchemaJson') <p id="tool-schema-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <button type="submit" wire:loading.attr="disabled" class="ui-btn ui-btn-primary w-full">
                        {{ $editingToolId ? 'Salvar alterações' : ($aiToolDraft ? 'Salvar ferramenta pausada' : __('Registrar Ferramenta')) }}
                    </button>
                </form>

                @if ($agents->isNotEmpty() && $tools->isNotEmpty())
                    <form wire:submit="attachTool" class="pt-4 border-t border-gray-800 space-y-2">
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">{{ __('Vincular Ferramenta a Agente') }}</h3>
                        <div class="flex flex-wrap gap-2">
                            <select aria-label="{{ __('Selecionar agente') }}" wire:model="attachAgentId" class="ui-control ui-control-sm flex-1 min-w-0 basis-36">
                                <option value="">{{ __('Agente...') }}</option>
                                @foreach ($agents as $a) <option value="{{ $a->id }}">{{ $a->nome }}</option> @endforeach
                            </select>
                            <select aria-label="{{ __('Selecionar ferramenta') }}" wire:model="attachToolId" class="ui-control ui-control-sm flex-1 min-w-0 basis-36">
                                <option value="">{{ __('Ferramenta...') }}</option>
                                @foreach ($tools as $t) <option value="{{ $t->id }}">{{ $t->name }}</option> @endforeach
                            </select>
                            <button type="submit" class="ui-btn ui-btn-sm ui-btn-secondary shrink-0">{{ __('Vincular') }}</button>
                        </div>
                    </form>
                @endif

                @if ($bindings->isNotEmpty())
                    <div class="pt-3 border-t border-gray-800 space-y-1.5">
                        <p class="text-xs font-semibold uppercase tracking-wider text-gray-400">{{ __('Vínculos Ativos') }}</p>
                        @foreach ($bindings as $b)
                            <div wire:key="bind-{{ $b->agent_id }}-{{ $b->tool_id }}" class="flex flex-wrap items-center justify-between gap-2 text-xs py-1">
                                <span class="text-gray-300 min-w-0 break-words">{{ $b->agent_nome }} → <strong class="text-white break-all">{{ $b->tool_name }}</strong></span>
                                <button type="button" wire:click="detachTool({{ $b->agent_id }}, {{ $b->tool_id }})"
                                        wire:confirm="Desvincular '{{ $b->tool_name }}' de '{{ $b->agent_nome }}'?"
                                        class="ui-btn ui-btn-sm ui-btn-danger-soft shrink-0">
                                    {{ __('Desvincular') }}
                                </button>
                            </div>
                        @endforeach
                    </div>
                @endif
            @endif
        </section>
    </div>

    <section class="ui-card space-y-3">
        <h2 class="text-sm font-semibold text-white">Aprovações de Ações Críticas ({{ $approvals->count() }})</h2>
        @forelse ($approvals as $ap)
            <div wire:key="approval-{{ $ap->id }}" class="p-3 rounded-xl border border-gray-800 flex flex-wrap items-center justify-between gap-2 text-xs">
                <div>
                    <p class="text-white font-medium">#{{ $ap->id }} · {{ $approvalLabels[$ap->status] ?? $ap->status }}</p>
                    <p class="text-gray-400">Expira em: {{ $ap->expires_at?->format('d/m/Y H:i') ?? '—' }}</p>
                </div>
                @if ($canAdmin && $ap->status === 'pending')
                    <div class="flex gap-2">
                        <button type="button" wire:click="approveRequest({{ $ap->id }})" class="ui-btn ui-btn-sm ui-btn-primary">{{ __('Aprovar') }}</button>
                        <button type="button" wire:click="rejectRequest({{ $ap->id }})" wire:confirm="Rejeitar esta solicitação crítica?" class="ui-btn ui-btn-sm ui-btn-danger">{{ __('Rejeitar') }}</button>
                    </div>
                @elseif ($canAdmin && $ap->status === 'approved')
                    <div class="flex gap-2">
                        <button type="button" wire:click="executeApprovedRequest({{ $ap->id }})" wire:loading.attr="disabled" wire:confirm="Executar a ação crítica aprovada agora?" class="px-3 py-1.5 rounded-lg bg-indigo-600 hover:bg-indigo-500 text-white">{{ __('Executar Aprovada') }}</button>
                    </div>
                @endif
            </div>
        @empty
            <p class="text-xs text-gray-400">{{ __('Nenhuma solicitação de aprovação registrada.') }}</p>
        @endforelse
    </section>

    <section class="ui-card space-y-3">
        <h2 class="text-sm font-semibold text-white">Execuções Ambíguas — Reconciliação ({{ $ambiguousRuns->count() }})</h2>
        @forelse ($ambiguousRuns as $run)
            <div wire:key="ambiguous-{{ $run->id }}" class="p-3 rounded-xl border border-amber-500/30 bg-amber-500/5 flex flex-wrap items-center justify-between gap-2 text-xs">
                <div class="min-w-0">
                    <p class="text-white font-medium break-words">ToolRun #{{ $run->id }} · {{ $run->tool_name }}</p>
                    <p class="text-gray-400 break-all">Chave: {{ $run->idempotency_key ?? '—' }} · Erro: {{ $run->erro ?? 'falha ambígua' }}</p>
                </div>
                @if ($canAdmin)
                    <div class="flex gap-2">
                        <button type="button" wire:click="reconcileToolRun({{ $run->id }}, 'succeeded')" wire:confirm="Confirmar que a ação externa foi concluída com sucesso (bloqueia retentativas)?" class="ui-btn ui-btn-sm ui-btn-primary">{{ __('Confirmar Sucesso') }}</button>
                        <button type="button" wire:click="reconcileToolRun({{ $run->id }}, 'failed')" wire:confirm="Marcar como falha confirmada e liberar a chave de idempotência para nova tentativa?" class="ui-btn ui-btn-sm ui-btn-danger">{{ __('Marcar Falha') }}</button>
                    </div>
                @endif
            </div>
        @empty
            <p class="text-xs text-gray-400">{{ __('Nenhuma execução ambígua pendente de reconciliação.') }}</p>
        @endforelse
    </section>
</div>
