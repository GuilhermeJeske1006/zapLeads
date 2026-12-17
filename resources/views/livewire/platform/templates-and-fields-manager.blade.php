@php
    $input = 'ui-control';
@endphp

<div class="space-y-6">
    @if ($feedback !== '')
        <div class="ui-alert ui-alert-success" role="status">
            {{ $feedback }}
        </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <section class="ui-card space-y-4">
            <div>
                <h2 class="text-sm font-semibold text-white">{{ __('Templates Comerciais Clonáveis') }}</h2>
                <p class="text-xs text-gray-400 mt-1">
                    {{ __('Clona agentes, workflows e campos personalizados sem sobrescrever customizações existentes.') }}
                </p>
            </div>

            <div class="space-y-2.5">
                @foreach ($templates as $tpl)
                    <div wire:key="tpl-{{ $tpl->id }}" class="p-3.5 rounded-xl border border-gray-800 bg-gray-950/40 flex flex-wrap sm:flex-nowrap items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="text-sm font-medium text-white break-words">{{ $tpl->nome }} <span class="text-xs text-gray-500">({{ $tpl->slug }})</span></p>
                            <p class="text-xs text-gray-400 mt-1 break-words">{{ $tpl->descricao }}</p>
                        </div>
                        @if ($canAdmin)
                            <button type="button" wire:click="applyTemplate('{{ $tpl->slug }}')"
                                    class="ui-btn ui-btn-sm ui-btn-secondary shrink-0">
                                {{ __('Aplicar aqui') }}
                            </button>
                        @endif
                    </div>
                @endforeach
            </div>

            @if ($isSuperAdmin)
                <form wire:submit="provisionTenant" class="pt-4 border-t border-gray-800 space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-violet-300">{{ __('Provisionar Nova Empresa via Template (Exclusivo Superadmin)') }}</h3>
                        <a href="{{ route('admin.tenants.create') }}" class="text-xs text-emerald-400 hover:underline">
                            {{ __('Abrir assistente completo →') }}
                        </a>
                    </div>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div>
                            <label for="prov-tpl" class="ui-label">{{ __('Template') }}</label>
                            <select id="prov-tpl" wire:model="templateSlug" class="{{ $input }}" @error('templateSlug') aria-invalid="true" aria-describedby="prov-tpl-error" @enderror>
                                @foreach ($templates as $tpl)
                                    <option value="{{ $tpl->slug }}">{{ $tpl->nome }}</option>
                                @endforeach
                            </select>
                            @error('templateSlug') <p id="prov-tpl-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="prov-empresa" class="ui-label">{{ __('Nome da nova empresa') }}</label>
                            <input id="prov-empresa" type="text" wire:model="novaEmpresaNome" placeholder="{{ __('Ex.: Imobiliária Alfa') }}" class="{{ $input }}" @error('novaEmpresaNome') aria-invalid="true" aria-describedby="prov-empresa-error" @enderror>
                            @error('novaEmpresaNome') <p id="prov-empresa-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                        <div class="md:col-span-2">
                            <label for="prov-email" class="ui-label">{{ __('E-mail do proprietário (usuário existente)') }}</label>
                            <input id="prov-email" type="email" wire:model="ownerEmail" placeholder="cliente@empresa.com" class="{{ $input }}" @error('ownerEmail') aria-invalid="true" aria-describedby="prov-email-error" @enderror>
                            @error('ownerEmail') <p id="prov-email-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    <label class="flex items-center gap-2 text-xs text-gray-300">
                        <input type="checkbox" wire:model="criarBaseConhecimento">
                        {{ __('Criar base de conhecimento inicial vinculada ao agente') }}
                    </label>
                    <button type="submit" class="ui-btn ui-btn-sm ui-btn-primary">
                        {{ __('Provisionar Empresa') }}
                    </button>
                </form>
            @endif
        </section>

        <section class="ui-card space-y-4">
            <div>
                <h2 class="text-sm font-semibold text-white">Campos Personalizados Tipados ({{ $fields->count() }})</h2>
                <p class="text-xs text-gray-400 mt-1">
                    {{ __('Atributos específicos deste tenant em leads e conversas sem migrations por cliente.') }}
                </p>
            </div>

            <div class="space-y-2">
                @forelse ($fields as $field)
                    <div wire:key="cf-{{ $field->id }}" class="p-3 rounded-xl border border-gray-800 bg-gray-950/40 flex flex-wrap items-center justify-between gap-2">
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-baseline gap-x-1.5 gap-y-0.5">
                                <span class="text-sm font-medium text-white break-words">{{ $field->label }}</span>
                                <span class="text-xs text-gray-500 break-all">({{ $field->entity_type }}.{{ $field->key }})</span>
                            </div>
                            <p class="text-xs text-gray-400 break-words mt-0.5">
                                tipo: {{ $field->field_type }} · {{ $field->filled_count }} registros preenchidos
                                @if ($field->required) · obrigatório @endif
                                · {{ $field->ativo ? 'ativo' : 'inativo' }}
                                @if ($field->field_type === 'enum' && !empty($field->options))
                                    · [{{ implode(', ', $field->options) }}]
                                @endif
                            </p>
                        </div>
                        @if ($canAdmin)
                            <div class="flex shrink-0 gap-1.5">
                                <button type="button" wire:click="editField({{ $field->id }})" aria-label="Editar o campo {{ $field->label }}"
                                        class="ui-btn ui-btn-sm ui-btn-secondary">
                                    {{ __('Editar') }}
                                </button>
                                <button type="button" wire:click="toggleField({{ $field->id }})"
                                        class="ui-btn ui-btn-sm ui-btn-secondary">
                                    {{ $field->ativo ? 'Desativar' : 'Ativar' }}
                                </button>
                                <button type="button" wire:click="deleteField({{ $field->id }})" wire:loading.attr="disabled"
                                        wire:confirm="Excluir o campo '{{ $field->label }}' e todos os valores preenchidos nele? Esta ação não pode ser desfeita."
                                        aria-label="Excluir o campo {{ $field->label }}"
                                        class="ui-btn ui-btn-sm ui-btn-danger-soft">
                                    {{ __('Excluir') }}
                                </button>
                            </div>
                        @endif
                    </div>
                @empty
                    <p class="text-xs text-gray-500">{{ __('Nenhum campo personalizado definido ainda.') }}</p>
                @endforelse
            </div>

            @if ($canAdmin)
                @if ($editingFieldId)
                    <x-studio-ai-briefing id="field-ai-edit" label="O que mudar neste campo?" model="aiEditBriefing" audioModel="aiEditAudio"
                        placeholder="Ex.: Acrescente a opção 'próximo mês' e deixe o campo opcional."
                        busy="Ajustando…" :actions="['reviseFieldWithAi' => 'Ajustar campo']" />
                @else
                    <x-studio-ai-briefing id="field-ai-briefing" label="Descreva o campo personalizado"
                        placeholder="Ex.: No lead, adicione um campo obrigatório de urgência, com as opções hoje, esta semana e sem prazo."
                        :actions="['generateFieldDraft' => 'Gerar prévia do campo']" />
                @endif
                <form wire:submit="saveCustomField" class="pt-4 border-t border-gray-800 space-y-3">
                    <div class="flex items-center justify-between gap-2">
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">{{ $editingFieldId ? 'Editar campo' : __('Definir Campo Personalizado') }}</h3>
                        @if ($editingFieldId)
                            <button type="button" wire:click="cancelFieldEdit" class="ui-btn ui-btn-sm ui-btn-ghost">{{ __('Cancelar edição') }}</button>
                        @endif
                    </div>
                    @if ($editingFieldId)
                        <p class="ui-hint">Entidade e chave não mudam (os valores já salvos usam essa chave). Mudar o tipo não converte valores antigos.</p>
                    @endif
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div>
                            <label for="cf-entity" class="ui-label">{{ __('Entidade') }}</label>
                            <select id="cf-entity" wire:model="entityType" class="{{ $input }}" @disabled($editingFieldId)>
                                @foreach ($entityTypes as $et)
                                    <option value="{{ $et }}">{{ $et === 'lead' ? __('Lead / Contato') : __('Conversa') }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="cf-type" class="ui-label">{{ __('Tipo') }}</label>
                            <select id="cf-type" wire:model.live="fieldType" class="{{ $input }}">
                                @foreach ($fieldTypes as $ft)
                                    <option value="{{ $ft }}">{{ $ft }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="cf-key" class="ui-label">Chave (snake_case)</label>
                            <input id="cf-key" type="text" wire:model="fieldKey" placeholder="ex.: tipo_imovel" class="{{ $input }}" @if ($editingFieldId) readonly aria-readonly="true" @endif @error('fieldKey') aria-invalid="true" aria-describedby="cf-key-error" @enderror>
                            @error('fieldKey') <p id="cf-key-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="cf-label" class="ui-label">{{ __('Rótulo') }}</label>
                            <input id="cf-label" type="text" wire:model="fieldLabel" placeholder="{{ __('Ex.: Tipo de imóvel') }}" class="{{ $input }}" @error('fieldLabel') aria-invalid="true" aria-describedby="cf-label-error" @enderror>
                            @error('fieldLabel') <p id="cf-label-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    @if ($fieldType === 'enum')
                        <div>
                            <label for="cf-options" class="ui-label">{{ __('Opções (separadas por vírgula)') }}</label>
                            <input id="cf-options" type="text" wire:model="optionsCsv" placeholder="compra, locacao, temporada" class="{{ $input }}">
                        </div>
                    @endif
                    <label class="flex items-center gap-2 text-xs text-gray-300">
                        <input type="checkbox" wire:model="fieldRequired">
                        {{ __('Campo obrigatório') }}
                    </label>
                    <button type="submit" class="ui-btn ui-btn-sm ui-btn-primary">
                        {{ $editingFieldId ? 'Salvar alterações' : __('Salvar Campo') }}
                    </button>
                </form>
            @endif
        </section>
    </div>
</div>
