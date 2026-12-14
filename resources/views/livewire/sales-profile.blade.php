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
    ];
@endphp

<form wire:submit="salvar" class="space-y-4">
    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        @foreach ($fields as $field)
            <div @class(['md:col-span-2' => $field['rows'] > 0])>
                <label for="sales-{{ $field['model'] }}" class="ui-label">
                    {{ __('messages.' . $field['label']) }}
                </label>
                @if ($field['rows'] > 0)
                    <textarea id="sales-{{ $field['model'] }}" wire:model="{{ $field['model'] }}" rows="{{ $field['rows'] }}"
                              placeholder="{{ __('messages.' . $field['placeholder']) }}"
                              class="{{ $input }} resize-none"></textarea>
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

    <div class="flex justify-end">
        <button type="submit" wire:loading.attr="disabled"
                class="ui-btn ui-btn-primary">
            {{ __('messages.save') }}
        </button>
    </div>
</form>
