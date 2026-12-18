@php
    $input = 'ui-control';
    $fields = [
        ['model' => 'nomeVendedor','label' => 'sales_seller_name','hint' => 'sales_seller_name_hint', 'rows' => 0, 'placeholder' => 'sales_seller_name_placeholder'],
        ['model' => 'descricaoEmpresa','label' => 'sales_descricao','hint' => null,'rows' => 2, 'placeholder' => 'sales_descricao_placeholder'],
        ['model' => 'tipoClienteAlvo','label' => 'sales_cliente_ideal','hint' => null,'rows' => 2, 'placeholder' => 'sales_cliente_ideal_placeholder'],
        ['model' => 'ofertaPrincipal','label' => 'sales_oferta','hint' => null,'rows' => 0, 'placeholder' => 'sales_oferta_placeholder'],
        ['model' => 'problemaQueResolve', 'label' => 'sales_problema','hint' => null,'rows' => 2, 'placeholder' => 'sales_problema_placeholder'],
        ['model' => 'diferencial','label' => 'sales_diferencial','hint' => null,'rows' => 2, 'placeholder' => 'sales_diferencial_placeholder'],
        ['model' => 'provasSociais','label' => 'sales_provas','hint' => 'sales_provas_hint','rows' => 3, 'placeholder' => 'sales_provas_placeholder'],
        ['model' => 'ofertaDeEntrada','label' => 'sales_oferta_entrada', 'hint' => 'sales_oferta_entrada_hint', 'rows' => 0, 'placeholder' => 'sales_oferta_entrada_placeholder'],
        ['model' => 'segmentosExcluidos', 'label' => 'sales_excluidos','hint' => 'sales_excluidos_hint','rows' => 0, 'placeholder' => 'sales_excluidos_placeholder'],
        ['model' => 'linkTeste', 'label' => 'trial_link', 'hint' => 'conversion_hint', 'rows' => 0, 'placeholder' => 'conversion_placeholder'],
        ['model' => 'linkContratacao', 'label' => 'purchase_link', 'hint' => 'conversion_hint', 'rows' => 0, 'placeholder' => 'conversion_placeholder'],
        ['model' => 'linksPermitidos', 'label' => 'sales_links','hint' => 'sales_links_hint','rows' => 3, 'placeholder' => 'sales_links_placeholder'],
    ];
@endphp

<form wire:submit="salvar" class="space-y-4">
    @if (auth()->user()?->isMasterAdmin())
        @if ($feedback !== '')
            <div class="ui-alert ui-alert-success" role="status">{{ $feedback }}</div>
        @endif
        <details @if ($errors->has('aiEditBriefing')) open @endif>
            <summary class="cursor-pointer text-sm font-medium text-violet-200">Ajustar o perfil comercial com IA</summary>
            <div class="mt-3">
                <x-studio-ai-briefing id="sales-ai-edit" label="O que mudar no perfil comercial?" model="aiEditBriefing" audioModel="aiEditAudio"
                    placeholder="Ex.: O foco agora são clínicas odontológicas; a oferta de entrada é um diagnóstico gratuito de 30 minutos."
                    busy="Ajustando…" :actions="['reviseProfileWithAi' => 'Aplicar ajuste no formulário']" />
                <p class="ui-hint mt-2">A IA só preenche o formulário, sem inventar números. Revise e salve.</p>
            </div>
        </details>
    @endif
    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        @foreach ($fields as $field)
            <div @class(['md:col-span-2' => $field['rows'] > 0])>
                <label for="sales-{{ $field['model'] }}" class="ui-label">
                    {{ __('messages.' . $field['label']) }}
                </label>
                @if ($field['rows'] > 0)
                    <textarea id="sales-{{ $field['model'] }}" wire:model="{{ $field['model'] }}" rows="{{ $field['rows'] }}"
                              placeholder="{{ __('messages.' . $field['placeholder']) }}"
                              class="{{ $input }} resize-none" @error($field['model']) aria-invalid="true" aria-describedby="sales-{{ $field['model'] }}-error" @enderror></textarea>
                @else
                    <input id="sales-{{ $field['model'] }}" type="text" wire:model="{{ $field['model'] }}"
                           placeholder="{{ __('messages.' . $field['placeholder']) }}"
                           class="{{ $input }}" @error($field['model']) aria-invalid="true" aria-describedby="sales-{{ $field['model'] }}-error" @enderror>
                @endif
                @if ($field['hint'])
                    <p class="text-xs text-gray-500 mt-1">{{ __('messages.' . $field['hint']) }}</p>
                @endif
                @error($field['model']) <p id="sales-{{ $field['model'] }}-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
            </div>
        @endforeach
    </div>

    <div class="border-t border-gray-700 pt-4 space-y-4">
        <p class="text-sm text-gray-400">{{ __('messages.sales_context_hint') }}</p>
        @foreach (\App\Services\Prospecting\CommercialContext::FIELDS as $field => $limit)
            <div>
                <label for="sales-context-{{ $field }}" class="ui-label">
                    {{ __('messages.sales_context_' . $field) }}
                </label>
                <textarea id="sales-context-{{ $field }}" wire:model="contextoComercial.{{ $field }}"
                          rows="3" maxlength="{{ $limit }}"
                          placeholder="{{ __('messages.sales_context_' . $field . '_placeholder') }}"
                          class="{{ $input }} resize-y" @error('contextoComercial.' . $field) aria-invalid="true" aria-describedby="sales-context-{{ $field }}-error" @enderror></textarea>
                @error('contextoComercial.' . $field) <p id="sales-context-{{ $field }}-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
            </div>
        @endforeach
        @error('contextoComercial') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
    </div>

    <div class="border-t border-gray-700 pt-4 space-y-4">
        <div>
            <h3 class="ui-label">{{ __('messages.sales_approaches') }}</h3>
            <p class="text-sm text-gray-400">{{ __('messages.sales_approaches_hint') }}</p>
        </div>
        @foreach ($abordagensSegmento as $i => $row)
            <div class="grid grid-cols-1 md:grid-cols-[1fr_2fr_auto] gap-3 items-start" wire:key="abordagem-{{ $i }}">
                <div>
                    <label for="sales-abordagem-{{ $i }}-segmentos" class="ui-label">{{ __('messages.sales_approach_segments') }}</label>
                    <input id="sales-abordagem-{{ $i }}-segmentos" type="text" maxlength="200" wire:model="abordagensSegmento.{{ $i }}.segmentos"
                           placeholder="{{ __('messages.sales_approach_segments_placeholder') }}" class="{{ $input }}">
                </div>
                <div>
                    <label for="sales-abordagem-{{ $i }}-foco" class="ui-label">{{ __('messages.sales_approach_focus') }}</label>
                    <textarea id="sales-abordagem-{{ $i }}-foco" rows="2" maxlength="500" wire:model="abordagensSegmento.{{ $i }}.foco"
                              placeholder="{{ __('messages.sales_approach_focus_placeholder') }}" class="{{ $input }} resize-y"></textarea>
                    <label for="sales-abordagem-{{ $i }}-exemplos" class="ui-label mt-2">{{ __('messages.sales_approach_examples') }}</label>
                    <textarea id="sales-abordagem-{{ $i }}-exemplos" rows="3" maxlength="800" wire:model="abordagensSegmento.{{ $i }}.exemplos"
                              placeholder="{{ __('messages.sales_approach_examples_placeholder') }}" class="{{ $input }} resize-y"></textarea>
                </div>
                <button type="button" wire:click="removeAbordagem({{ $i }})" class="ui-btn ui-btn-ghost md:mt-6"
                        aria-label="{{ __('messages.sales_approach_remove') }}">{{ __('messages.sales_approach_remove') }}</button>
            </div>
        @endforeach
        @error('abordagensSegmento') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
        @if (count($abordagensSegmento) < \App\Services\Prospecting\ApproachProfile::MAX_OVERRIDES)
            <button type="button" wire:click="addAbordagem" class="ui-btn ui-btn-secondary">{{ __('messages.sales_approach_add') }}</button>
        @endif
    </div>

    <div class="flex justify-end">
        <button type="submit" wire:loading.attr="disabled"
                class="ui-btn ui-btn-primary">
            {{ __('messages.save') }}
        </button>
    </div>
</form>
