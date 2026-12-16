@php
    $input = 'ui-control';
    $statusLabels = [
        'draft' => 'Rascunho',
        'published' => 'Publicado',
        'archived' => 'Arquivado',
        'running' => __('Em execução'),
        'waiting' => 'Aguardando',
        'waiting_approval' => __('Aguardando aprovação'),
        'waiting_human' => __('Em atendimento humano'),
        'succeeded' => __('Concluído'),
        'failed' => 'Falhou',
        'cancelled' => 'Cancelado',
    ];
@endphp

<div class="space-y-6">
    @if ($feedback !== '')
        <div class="ui-alert ui-alert-success" role="status">
            {{ $feedback }}
        </div>
    @endif
    @error('acao')
        <div class="ui-alert ui-alert-error" role="alert">{{ $message }}</div>
    @enderror

    <section class="ui-card flex flex-wrap items-center justify-between gap-2 text-xs text-gray-400">
        <span>Disparo automático em mensagens recebidas (<code class="text-gray-300">AGENT_WORKFLOWS_ENABLED</code>):</span>
        <strong class="{{ $workflowsEnabled ? 'text-emerald-300' : 'text-gray-200' }}">{{ $workflowsEnabled ? 'ATIVO (atendimento)' : 'DESLIGADO (manual/agendado)' }}</strong>
    </section>

    <div class="grid grid-cols-1 xl:grid-cols-[16rem_minmax(0,1fr)] gap-4 items-start">
        <section class="ui-card space-y-4">
            <h2 class="text-sm font-semibold text-white">Workflows ({{ $workflows->count() }})</h2>
            <div class="space-y-2">
                @forelse ($workflows as $wf)
                    <div wire:key="wf-{{ $wf->id }}" class="p-3 rounded-xl border {{ $selectedWorkflowId === $wf->id ? 'border-green-500/50 bg-green-500/5' : 'border-gray-800 bg-gray-950/40' }} flex items-center justify-between gap-2">
                        <button type="button" wire:click="selectWorkflow({{ $wf->id }})" class="text-left flex-1 min-w-0">
                            <p class="text-sm font-medium text-white truncate">{{ $wf->nome }}</p>
                            <p class="text-xs text-gray-400">{{ $wf->trigger_type }} · {{ $wf->published_version_id ? __('Publicado') : __('Rascunho') }} · {{ $wf->ativo ? __('Ativo') : __('Pausado') }}</p>
                        </button>
                        @if ($canAdmin)
                            <div class="flex shrink-0 flex-col gap-1">
                                <button type="button" wire:click="toggleWorkflow({{ $wf->id }})"
                                        @if ($wf->ativo) wire:confirm="Pausar o workflow '{{ $wf->nome }}'?" @endif
                                        class="ui-btn ui-btn-sm ui-btn-secondary">
                                    {{ $wf->ativo ? 'Pausar' : 'Ativar' }}
                                </button>
                                @unless ($wf->ativo)
                                    <button type="button" wire:click="deleteWorkflow({{ $wf->id }})" wire:loading.attr="disabled"
                                            wire:confirm="Excluir o workflow '{{ $wf->nome }}', suas versões e o histórico de execuções? Esta ação não pode ser desfeita."
                                            aria-label="Excluir o workflow {{ $wf->nome }}"
                                            class="ui-btn ui-btn-sm ui-btn-danger-soft">
                                        {{ __('Excluir') }}
                                    </button>
                                @endunless
                            </div>
                        @endif
                    </div>
                @empty
                    <p class="text-xs text-gray-400">{{ __('Nenhum workflow cadastrado.') }}</p>
                @endforelse
            </div>

            @if ($canAdmin)
                <x-studio-ai-briefing id="workflow-ai-briefing" label="Descreva o fluxo para a IA"
                    placeholder="Ex.: Se a mensagem mencionar orçamento, encaminhe para vendas. Encerre as demais conversas."
                    :actions="['generateWorkflowDraft' => 'Gerar prévia do fluxo']" />
                <form wire:submit="createWorkflow" class="pt-4 border-t border-gray-800 space-y-3">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">{{ __('Novo Workflow') }}</h3>
                    <div>
                        <label for="wf-new-name" class="ui-label">{{ __('Nome do workflow') }}</label>
                        <input id="wf-new-name" type="text" wire:model="novoNome" placeholder="{{ __('Ex.: Triagem Comercial') }}" class="{{ $input }}" @error('novoNome') aria-invalid="true" aria-describedby="wf-new-name-error" @enderror>
                        @error('novoNome') <p id="wf-new-name-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="wf-new-trigger" class="ui-label">{{ __('Gatilho') }}</label>
                        <select id="wf-new-trigger" wire:model="novoTrigger" class="{{ $input }}">
                            @foreach (\App\Models\Workflow::TRIGGERS as $t)
                                <option value="{{ $t }}">{{ [
                                    'message.received' => 'Mensagem recebida', 'lead.created' => 'Lead criado',
                                    'schedule.due' => 'Agendamento', 'manual' => 'Manual',
                                ][$t] }}</option>
                            @endforeach
                        </select>
                    </div>
                    @if ($novaDefinicaoJson !== '{"entry_step":"inicio","steps":{"inicio":{"type":"end"}}}')
                        @php
                            $previewSteps = data_get(json_decode($novaDefinicaoJson, true), 'steps', []);
                        @endphp
                        @if (is_array($previewSteps) && count($previewSteps))
                            <div class="space-y-2 text-sm">
                                <p class="font-medium text-gray-200">Passos propostos</p>
                                <ol class="list-decimal space-y-1 pl-5 text-gray-300">
                                    @foreach ($previewSteps as $stepId => $step)
                                        <li>
                                            {{ str_replace('_', ' ', $stepId) }}
                                            @php
                                                $stepType = data_get($step, 'type');
                                                $details = match ($stepType) {
                                                    'condition' => [data_get($step, 'field'), data_get($step, 'op'), data_get($step, 'value'), 'Sim', data_get($step, 'then'), 'Não', data_get($step, 'else')],
                                                    'action' => [data_get($step, 'action'), data_get($step, 'next')],
                                                    'tool' => [data_get($step, 'tool'), data_get($step, 'next')],
                                                    'wait' => [data_get($step, 'minutes'), 'minutos', data_get($step, 'next')],
                                                    'approval' => ['Aprovação', data_get($step, 'prompt')],
                                                    'handoff' => ['Encaminhamento humano', data_get($step, 'motivo')],
                                                    'end' => ['Encerramento'],
                                                    default => [],
                                                };
                                            @endphp
                                            <span class="block text-xs text-gray-400">{{ implode(' · ', array_filter($details, 'is_scalar')) }}</span>
                                        </li>
                                    @endforeach
                                </ol>
                            </div>
                        @endif
                        <details class="text-sm text-gray-300">
                            <summary class="cursor-pointer">Revisar definição JSON</summary>
                            <label for="workflow-draft-json" class="sr-only">Definição JSON do fluxo</label>
                            <textarea id="workflow-draft-json" wire:model="novaDefinicaoJson" rows="8" class="{{ $input }} mt-2 font-mono text-xs"></textarea>
                        </details>
                    @endif
                    @error('novaDefinicaoJson') <p class="ui-error">{{ $message }}</p> @enderror
                    <button type="submit" wire:loading.attr="disabled" class="ui-btn ui-btn-primary w-full">
                        {{ __('Criar rascunho do fluxo') }}
                    </button>
                </form>
            @endif
        </section>

        <section class="ui-card space-y-4">
            @if ($selected)
                <details class="border-b border-gray-800 pb-4" wire:key="workflow-details-{{ $selected->id }}">
                    <summary class="cursor-pointer text-sm font-medium text-gray-300">{{ __('Dados do fluxo') }}</summary>
                    <form wire:submit="saveWorkflowDetails" class="mt-3 space-y-3">
                        <div>
                            <label for="wf-name" class="ui-label">{{ __('Nome') }}</label>
                            <input id="wf-name" wire:model="workflowNome" class="{{ $input }}" required maxlength="100">
                            @error('workflowNome') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="wf-description" class="ui-label">{{ __('Descrição') }}</label>
                            <textarea id="wf-description" wire:model="workflowDescricao" class="{{ $input }}" rows="3" maxlength="1000"></textarea>
                            @error('workflowDescricao') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="wf-trigger" class="ui-label">{{ __('Gatilho') }}</label>
                            <select id="wf-trigger" wire:model="workflowTrigger" class="{{ $input }}">
                                @foreach (\App\Models\Workflow::TRIGGERS as $trigger)
                                    <option value="{{ $trigger }}">{{ $trigger }}</option>
                                @endforeach
                            </select>
                            @error('workflowTrigger') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                        <button type="submit" wire:loading.attr="disabled" class="ui-btn ui-btn-secondary">
                            {{ __('Salvar dados do fluxo') }}
                        </button>
                    </form>
                </details>
                @if ($canAdmin)
                    <details class="border-b border-gray-800 pb-4" @if ($errors->has('aiEditBriefing')) open @endif>
                        <summary class="cursor-pointer text-sm font-medium text-violet-200">Ajustar este fluxo com IA</summary>
                        <div class="mt-3">
                            <x-studio-ai-briefing id="workflow-ai-edit" label="O que mudar neste fluxo?" model="aiEditBriefing" audioModel="aiEditAudio"
                                placeholder="Ex.: Antes de encaminhar, registre uma nota e espere 30 minutos."
                                busy="Ajustando…" :actions="['reviseWorkflowWithAi' => 'Aplicar ajuste no editor']" />
                            <p class="ui-hint mt-2">A IA só preenche o editor. Revise e salve o rascunho para valer.</p>
                        </div>
                    </details>
                @endif
                @include('livewire.platform.partials.workflow-editor')

                <details class="pt-3 border-t border-gray-800 space-y-2">
                    <summary class="cursor-pointer text-sm font-medium text-gray-300">{{ __('Versões') }}</summary>
                    @foreach ($versions as $v)
                        <div wire:key="wfv-{{ $v->id }}" class="flex items-center justify-between text-xs py-1">
                            <span class="text-gray-300">v{{ $v->versao }} · {{ $statusLabels[$v->status] ?? $v->status }}</span>
                            @if ($canAdmin && $v->status === 'archived')
                                <button type="button" wire:click="rollback({{ $v->versao }})" wire:confirm="Aplicar rollback para v{{ $v->versao }}?" class="ui-btn ui-btn-sm ui-btn-secondary text-amber-300">{{ __('Rollback') }}</button>
                            @endif
                        </div>
                    @endforeach
                </details>

                @if ($canAdmin && $selected->published_version_id)
                    <form wire:submit="startManualRun" class="pt-3 border-t border-gray-800 space-y-2">
                        <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-400">{{ __('Execução Manual Autorizada') }}</h4>
                        <label for="wf-manual-state" class="ui-label">{{ __('Estado inicial (JSON)') }}</label>
                        <textarea id="wf-manual-state" rows="2" wire:model="manualStateJson" placeholder='{"orcamento": 500000}' class="{{ $input }} font-mono text-xs" @error('manualStateJson') aria-invalid="true" aria-describedby="wf-manual-state-error" @enderror></textarea>
                        @error('manualStateJson') <p id="wf-manual-state-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        <button type="submit" wire:loading.attr="disabled" class="px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-medium">
                            {{ __('Executar Workflow Agora') }}
                        </button>
                    </form>
                @endif
            @else
                <p class="text-sm text-gray-400">{{ __('Selecione ou crie um workflow.') }}</p>
            @endif
        </section>
    </div>

    <section class="ui-card space-y-2">
        <h3 class="text-sm font-semibold text-white">Execuções Recentes ({{ $runs->count() }})</h3>
        @forelse ($runs as $run)
            <div wire:key="wfr-{{ $run->id }}" class="flex flex-wrap items-center justify-between gap-2 text-xs py-1.5 border-b border-gray-800/60">
                <span class="text-gray-300">#{{ $run->id }} · <strong>{{ $statusLabels[$run->status] ?? $run->status }}</strong> · passo: {{ $run->current_step_id ?? '—' }}</span>
                <div class="flex flex-wrap gap-2">
                    <button type="button" wire:click="inspectRun({{ $run->id }})" aria-expanded="{{ $inspectedRun?->id === $run->id ? 'true' : 'false' }}" class="ui-btn ui-btn-sm ui-btn-soft">
                        {{ $inspectedRun?->id === $run->id ? 'Fechar detalhes' : 'Ver detalhes' }}
                    </button>
                    @if ($canAdmin && in_array($run->status, ['waiting', 'waiting_approval'], true))
                        @if ($run->status === 'waiting_approval')
                            <button type="button" wire:click="approveRun({{ $run->id }})" class="ui-btn ui-btn-sm ui-btn-soft">{{ __('Aprovar e Retomar') }}</button>
                        @endif
                        <button type="button" wire:click="cancelRun({{ $run->id }})" wire:confirm="Cancelar a execução #{{ $run->id }}?" class="ui-btn ui-btn-sm ui-btn-danger-soft">{{ __('Cancelar') }}</button>
                    @endif
                </div>
            </div>
            @if ($inspectedRun?->id === $run->id)
                <div class="space-y-3 rounded-lg bg-gray-950/50 p-3 text-sm text-gray-300">
                    <p>Versão registrada #{{ $inspectedRun->workflow_version_id }} · {{ $inspectedRun->steps_executed }} passos</p>
                    @if ($inspectedError) <p class="text-amber-300">{{ $inspectedError }}</p> @endif
                    @if ($inspectedRun->resume_at) <p>Retomada programada para {{ $inspectedRun->resume_at->format('d/m/Y H:i') }}</p> @endif
                    <ol class="list-inside list-decimal space-y-2" aria-label="Linha do tempo da execução">
                        @foreach ($inspectedRun->checkpoints ?? [] as $checkpoint)
                            @php($tool = $inspectedTools->get($checkpoint['tool_run_id'] ?? null))
                            <li>
                                <strong>{{ $checkpoint['step'] }}</strong> · {{ $checkpoint['type'] }} · {{ $checkpoint['at'] }}
                                @if (isset($checkpoint['result'])) · {{ $checkpoint['result'] }} @endif
                                @if (isset($checkpoint['next'])) · Próximo passo {{ $checkpoint['next'] }} @endif
                                @if ($tool)
                                    <details class="ml-4 mt-1 space-y-1">
                                        <summary class="cursor-pointer">{{ $tool['name'] }}</summary>
                                        @if ($tool['error']) <p>{{ $tool['error'] }}</p> @endif
                                        <p>Entrada</p>
                                        <pre class="max-h-48 overflow-auto">{{ json_encode($tool['input'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                                        <p>Saída</p>
                                        <pre class="max-h-48 overflow-auto">{{ json_encode($tool['output'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                                    </details>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                </div>
            @endif
        @empty
            <p class="text-xs text-gray-400">{{ __('Nenhuma execução registrada.') }}</p>
        @endforelse
    </section>
</div>
