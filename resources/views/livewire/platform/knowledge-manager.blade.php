@php
    $input = 'w-full px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-sm text-gray-200 focus:outline-none focus:border-green-500';
    $docStatus = ['indexed' => 'Indexado', 'pending' => 'Pendente', 'deleted' => 'Excluído'];
@endphp

<div class="space-y-6">
    @if ($feedback !== '')
        <div class="px-4 py-3 rounded-xl bg-emerald-500/10 border border-emerald-500/30 text-emerald-300 text-sm">
            {{ $feedback }}
        </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-4">
            <div class="flex items-center justify-between gap-2">
                <h2 class="text-sm font-semibold text-white">Bases de Conhecimento ({{ $bases->count() }})</h2>
                @if ($canAdmin && $bases->isNotEmpty())
                    <button type="button" wire:click="purgeExpired" wire:loading.attr="disabled"
                            class="text-xs px-2.5 py-1 rounded-lg bg-gray-800 hover:bg-gray-700 text-gray-300 border border-gray-700">
                        Expurgar expirados
                    </button>
                @endif
            </div>
            <div class="space-y-2">
                @forelse ($bases as $kb)
                    <div wire:key="kb-{{ $kb->id }}" class="p-3 rounded-xl border {{ $selectedBaseId === $kb->id ? 'border-green-500/50 bg-green-500/5' : 'border-gray-800 bg-gray-950/40' }} flex items-center justify-between gap-2">
                        <button type="button" wire:click="selectBase({{ $kb->id }})" class="text-left flex-1 min-w-0">
                            <p class="text-sm font-medium text-white truncate">{{ $kb->nome }}</p>
                            <p class="text-xs text-gray-400">{{ $kb->retention_days ? "Retenção: {$kb->retention_days}d" : 'Sem expiração' }}</p>
                        </button>
                        @if ($canAdmin)
                            <button type="button" wire:click="deleteBase({{ $kb->id }})"
                                    wire:confirm="Excluir a base '{{ $kb->nome }}' e todos os seus documentos indexados?"
                                    class="shrink-0 text-xs px-2.5 py-1.5 rounded-lg bg-red-600/20 hover:bg-red-600/30 text-red-300">
                                Excluir
                            </button>
                        @endif
                    </div>
                @empty
                    <p class="text-xs text-gray-400">Nenhuma base criada.</p>
                @endforelse
            </div>

            @if ($canAdmin)
                <form wire:submit="createBase" class="pt-4 border-t border-gray-800 space-y-3">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Nova Base</h3>
                    <div>
                        <label for="kb-new-name" class="block text-xs text-gray-400 mb-1">Nome da base</label>
                        <input id="kb-new-name" type="text" wire:model="novaBaseNome" placeholder="Ex.: FAQ e Políticas" class="{{ $input }}">
                        @error('novaBaseNome') <p class="text-xs text-red-400 mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="kb-new-desc" class="block text-xs text-gray-400 mb-1">Descrição (opcional)</label>
                        <input id="kb-new-desc" type="text" wire:model="novaBaseDescricao" placeholder="Assuntos cobertos por esta base" class="{{ $input }}">
                    </div>
                    <div>
                        <label for="kb-new-retention" class="block text-xs text-gray-400 mb-1">Retenção em dias (opcional)</label>
                        <input id="kb-new-retention" type="number" wire:model="novaBaseRetencaoDias" placeholder="Ex.: 90" min="1" max="3650" class="{{ $input }}">
                    </div>
                    <button type="submit" wire:loading.attr="disabled" class="w-full py-2 rounded-xl bg-green-600 hover:bg-green-500 text-white text-sm font-medium">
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
                        <div wire:key="doc-{{ $doc->id }}" class="p-3 rounded-xl border border-gray-800 flex flex-wrap items-center justify-between gap-2 text-xs">
                            <div>
                                <p class="text-sm font-medium text-white">{{ $doc->titulo }}</p>
                                <p class="text-gray-400">Origem: {{ $doc->source_ref }} · {{ $docStatus[$doc->status] ?? $doc->status }}</p>
                            </div>
                            @if ($canAdmin)
                                <div class="flex gap-2">
                                    <button type="button" wire:click="reindexDocument({{ $doc->id }})" wire:loading.attr="disabled" class="px-3 py-1.5 rounded-lg bg-gray-800 hover:bg-gray-700 text-gray-200">Reindexar</button>
                                    <button type="button" wire:click="deleteDocument({{ $doc->id }})" wire:confirm="Remover o documento '{{ $doc->titulo }}' do índice?" class="px-3 py-1.5 rounded-lg bg-red-600/20 hover:bg-red-600/30 text-red-300">Excluir</button>
                                </div>
                            @endif
                        </div>
                    @empty
                        <p class="text-xs text-gray-400">Nenhum documento indexado nesta base.</p>
                    @endforelse
                </div>

                @if ($canAdmin)
                    <form wire:submit="ingestDocument" class="pt-4 border-t border-gray-800 space-y-3">
                        <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Ingerir Documento</h4>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                            <div>
                                <label for="doc-titulo" class="block text-xs text-gray-400 mb-1">Título do documento</label>
                                <input id="doc-titulo" type="text" wire:model="docTitulo" placeholder="Ex.: Política de Trocas" class="{{ $input }}">
                            </div>
                            <div>
                                <label for="doc-fonte" class="block text-xs text-gray-400 mb-1">Referência de origem</label>
                                <input id="doc-fonte" type="text" wire:model="docFonte" placeholder="Ex.: politica-trocas.md" class="{{ $input }}">
                            </div>
                        </div>
                        @error('docTitulo') <p class="text-xs text-red-400">{{ $message }}</p> @enderror
                        <div>
                            <label for="doc-arquivo" class="block text-xs text-gray-400 mb-1">Arquivo opcional (.txt, .md, .csv, .json até 512 KB)</label>
                            <input id="doc-arquivo" type="file" wire:model="docArquivo" accept=".txt,.md,.csv,.json" class="{{ $input }}">
                            @error('docArquivo') <p class="text-xs text-red-400 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="doc-conteudo" class="block text-xs text-gray-400 mb-1">Conteúdo textual</label>
                            <textarea id="doc-conteudo" rows="4" wire:model="docConteudo" placeholder="Ou cole o conteúdo textual aqui (não armazene preços/estoque em tempo real)..." class="{{ $input }}"></textarea>
                        </div>
                        <button type="submit" wire:loading.attr="disabled" wire:target="ingestDocument,docArquivo" class="px-4 py-2 rounded-xl bg-green-600 hover:bg-green-500 text-white text-xs font-medium disabled:opacity-60">
                            <span wire:loading.remove wire:target="ingestDocument">Indexar Documento</span>
                            <span wire:loading wire:target="ingestDocument">Indexando...</span>
                        </button>
                    </form>
                @endif

                <form wire:submit="testSearch" class="pt-4 border-t border-gray-800 space-y-2">
                    <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Testar Busca Isolada</h4>
                    <div class="flex gap-2">
                        <label for="kb-search-test" class="sr-only">Consulta de teste na base de conhecimento</label>
                        <input id="kb-search-test" type="text" wire:model="consultaTeste" placeholder="Digite uma pergunta..." class="{{ $input }}">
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
                <p class="text-sm text-gray-400">Crie ou selecione uma base de conhecimento.</p>
            @endif
        </section>
    </div>
</div>
