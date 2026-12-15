<fieldset class="space-y-4">
    <legend class="text-sm font-medium text-gray-200">{{ __('prospecting.source_receita') }}</legend>
    <p class="text-xs text-gray-400">{{ __('prospecting.receita_coverage', ['month' => $receitaCoverage['month'] ?? '—', 'states' => implode(', ', $receitaCoverage['states']) ?: '—']) }}</p>
    <p class="text-xs text-gray-400">{{ __('prospecting.receita_snapshot_hint') }}</p>
    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <div>
            <label for="receita-uf" class="block text-sm text-gray-200">{{ __('prospecting.state') }}</label>
            <select id="receita-uf" wire:model="receitaUf" class="ui-control">
                <option value="">—</option>
                @foreach ($receitaCoverage['states'] as $state)
                    <option value="{{ $state }}">{{ $state }}</option>
                @endforeach
            </select>
            @error('receitaUf') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
        </div>
        <div>
            <label for="receita-city" class="block text-sm text-gray-200">{{ __('prospecting.city') }}</label>
            <input id="receita-city" wire:model="receitaMunicipio" maxlength="100" class="ui-control" required>
            @error('receitaMunicipio') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
        </div>
    </div>
    <div>
        <label for="receita-cnaes" class="block text-sm text-gray-200">{{ __('prospecting.cnaes') }}</label>
        <input id="receita-cnaes" wire:model="receitaCnaes" maxlength="250" class="ui-control" placeholder="9602-5/01, 9602-5/02" aria-describedby="receita-cnaes-hint" required>
        <p id="receita-cnaes-hint" class="text-xs text-gray-400">{{ __('prospecting.cnaes_hint') }}</p>
        @error('receitaCnaes') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
    </div>
    <fieldset>
        <legend class="text-sm text-gray-200">{{ __('prospecting.company_sizes') }}</legend>
        <div class="flex flex-wrap gap-4 mt-1">
            @foreach (['MEI', 'ME', 'EPP', 'DEMAIS'] as $size)
                <label class="text-sm text-gray-300"><input type="checkbox" wire:model="receitaPortes" value="{{ $size }}" class="accent-emerald-500"> {{ $size }}</label>
            @endforeach
        </div>
        @error('receitaPortes') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
    </fieldset>
    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        @foreach (['receitaAberturaDesde' => 'opened_from', 'receitaAberturaAte' => 'opened_until'] as $property => $label)
            <div>
                <label for="{{ $property }}" class="block text-sm text-gray-200">{{ __('prospecting.' . $label) }}</label>
                <input id="{{ $property }}" type="date" wire:model="{{ $property }}" class="ui-control">
                @error($property) <p class="ui-error" role="alert">{{ $message }}</p> @enderror
            </div>
        @endforeach
    </div>
</fieldset>
