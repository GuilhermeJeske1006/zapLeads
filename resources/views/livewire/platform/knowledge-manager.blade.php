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
            <h2 class="text-sm font-semibold text-white">Bases de Conhecimento ({{ $bases->count() }})</h2>
            <div class="space-y-2">
                @forelse ($bases as $kb)
                    <button type="button" wire:key="kb-{{ $kb->id }}" wire:click="selectBase({{ $kb->id }})"
                            class="w-full text-left p-3 rounded-xl border {{ $selectedBaseId === $kb->id ? 'border-green-500/50 bg-green-500/5' : 'border-gray-800 bg-gray-950/40' }}">
                        <p class="text-sm font-medium text-white">{{ $kb->nome }}</p>
                        <p class="text-xs text-gray-400">{{ $kb->retention_days ? "Retenção: {$kb->retention_days}d" : 'Sem expiração' }}</p>
                    </button>
                @empty
                    <p class="text-xs text-gray-500">Nenhuma base criada.</p>
                @endforelse
            </div>

            @if ($canAdmin)
                <form wire:submit="createBase" class="pt-4 border-t border-gray-800 space-y-3">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Nova Base</h3>
                    <input type="text" wire:model="novaBaseNome" placeholder="Nome (ex.: FAQ e Políticas)" class="{{ $input }}">
                    @error('novaBaseNome') <p class="text-xs text-red-400">{{ $message }}</p> @enderror
                    <input type="text" wire:model="novaBaseDescricao" placeholder="Descrição opcional" class="{{ $input }}">
                    <input type="number" wire:model="novaBaseRetencaoDias" placeholder="Retenção em dias (opcional)" min="1" max="3650" class="{{ $input }}">
                    <button type="submit" class="w-full py-2 rounded-xl bg-green-600 hover:bg-green-500 text-white text-sm font-medium">
                        Criar Base
                    </button>
                </form>
            @endif
        </section>

        <section class="lg:col-span-2 bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-5">
            @if ($selected)
                <div class="space-y-2">
                    <h3 class="text-sm font-semibold text-white">Documentos — {{ $selected->nome }}</h3>
                    @forelse ($documents as $doc)
                        <div wire:key="doc-{{ $doc->id }}" class="p-3 rounded-xl border border-gray-800 flex items-center justify-between gap-2 text-xs">
                            <div>
                                <p class="text-sm font-medium text-white">{{ $doc->titulo }}</p>
                                <p class="text-gray-400">Origem: {{ $doc->source_ref }} · {{ $doc->status }}</p>
                            </div>
                            @if ($canAdmin)
                                <div class="flex gap-2">
                                    <button type="button" wire:click="reindexDocument({{ $doc->id }})" class="px-2.5 py-1 rounded-lg bg-gray-800 text-gray-200">Reindexar</button>
                                    <button type="button" wire:click="deleteDocument({{ $doc->id }})" class="px-2.5 py-1 rounded-lg bg-red-600/20 text-red-300">Excluir</button>
                                </div>
                            @endif
                        </div>
                    @empty
                        <p class="text-xs text-gray-500">Nenhum documento indexado nesta base.</p>
                    @endforelse
                </div>

                @if ($canAdmin)
                    <form wire:submit="ingestDocument" class="pt-4 border-t border-gray-800 space-y-3">
                        <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Ingerir Documento</h4>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
                            <input type="text" wire:model="docTitulo" placeholder="Título do documento" class="{{ $input }}">
                            <input type="text" wire:model="docFonte" placeholder="Referência de origem (ex.: politica-trocas.md)" class="{{ $input }}">
                        </div>
                        @error('docTitulo') <p class="text-xs text-red-400">{{ $message }}</p> @enderror
                        <textarea rows="4" wire:model="docConteudo" placeholder="Conteúdo textual (não armazene preços/estoque em tempo real aqui)..." class="{{ $input }}"></textarea>
                        <button type="submit" class="px-4 py-2 rounded-xl bg-green-600 hover:bg-green-500 text-white text-xs font-medium">
                            Indexar Documento
                        </button>
                    </form>
                @endif

                <form wire:submit="testSearch" class="pt-4 border-t border-gray-800 space-y-2">
                    <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Testar Busca Isolada</h4>
                    <div class="flex gap-2">
                        <input type="text" wire:model="consultaTeste" placeholder="Digite uma pergunta..." class="{{ $input }}">
                        <button type="submit" class="px-4 py-2 rounded-xl bg-gray-800 hover:bg-gray-700 text-xs text-white border border-gray-700">Buscar</button>
                    </div>
                    @foreach ($resultadosTeste as $hit)
                        <div class="p-2.5 rounded-xl bg-gray-950 border border-gray-800 text-xs text-gray-300">
                            <p class="font-medium text-white">{{ $hit['titulo'] }} ({{ $hit['source_ref'] }})</p>
                            <p class="mt-1 text-gray-400">{{ $hit['content'] }}</p>
                        </div>
                    @endforeach
                </form>
            @else
                <p class="text-sm text-gray-500">Crie ou selecione uma base de conhecimento.</p>
            @endif
        </section>
    </div>
</div>
