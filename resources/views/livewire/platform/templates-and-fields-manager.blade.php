@php
    $input = 'w-full px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-sm text-gray-200 focus:outline-none focus:border-green-500';
@endphp

<div class="space-y-6">
    @if ($feedback !== '')
        <div class="px-4 py-3 rounded-xl bg-emerald-500/10 border border-emerald-500/30 text-emerald-300 text-sm">
            {{ $feedback }}
        </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-4">
            <div>
                <h2 class="text-sm font-semibold text-white">Templates Comerciais Clonáveis</h2>
                <p class="text-xs text-gray-400 mt-1">
                    Clona agentes, workflows e campos personalizados sem sobrescrever customizações existentes.
                </p>
            </div>

            <div class="space-y-2.5">
                @foreach ($templates as $tpl)
                    <div wire:key="tpl-{{ $tpl->id }}" class="p-3.5 rounded-xl border border-gray-800 bg-gray-950/40 flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="text-sm font-medium text-white">{{ $tpl->nome }} <span class="text-xs text-gray-500">({{ $tpl->slug }})</span></p>
                            <p class="text-xs text-gray-400 mt-1">{{ $tpl->descricao }}</p>
                        </div>
                        @if ($canAdmin)
                            <button type="button" wire:click="applyTemplate('{{ $tpl->slug }}')"
                                    class="shrink-0 px-3 py-1.5 rounded-xl bg-gray-800 hover:bg-gray-700 text-xs font-medium text-gray-200 border border-gray-700">
                                Aplicar aqui
                            </button>
                        @endif
                    </div>
                @endforeach
            </div>

            @if ($canAdmin)
                <form wire:submit="provisionTenant" class="pt-4 border-t border-gray-800 space-y-3">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Provisionar Nova Empresa via Template</h3>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div>
                            <label for="prov-tpl" class="block text-xs text-gray-400 mb-1">Template</label>
                            <select id="prov-tpl" wire:model="templateSlug" class="{{ $input }}">
                                @foreach ($templates as $tpl)
                                    <option value="{{ $tpl->slug }}">{{ $tpl->nome }}</option>
                                @endforeach
                            </select>
                            @error('templateSlug') <p class="text-xs text-red-400 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="prov-empresa" class="block text-xs text-gray-400 mb-1">Nome da nova empresa</label>
                            <input id="prov-empresa" type="text" wire:model="novaEmpresaNome" placeholder="Ex.: Imobiliária Alfa" class="{{ $input }}">
                            @error('novaEmpresaNome') <p class="text-xs text-red-400 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div class="md:col-span-2">
                            <label for="prov-email" class="block text-xs text-gray-400 mb-1">E-mail do proprietário (usuário existente)</label>
                            <input id="prov-email" type="email" wire:model="ownerEmail" placeholder="cliente@empresa.com" class="{{ $input }}">
                            @error('ownerEmail') <p class="text-xs text-red-400 mt-1">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    <label class="flex items-center gap-2 text-xs text-gray-300">
                        <input type="checkbox" wire:model="criarBaseConhecimento">
                        Criar base de conhecimento inicial vinculada ao agente
                    </label>
                    <button type="submit" class="px-4 py-2 rounded-xl bg-green-600 hover:bg-green-500 text-white text-xs font-medium">
                        Provisionar Empresa
                    </button>
                </form>
            @endif
        </section>

        <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-4">
            <div>
                <h2 class="text-sm font-semibold text-white">Campos Personalizados Tipados ({{ $fields->count() }})</h2>
                <p class="text-xs text-gray-400 mt-1">
                    Atributos específicos deste tenant em leads e conversas sem migrations por cliente.
                </p>
            </div>

            <div class="space-y-2">
                @forelse ($fields as $field)
                    <div wire:key="cf-{{ $field->id }}" class="p-3 rounded-xl border border-gray-800 bg-gray-950/40 flex items-center justify-between gap-2">
                        <div class="min-w-0">
                            <p class="text-sm font-medium text-white truncate">
                                {{ $field->label }}
                                <span class="text-xs text-gray-500">({{ $field->entity_type }}.{{ $field->key }})</span>
                            </p>
                            <p class="text-xs text-gray-400">
                                tipo: {{ $field->field_type }}
                                @if ($field->required) · obrigatório @endif
                                · {{ $field->ativo ? 'ativo' : 'inativo' }}
                                @if ($field->field_type === 'enum' && !empty($field->options))
                                    · [{{ implode(', ', $field->options) }}]
                                @endif
                            </p>
                        </div>
                        @if ($canAdmin)
                            <button type="button" wire:click="toggleField({{ $field->id }})"
                                    class="text-xs px-2.5 py-1 rounded-lg bg-gray-800 hover:bg-gray-700 text-gray-300">
                                {{ $field->ativo ? 'Desativar' : 'Ativar' }}
                            </button>
                        @endif
                    </div>
                @empty
                    <p class="text-xs text-gray-500">Nenhum campo personalizado definido ainda.</p>
                @endforelse
            </div>

            @if ($canAdmin)
                <form wire:submit="saveCustomField" class="pt-4 border-t border-gray-800 space-y-3">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Definir Campo Personalizado</h3>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div>
                            <label for="cf-entity" class="block text-xs text-gray-400 mb-1">Entidade</label>
                            <select id="cf-entity" wire:model="entityType" class="{{ $input }}">
                                @foreach ($entityTypes as $et)
                                    <option value="{{ $et }}">{{ $et === 'lead' ? 'Lead / Contato' : 'Conversa' }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="cf-type" class="block text-xs text-gray-400 mb-1">Tipo</label>
                            <select id="cf-type" wire:model.live="fieldType" class="{{ $input }}">
                                @foreach ($fieldTypes as $ft)
                                    <option value="{{ $ft }}">{{ $ft }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="cf-key" class="block text-xs text-gray-400 mb-1">Chave (snake_case)</label>
                            <input id="cf-key" type="text" wire:model="fieldKey" placeholder="ex.: tipo_imovel" class="{{ $input }}">
                            @error('fieldKey') <p class="text-xs text-red-400 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="cf-label" class="block text-xs text-gray-400 mb-1">Rótulo</label>
                            <input id="cf-label" type="text" wire:model="fieldLabel" placeholder="Ex.: Tipo de imóvel" class="{{ $input }}">
                            @error('fieldLabel') <p class="text-xs text-red-400 mt-1">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    @if ($fieldType === 'enum')
                        <div>
                            <label for="cf-options" class="block text-xs text-gray-400 mb-1">Opções (separadas por vírgula)</label>
                            <input id="cf-options" type="text" wire:model="optionsCsv" placeholder="compra, locacao, temporada" class="{{ $input }}">
                        </div>
                    @endif
                    <label class="flex items-center gap-2 text-xs text-gray-300">
                        <input type="checkbox" wire:model="fieldRequired">
                        Campo obrigatório
                    </label>
                    <button type="submit" class="px-4 py-2 rounded-xl bg-green-600 hover:bg-green-500 text-white text-xs font-medium">
                        Salvar Campo
                    </button>
                </form>
            @endif
        </section>
    </div>
</div>
