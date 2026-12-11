@php
    $input = 'w-full px-3 py-2.5 bg-gray-800 border border-gray-700 rounded-xl text-sm text-gray-200 placeholder-gray-600 focus:outline-none focus:border-green-500 transition-colors';
@endphp

<div class="space-y-4">
    @forelse ($materials as $material)
        <div wire:key="material-{{ $material->id }}" class="flex gap-3 items-start border border-gray-800 rounded-xl p-3">
            <a href="{{ $material->url() }}" target="_blank" rel="noopener" class="shrink-0">
                <img src="{{ $material->url() }}" alt="{{ $material->titulo }}" class="w-24 h-24 object-cover rounded-lg">
            </a>
            <div class="flex-1 min-w-0">
                <p class="text-sm font-medium text-gray-200 break-words">{{ $material->titulo }}</p>
                <p class="text-xs text-gray-500 break-words">{{ $material->descricao }}</p>
                <div class="flex gap-4 mt-2">
                    <label class="flex items-center gap-1.5 text-xs text-gray-400">
                        <input type="checkbox" @checked($material->ativo) wire:click="alternar({{ $material->id }})" class="rounded">
                        {{ __('messages.materials_enabled') }}
                    </label>
                    <button type="button" wire:click="remover({{ $material->id }})" wire:confirm="{{ __('messages.materials_remove_confirm') }}"
                            class="text-xs text-red-400 hover:text-red-300">{{ __('messages.materials_remove') }}</button>
                </div>
            </div>
        </div>
    @empty
        <p class="text-sm text-gray-500">{{ __('messages.materials_empty') }}</p>
    @endforelse

    <form wire:submit="adicionar" class="space-y-3 border-t border-gray-700 pt-4">
        <div>
            <label for="material-titulo" class="block text-xs font-medium text-gray-400 mb-1.5">{{ __('messages.materials_name') }}</label>
            <input id="material-titulo" type="text" maxlength="80" wire:model="titulo" placeholder="{{ __('messages.materials_name_placeholder') }}" class="{{ $input }}">
            @error('titulo') <p class="text-red-400 text-xs mt-1">{{ $message }}</p> @enderror
        </div>
        <div>
            <label for="material-descricao" class="block text-xs font-medium text-gray-400 mb-1.5">{{ __('messages.materials_what') }}</label>
            <textarea id="material-descricao" rows="2" maxlength="300" wire:model="descricao" placeholder="{{ __('messages.materials_what_placeholder') }}" class="{{ $input }} resize-none"></textarea>
            @error('descricao') <p class="text-red-400 text-xs mt-1">{{ $message }}</p> @enderror
        </div>
        <div>
            <label for="material-arquivo" class="block text-xs font-medium text-gray-400 mb-1.5">{{ __('messages.materials_file') }}</label>
            <input id="material-arquivo" type="file" accept="image/png,image/jpeg" wire:model="arquivo" class="text-sm text-gray-400">
            @error('arquivo') <p class="text-red-400 text-xs mt-1">{{ $message }}</p> @enderror
        </div>
        <div class="flex justify-end">
            <button type="submit" wire:loading.attr="disabled" wire:target="arquivo,adicionar"
                    class="px-6 py-2.5 bg-green-600 hover:bg-green-500 disabled:opacity-50 text-white font-medium rounded-xl transition-colors">
                {{ __('messages.materials_add') }}
            </button>
        </div>
    </form>
</div>
