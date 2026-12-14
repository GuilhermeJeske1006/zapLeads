@php
    $input = 'w-full px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-sm text-gray-200 focus:outline-none focus:border-green-500';
    $statusLabels = [
        'draft' => 'Rascunho',
        'published' => 'Publicado',
        'archived' => 'Arquivado',
        'running' => 'Em execução',
        'waiting' => 'Aguardando',
        'waiting_approval' => 'Aguardando aprovação',
        'waiting_human' => 'Em atendimento humano',
        'succeeded' => 'Concluído',
        'failed' => 'Falhou',
        'cancelled' => 'Cancelado',
    ];
@endphp

<div class="space-y-6">
    @if ($feedback !== '')
        <div class="px-4 py-3 rounded-xl bg-emerald-500/10 border border-emerald-500/30 text-emerald-300 text-sm">
            {{ $feedback }}
        </div>
    @endif

    <section class="bg-gray-900 border border-gray-800 rounded-2xl p-4 flex flex-wrap items-center justify-between gap-2 text-xs text-gray-400">
        <span>Disparo automático em mensagens recebidas (<code class="text-gray-300">AGENT_WORKFLOWS_ENABLED</code>):</span>
        <strong class="{{ $workflowsEnabled ? 'text-emerald-300' : 'text-gray-200' }}">{{ $workflowsEnabled ? 'ATIVO (atendimento)' : 'DESLIGADO (manual/agendado)' }}</strong>
    </section>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-4">
            <h2 class="text-sm font-semibold text-white">Workflows ({{ $workflows->count() }})</h2>
            <div class="space-y-2">
                @forelse ($workflows as $wf)
                    <div wire:key="wf-{{ $wf->id }}" class="p-3 rounded-xl border {{ $selectedWorkflowId === $wf->id ? 'border-green-500/50 bg-green-500/5' : 'border-gray-800 bg-gray-950/40' }} flex items-center justify-between gap-2">
                        <button type="button" wire:click="selectWorkflow({{ $wf->id }})" class="text-left flex-1 min-w-0">
                            <p class="text-sm font-medium text-white truncate">{{ $wf->nome }}</p>
                            <p class="text-xs text-gray-400">{{ $wf->trigger_type }} · {{ $wf->published_version_id ? 'Publicado' : 'Rascunho' }} · {{ $wf->ativo ? 'Ativo' : 'Pausado' }}</p>
                        </button>
                        @if ($canAdmin)
                            <button type="button" wire:click="toggleWorkflow({{ $wf->id }})"
                                    @if ($wf->ativo) wire:confirm="Pausar o workflow '{{ $wf->nome }}'?" @endif
                                    class="shrink-0 text-xs px-2.5 py-1.5 rounded-lg bg-gray-800 hover:bg-gray-700 text-gray-300">
                                {{ $wf->ativo ? 'Pausar' : 'Ativar' }}
                            </button>
                        @endif
                    </div>
                @empty
                    <p class="text-xs text-gray-400">Nenhum workflow cadastrado.</p>
                @endforelse
            </div>

            @if ($canAdmin)
                <form wire:submit="createWorkflow" class="pt-4 border-t border-gray-800 space-y-3">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Novo Workflow</h3>
                    <div>
                        <label for="wf-new-name" class="block text-xs text-gray-400 mb-1">Nome do workflow</label>
                        <input id="wf-new-name" type="text" wire:model="novoNome" placeholder="Ex.: Triagem Comercial" class="{{ $input }}">
                        @error('novoNome') <p class="text-xs text-red-400 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="wf-new-trigger" class="block text-xs text-gray-400 mb-1">Gatilho</label>
                        <select id="wf-new-trigger" wire:model="novoTrigger" class="{{ $input }}">
                            @foreach (\App\Models\Workflow::TRIGGERS as $t)
                                <option value="{{ $t }}">{{ $t }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="wf-new-json" class="block text-xs text-gray-400 mb-1">Definição JSON inicial</label>
                        <textarea id="wf-new-json" rows="3" wire:model="novaDefinicaoJson" class="{{ $input }} font-mono text-xs"></textarea>
                        @error('novaDefinicaoJson') <p class="text-xs text-red-400 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <button type="submit" wire:loading.attr="disabled" class="w-full py-2 rounded-xl bg-green-600 hover:bg-green-500 text-white text-sm font-medium">
                        Criar Workflow
                    </button>
                </form>
            @endif
        </section>

        <section class="lg:col-span-2 bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-4">
            @if ($selected)
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 class="text-sm font-semibold text-white">{{ $selected->nome }} (JSON versionado)</h3>
                    @if ($canAdmin)
                        <div class="flex gap-2">
                            <button type="button" wire:click="saveDraft" wire:loading.attr="disabled" class="px-4 py-2 rounded-xl bg-gray-800 hover:bg-gray-700 text-xs text-gray-200 border border-gray-700">Salvar Rascunho</button>
                            <button type="button" wire:click="publish" wire:loading.attr="disabled" class="px-4 py-2 rounded-xl bg-green-600 hover:bg-green-500 text-xs text-white">Publicar</button>
                        </div>
                    @endif
                </div>
                @if ($canAdmin)
                    <div class="flex flex-wrap items-center gap-2 text-xs">
                        <span class="text-gray-400">Modelos rápidos:</span>
                        <button type="button" wire:click="applyPreset('handoff')" class="px-2.5 py-1 rounded-lg bg-gray-800 hover:bg-gray-700 text-gray-200 border border-gray-700">Triagem + Handoff</button>
                        <button type="button" wire:click="applyPreset('espera')" class="px-2.5 py-1 rounded-lg bg-gray-800 hover:bg-gray-700 text-gray-200 border border-gray-700">Espera 24h</button>
                        <button type="button" wire:click="applyPreset('aprovacao')" class="px-2.5 py-1 rounded-lg bg-gray-800 hover:bg-gray-700 text-gray-200 border border-gray-700">Aprovação Humana</button>
                    </div>
                @endif
                <div>
                    <label for="wf-edit-json" class="block text-xs text-gray-400 mb-1">Definição do workflow (JSON)</label>
                    <textarea id="wf-edit-json" rows="10" wire:model="definicaoJson" class="{{ $input }} font-mono text-xs"></textarea>
                    @error('definicaoJson') <p class="text-xs text-red-400 mt-1">{{ $message }}</p> @enderror
                </div>

                <div class="pt-3 border-t border-gray-800 space-y-2">
                    <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Versões</h4>
                    @foreach ($versions as $v)
                        <div wire:key="wfv-{{ $v->id }}" class="flex items-center justify-between text-xs py-1">
                            <span class="text-gray-300">v{{ $v->versao }} · {{ $statusLabels[$v->status] ?? $v->status }}</span>
                            @if ($canAdmin && $v->status === 'archived')
                                <button type="button" wire:click="rollback({{ $v->versao }})" wire:confirm="Aplicar rollback para v{{ $v->versao }}?" class="px-3 py-1.5 rounded-lg bg-gray-800 hover:bg-gray-700 text-amber-300">Rollback</button>
                            @endif
                        </div>
                    @endforeach
                </div>

                @if ($canAdmin && $selected->published_version_id)
                    <form wire:submit="startManualRun" class="pt-3 border-t border-gray-800 space-y-2">
                        <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Execução Manual Autorizada</h4>
                        <label for="wf-manual-state" class="block text-xs text-gray-400">Estado inicial (JSON)</label>
                        <textarea id="wf-manual-state" rows="2" wire:model="manualStateJson" placeholder='{"orcamento": 500000}' class="{{ $input }} font-mono text-xs"></textarea>
                        @error('manualStateJson') <p class="text-xs text-red-400">{{ $message }}</p> @enderror
                        <button type="submit" wire:loading.attr="disabled" class="px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-medium">
                            Executar Workflow Agora
                        </button>
                    </form>
                @endif
            @else
                <p class="text-sm text-gray-400">Selecione ou crie um workflow.</p>
            @endif
        </section>
    </div>

    <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-2">
        <h3 class="text-sm font-semibold text-white">Execuções Recentes ({{ $runs->count() }})</h3>
        @forelse ($runs as $run)
            <div wire:key="wfr-{{ $run->id }}" class="flex flex-wrap items-center justify-between gap-2 text-xs py-1.5 border-b border-gray-800/60">
                <span class="text-gray-300">#{{ $run->id }} · <strong>{{ $statusLabels[$run->status] ?? $run->status }}</strong> · passo: {{ $run->current_step_id ?? '—' }}</span>
                @if ($canAdmin && in_array($run->status, ['waiting', 'waiting_approval'], true))
                    <div class="flex gap-2">
                        @if ($run->status === 'waiting_approval')
                            <button type="button" wire:click="approveRun({{ $run->id }})" class="px-3 py-1.5 rounded-lg bg-green-600/20 hover:bg-green-600/30 text-green-300">Aprovar e Retomar</button>
                        @endif
                        <button type="button" wire:click="cancelRun({{ $run->id }})" wire:confirm="Cancelar a execução #{{ $run->id }}?" class="px-3 py-1.5 rounded-lg bg-red-600/20 hover:bg-red-600/30 text-red-300">Cancelar</button>
                    </div>
                @endif
            </div>
        @empty
            <p class="text-xs text-gray-400">Nenhuma execução registrada.</p>
        @endforelse
    </section>
</div>
