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
