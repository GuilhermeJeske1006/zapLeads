@php
    $input = 'w-full px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-sm text-gray-200 focus:outline-none focus:border-green-500';
@endphp

<div class="space-y-6">
    @if ($feedback !== '')
        <div class="px-4 py-3 rounded-xl bg-emerald-500/10 border border-emerald-500/30 text-emerald-300 text-sm">
            {{ $feedback }}
        </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-4">
            <h2 class="text-sm font-semibold text-white">Workflows ({{ $workflows->count() }})</h2>
            <div class="space-y-2">
                @forelse ($workflows as $wf)
                    <button type="button" wire:key="wf-{{ $wf->id }}" wire:click="selectWorkflow({{ $wf->id }})"
                            class="w-full text-left p-3 rounded-xl border {{ $selectedWorkflowId === $wf->id ? 'border-green-500/50 bg-green-500/5' : 'border-gray-800 bg-gray-950/40' }}">
                        <p class="text-sm font-medium text-white">{{ $wf->nome }}</p>
                        <p class="text-xs text-gray-400">{{ $wf->trigger_type }} · {{ $wf->published_version_id ? 'publicado' : 'rascunho' }}</p>
                    </button>
                @empty
                    <p class="text-xs text-gray-500">Nenhum workflow cadastrado.</p>
                @endforelse
            </div>

            @if ($canAdmin)
                <form wire:submit="createWorkflow" class="pt-4 border-t border-gray-800 space-y-3">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Novo Workflow</h3>
                    <input type="text" wire:model="novoNome" placeholder="Nome do workflow" class="{{ $input }}">
                    @error('novoNome') <p class="text-xs text-red-400">{{ $message }}</p> @enderror
                    <select wire:model="novoTrigger" class="{{ $input }}">
                        @foreach (\App\Models\Workflow::TRIGGERS as $t)
                            <option value="{{ $t }}">{{ $t }}</option>
                        @endforeach
                    </select>
                    <textarea rows="3" wire:model="novaDefinicaoJson" class="{{ $input }} font-mono text-xs"></textarea>
                    @error('novaDefinicaoJson') <p class="text-xs text-red-400">{{ $message }}</p> @enderror
                    <button type="submit" class="w-full py-2 rounded-xl bg-green-600 hover:bg-green-500 text-white text-sm font-medium">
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
                            <button type="button" wire:click="saveDraft" class="px-4 py-2 rounded-xl bg-gray-800 text-xs text-gray-200 border border-gray-700">Salvar Rascunho</button>
                            <button type="button" wire:click="publish" class="px-4 py-2 rounded-xl bg-green-600 text-xs text-white">Publicar</button>
                        </div>
                    @endif
                </div>
                <textarea rows="10" wire:model="definicaoJson" class="{{ $input }} font-mono text-xs"></textarea>
                @error('definicaoJson') <p class="text-xs text-red-400">{{ $message }}</p> @enderror

                <div class="pt-3 border-t border-gray-800 space-y-2">
                    <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Versões</h4>
                    @foreach ($versions as $v)
                        <div wire:key="wfv-{{ $v->id }}" class="flex items-center justify-between text-xs py-1">
                            <span class="text-gray-300">v{{ $v->versao }} · {{ $v->status }}</span>
                            @if ($canAdmin && $v->status === 'archived')
                                <button type="button" wire:click="rollback({{ $v->versao }})" class="px-2.5 py-1 rounded-lg bg-gray-800 text-amber-300">Rollback</button>
                            @endif
                        </div>
                    @endforeach
                </div>
            @else
                <p class="text-sm text-gray-500">Selecione ou crie um workflow.</p>
            @endif
        </section>
    </div>

    <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-2">
        <h3 class="text-sm font-semibold text-white">Execuções Recentes ({{ $runs->count() }})</h3>
        @forelse ($runs as $run)
            <div wire:key="wfr-{{ $run->id }}" class="flex items-center justify-between text-xs py-1.5 border-b border-gray-800/60">
                <span class="text-gray-300">#{{ $run->id }} · {{ $run->status }} · step: {{ $run->current_step_id ?? '—' }}</span>
                @if ($canAdmin && in_array($run->status, ['waiting', 'waiting_approval'], true))
                    <button type="button" wire:click="cancelRun({{ $run->id }})" class="px-2.5 py-1 rounded-lg bg-red-600/20 text-red-300">Cancelar</button>
                @endif
            </div>
        @empty
            <p class="text-xs text-gray-500">Nenhuma execução registrada.</p>
        @endforelse
    </section>
</div>
