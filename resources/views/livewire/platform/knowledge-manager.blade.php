@php
    $input = 'ui-control';
    $docStatus = ['indexed' => __('Indexado'), 'pending' => __('Pendente'), 'deleted' => __('Excluído')];
@endphp

<div class="space-y-6">
    @if ($feedback !== '')
        <div class="ui-alert ui-alert-success" role="status">
            {{ $feedback }}
        </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <section class="ui-card space-y-4">
            <div class="flex items-center justify-between gap-2">
                <h2 class="text-sm font-semibold text-white">Bases de Conhecimento ({{ $bases->count() }})</h2>
                @if ($canAdmin && $bases->isNotEmpty())
                    <button type="button" wire:click="purgeExpired" wire:loading.attr="disabled"
                            class="ui-btn ui-btn-sm ui-btn-secondary">
                        {{ __('Expurgar expirados') }}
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
                            <div class="flex shrink-0 gap-1.5">
                                <button type="button" wire:click="editBase({{ $kb->id }})" aria-label="Editar a base {{ $kb->nome }}"
                                        class="ui-btn ui-btn-sm ui-btn-secondary">
                                    {{ __('Editar') }}
                                </button>
                                <button type="button" wire:click="deleteBase({{ $kb->id }})"
                                        wire:confirm="Excluir a base '{{ $kb->nome }}' e todos os seus documentos indexados?"
                                        aria-label="Excluir a base {{ $kb->nome }}"
                                        class="ui-btn ui-btn-sm ui-btn-danger-soft">
                                    {{ __('Excluir') }}
                                </button>
                            </div>
                        @endif
                    </div>
                @empty
                    <p class="text-xs text-gray-400">{{ __('Nenhuma base criada.') }}</p>
                @endforelse
            </div>

            @if ($canAdmin)
                @if (auth()->user()?->isMasterAdmin())
                    @if ($editingBaseId)
                        <x-studio-ai-briefing id="knowledge-ai-edit" label="O que mudar nesta base?" model="aiEditBriefing" audioModel="aiEditAudio"
                            placeholder="Ex.: Amplie o escopo para incluir garantia e assistência técnica."
                            busy="Ajustando…" :actions="['reviseBaseWithAi' => 'Ajustar base']" />
                    @else
                        <x-studio-ai-briefing id="knowledge-ai-briefing" label="Descreva a base de conhecimento"
                            placeholder="Ex.: Crie uma base para orientar a equipe sobre trocas, prazos e devoluções."
                            :actions="['generateKnowledgeDraft' => 'Gerar prévia da base']" />
                    @endif
                @endif
                <form wire:submit="createBase" class="pt-4 border-t border-gray-800 space-y-3">
                    <div class="flex items-center justify-between gap-2">
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">{{ $editingBaseId ? 'Editar base' : __('Nova Base') }}</h3>
                        @if ($editingBaseId)
                            <button type="button" wire:click="cancelBaseEdit" class="ui-btn ui-btn-sm ui-btn-ghost">{{ __('Cancelar edição') }}</button>
                        @endif
                    </div>
                    <div>
                        <label for="kb-new-name" class="ui-label">{{ __('Nome da base') }}</label>
                        <input id="kb-new-name" type="text" wire:model="novaBaseNome" placeholder="{{ __('Ex.: FAQ e Políticas') }}" class="{{ $input }}" @error('novaBaseNome') aria-invalid="true" aria-describedby="kb-new-name-error" @enderror>
                        @error('novaBaseNome') <p id="kb-new-name-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="kb-new-desc" class="ui-label">{{ __('Descrição (opcional)') }}</label>
                        <input id="kb-new-desc" type="text" wire:model="novaBaseDescricao" placeholder="{{ __('Assuntos cobertos por esta base') }}" class="{{ $input }}">
                    </div>
                    <div>
                        <label for="kb-new-retention" class="ui-label">{{ __('Retenção em dias (opcional)') }}</label>
                        <input id="kb-new-retention" type="number" wire:model="novaBaseRetencaoDias" placeholder="Ex.: 90" min="1" max="3650" class="{{ $input }}">
                    </div>
                    <button type="submit" wire:loading.attr="disabled" class="ui-btn ui-btn-primary w-full">
                        {{ $editingBaseId ? 'Salvar alterações' : __('Criar Base') }}
                    </button>
                </form>
            @endif
        </section>

        <section class="ui-card lg:col-span-2 space-y-5">
            @if ($selected)
                <div class="space-y-2">
                    <h3 class="text-sm font-semibold text-white">Documentos — {{ $selected->nome }}</h3>
                    @forelse ($documents as $doc)
                        <div wire:key="doc-{{ $doc->id }}" class="p-3 rounded-xl border border-gray-800 flex flex-wrap items-center justify-between gap-2 text-xs">
                            <div>
                                <p class="text-sm font-medium text-white">{{ $doc->titulo }}</p>
                                <p class="text-gray-400">Origem: {{ $doc->source_ref }} · {{ $docStatus[$doc->status] ?? $doc->status }}</p>
                                <p class="text-gray-400">
                                    {{ $doc->tipo === \App\Models\Document::TIPO_PRECO ? __('Preços') : __('Geral') }}
                                    @if ($doc->revisado_em) · {{ __('Revisado em :data', ['data' => $doc->revisado_em->format('d/m/Y')]) }} @endif
                                    @if ($doc->responsavel) · {{ $doc->responsavel }} @endif
                                    @if ($doc->valido_ate)
                                        · @if ($doc->valido_ate->isPast())
                                            <span class="ui-badge ui-badge-red">{{ __('Vencido em :data — fora das respostas', ['data' => $doc->valido_ate->format('d/m/Y')]) }}</span>
                                        @else
                                            {{ __('Válido até :data', ['data' => $doc->valido_ate->format('d/m/Y')]) }}
                                        @endif
                                    @endif
                                </p>
                            </div>
                            @if ($canAdmin)
                                <div class="flex gap-2">
                                    <button type="button" wire:click="reindexDocument({{ $doc->id }})" wire:loading.attr="disabled" class="ui-btn ui-btn-sm ui-btn-secondary">{{ __('Reindexar') }}</button>
                                    <button type="button" wire:click="deleteDocument({{ $doc->id }})" wire:confirm="Remover o documento '{{ $doc->titulo }}' do índice?" class="ui-btn ui-btn-sm ui-btn-danger-soft">{{ __('Excluir') }}</button>
                                </div>
                            @endif
                        </div>
                    @empty
                        <p class="text-xs text-gray-400">{{ __('Nenhum documento indexado nesta base.') }}</p>
                    @endforelse
                </div>

                @if ($canAdmin)
                    <form wire:submit="ingestDocument" class="pt-4 border-t border-gray-800 space-y-3">
                        <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-400">{{ __('Ingerir Documento') }}</h4>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                            <div>
                                <label for="doc-titulo" class="ui-label">{{ __('Título do documento') }}</label>
                                <input id="doc-titulo" type="text" wire:model="docTitulo" placeholder="{{ __('Ex.: Política de Trocas') }}" class="{{ $input }}" @error('docTitulo') aria-invalid="true" aria-describedby="doc-titulo-error" @enderror>
                            </div>
                            <div>
                                <label for="doc-fonte" class="ui-label">{{ __('Referência de origem') }}</label>
                                <input id="doc-fonte" type="text" wire:model="docFonte" placeholder="{{ __('Ex.: politica-trocas.md') }}" class="{{ $input }}">
                            </div>
                        </div>
                        @error('docTitulo') <p id="doc-titulo-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                            <div>
                                <label for="doc-tipo" class="ui-label">{{ __('Tipo') }}</label>
                                <select id="doc-tipo" wire:model.live="docTipo" class="{{ $input }}">
                                    <option value="geral">{{ __('Geral') }}</option>
                                    <option value="preco">{{ __('Preços (o agente só cita preço deste tipo, dentro da validade)') }}</option>
                                </select>
                            </div>
                            <div>
                                <label for="doc-valido-ate" class="ui-label">{{ __('Válido até') }}{{ $docTipo === 'preco' ? ' *' : '' }}</label>
                                <input id="doc-valido-ate" type="date" wire:model="docValidoAte" class="{{ $input }}" @error('docValidoAte') aria-invalid="true" aria-describedby="doc-valido-ate-error" @enderror>
                                @error('docValidoAte') <p id="doc-valido-ate-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="doc-responsavel" class="ui-label">{{ __('Responsável') }}</label>
                                <input id="doc-responsavel" type="text" maxlength="100" wire:model="docResponsavel" class="{{ $input }}" @error('docResponsavel') aria-invalid="true" aria-describedby="doc-responsavel-error" @enderror>
                                @error('docResponsavel') <p id="doc-responsavel-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                            </div>
                        </div>
                        <div>
                            <label for="doc-arquivo" class="ui-label">{{ __('Arquivo opcional (.txt, .md, .csv, .json até 512 KB)') }}</label>
                            <input id="doc-arquivo" type="file" wire:model="docArquivo" accept=".txt,.md,.csv,.json" class="{{ $input }}" @error('docArquivo') aria-invalid="true" aria-describedby="doc-arquivo-error" @enderror>
                            @error('docArquivo') <p id="doc-arquivo-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="doc-conteudo" class="ui-label">{{ __('Conteúdo textual') }}</label>
                            <textarea id="doc-conteudo" rows="4" wire:model="docConteudo" placeholder="{{ __('Ou cole o conteúdo textual aqui (não armazene preços/estoque em tempo real)...') }}" class="{{ $input }}"></textarea>
                        </div>
                        <button type="submit" wire:loading.attr="disabled" wire:target="ingestDocument,docArquivo" class="ui-btn ui-btn-sm ui-btn-primary">
                            <span wire:loading.remove wire:target="ingestDocument">{{ __('Indexar Documento') }}</span>
                            <span wire:loading wire:target="ingestDocument">{{ __('Indexando...') }}</span>
                        </button>
                    </form>
                @endif

                <form wire:submit="testSearch" class="pt-4 border-t border-gray-800 space-y-2">
                    <h4 class="text-xs font-semibold uppercase tracking-wider text-gray-400">{{ __('Testar Busca Isolada') }}</h4>
                    <div class="flex gap-2">
                        <label for="kb-search-test" class="sr-only">{{ __('Consulta de teste na base de conhecimento') }}</label>
                        <input id="kb-search-test" type="text" wire:model="consultaTeste" placeholder="{{ __('Digite uma pergunta...') }}" class="{{ $input }}">
                        <button type="submit" class="ui-btn ui-btn-sm ui-btn-secondary">{{ __('Buscar') }}</button>
                    </div>
                    @foreach ($resultadosTeste as $hit)
                        <div class="p-2.5 rounded-xl bg-gray-950 border border-gray-800 text-xs text-gray-300">
                            <p class="font-medium text-white">{{ $hit['titulo'] }} ({{ $hit['source_ref'] }})</p>
                            <p class="mt-1 text-gray-400">{{ $hit['content'] }}</p>
                        </div>
                    @endforeach
                </form>
            @else
                <p class="text-sm text-gray-400">{{ __('Crie ou selecione uma base de conhecimento.') }}</p>
            @endif
        </section>
    </div>
</div>
