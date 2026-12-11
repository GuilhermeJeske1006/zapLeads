<div>
    {{-- Header --}}
    <div class="flex items-center justify-between mb-6">
        <h2 class="text-lg font-semibold text-white">{{ __('messages.products') }}</h2>
        <button wire:click="openCreate"
                class="px-4 py-2 bg-green-600 hover:bg-green-500 text-white text-sm font-medium rounded-xl transition-colors flex items-center gap-2">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/>
            </svg>
            {{ __('messages.add_product') }}
        </button>
    </div>

    {{-- Grid --}}
    <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-4">
        @forelse ($produtos as $produto)
            <div class="bg-gray-900 border border-gray-800 rounded-2xl overflow-hidden group">
                <div class="aspect-square bg-gray-800 relative overflow-hidden">
                    <img src="{{ $produto->imagem_url }}"
                         alt="{{ $produto->nome }}"
                         class="w-full h-full object-cover transition-transform duration-300 group-hover:scale-105"
                         onerror="this.src='https://ui-avatars.com/api/?name={{ urlencode($produto->nome) }}&background=1f2937&color=9ca3af'">
                    <div class="absolute top-2 right-2 flex gap-1">
                        <button wire:click="openEdit({{ $produto->id }})"
                                aria-label="{{ __('messages.edit') }}: {{ $produto->nome }}"
                                class="w-7 h-7 bg-gray-900/80 hover:bg-gray-800 rounded-lg flex items-center justify-center opacity-0 group-hover:opacity-100 transition-opacity focus:outline-none focus-visible:ring-2 focus-visible:ring-white focus:opacity-100">
                            <svg class="w-3.5 h-3.5 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/>
                            </svg>
                        </button>
                        <button wire:click="delete({{ $produto->id }})"
                                wire:confirm="{{ __('messages.confirm_delete') }}"
                                aria-label="{{ __('messages.delete') }}: {{ $produto->nome }}"
                                class="w-7 h-7 bg-red-900/80 hover:bg-red-800 rounded-lg flex items-center justify-center opacity-0 group-hover:opacity-100 transition-opacity focus:outline-none focus-visible:ring-2 focus-visible:ring-red-400 focus:opacity-100">
                            <svg class="w-3.5 h-3.5 text-red-300" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/>
                            </svg>
                        </button>
                    </div>
                </div>
                <div class="p-3">
                    <div class="flex items-start justify-between gap-2">
                        <p class="text-sm font-medium text-white leading-tight truncate">{{ $produto->nome }}</p>
                        <button wire:click="toggleAtivo({{ $produto->id }})"
                                aria-label="{{ $produto->ativo ? __('messages.deactivate') : __('messages.activate') }}: {{ $produto->nome }}"
                                aria-pressed="{{ $produto->ativo ? 'true' : 'false' }}"
                                class="flex-shrink-0 w-4 h-4 rounded-full mt-0.5 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-offset-gray-900 focus-visible:ring-green-400
                                       {{ $produto->ativo ? 'bg-green-500' : 'bg-gray-600' }}">
                        </button>
                    </div>
                    <p class="text-sm font-bold text-green-400 mt-1">{{ $produto->preco_formatado }}</p>
                </div>
            </div>
        @empty
            <div class="col-span-full text-center py-12 text-gray-500">
                {{ __('messages.no_products') }}
            </div>
        @endforelse
    </div>

    {{ $produtos->links() }}

    {{-- Modal --}}
    @if ($showModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 backdrop-blur-sm"
             x-data x-init x-on:keydown.escape.window="$wire.set('showModal', false)">
            <div class="bg-gray-900 border border-gray-800 rounded-2xl w-full max-w-md mx-4 shadow-2xl">
                <div class="flex items-center justify-between px-6 py-4 border-b border-gray-800">
                    <h3 class="text-base font-semibold text-white">
                        {{ $editingId ? __('messages.edit_product') : __('messages.add_product') }}
                    </h3>
                    <button wire:click="$set('showModal', false)"
                            aria-label="{{ __('messages.close') }}"
                            class="w-8 h-8 flex items-center justify-center text-gray-400 hover:text-white hover:bg-gray-800 rounded-lg transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-300">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                        </svg>
                    </button>
                </div>
                <div class="px-6 py-5 space-y-4">
                    <div>
                        <label for="produto-nome" class="block text-xs font-medium text-gray-400 mb-1.5">{{ __('messages.name') }}</label>
                        <input id="produto-nome" wire:model="nome" type="text"
                               class="w-full px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-sm text-gray-200 focus:outline-none focus:border-green-500 transition-colors">
                        @error('nome') <p class="text-red-400 text-xs mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="produto-preco" class="block text-xs font-medium text-gray-400 mb-1.5">{{ __('messages.price') }}</label>
                        <input id="produto-preco" wire:model="preco" type="number" step="0.01" min="0"
                               class="w-full px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-sm text-gray-200 focus:outline-none focus:border-green-500 transition-colors">
                        @error('preco') <p class="text-red-400 text-xs mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="produto-descricao" class="block text-xs font-medium text-gray-400 mb-1.5">{{ __('messages.description') }}</label>
                        <textarea id="produto-descricao" wire:model="descricao" rows="3"
                                  class="w-full px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-sm text-gray-200 focus:outline-none focus:border-green-500 transition-colors resize-none"></textarea>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-400 mb-1.5">{{ __('messages.image') }}</label>
                        <div x-data="{ preview: null, currentUrl: '{{ $currentImageUrl }}' }" class="flex items-center gap-3">
                            <div class="shrink-0 w-20 h-20 rounded-xl overflow-hidden bg-gray-800 border border-gray-700 flex items-center justify-center">
                                <img x-show="preview || currentUrl"
                                     :src="preview || currentUrl"
                                     alt=""
                                     class="w-full h-full object-cover"
                                     @if(!$currentImageUrl) style="display:none" @endif>
                                <svg x-show="!preview && !currentUrl"
                                     class="w-7 h-7 text-gray-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"
                                     @if($currentImageUrl) style="display:none" @endif>
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                                          d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                                </svg>
                            </div>
                            <label class="flex-1 flex flex-col items-center justify-center h-20 border-2 border-dashed border-gray-700 hover:border-green-600/50 rounded-xl cursor-pointer bg-gray-800/50 hover:bg-gray-800 transition-colors group">
                                <div class="flex items-center gap-2 text-gray-400 group-hover:text-gray-300 transition-colors">
                                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/>
                                    </svg>
                                    <span x-show="!preview && !currentUrl" class="text-sm" @if($currentImageUrl) style="display:none" @endif>{{ __('messages.upload_image') }}</span>
                                    <span x-show="preview || currentUrl" class="text-sm" @if(!$currentImageUrl) style="display:none" @endif>{{ __('messages.change_image') }}</span>
                                </div>
                                <p class="text-xs text-gray-600 mt-1">PNG, JPG, WebP — max 2MB</p>
                                <input wire:model="imagem" type="file" accept="image/*" class="hidden"
                                       @change="preview = $event.target.files[0] ? URL.createObjectURL($event.target.files[0]) : null; currentUrl = currentUrl || ''">
                            </label>
                        </div>
                        @error('imagem') <p class="text-red-400 text-xs mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex items-center gap-3">
                        <input wire:model="ativo" type="checkbox" id="ativo" class="w-4 h-4 accent-green-500">
                        <label for="ativo" class="text-sm text-gray-300">{{ __('messages.active') }}</label>
                    </div>
                </div>
                <div class="px-6 py-4 border-t border-gray-800 flex justify-end gap-3">
                    <button wire:click="$set('showModal', false)"
                            class="px-4 py-2 text-sm text-gray-400 hover:text-white transition-colors">
                        {{ __('messages.cancel') }}
                    </button>
                    <button wire:click="save"
                            wire:loading.attr="disabled"
                            class="px-4 py-2 bg-green-600 hover:bg-green-500 text-white text-sm font-medium rounded-xl transition-colors">
                        <span wire:loading.remove wire:target="save">{{ __('messages.save') }}</span>
                        <span wire:loading wire:target="save">{{ __('messages.saving') }}...</span>
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>
