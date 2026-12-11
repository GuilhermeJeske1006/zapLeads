@php
    $input = 'w-full px-3 py-2.5 bg-gray-800 border border-gray-700 rounded-xl text-sm text-gray-200 focus:outline-none focus:border-green-500 focus-visible:ring-2 focus-visible:ring-green-400';
    $label = 'block text-xs font-medium text-gray-400 mb-1.5';
    $ghost = 'px-3 py-1.5 border border-gray-700 hover:bg-gray-800 text-gray-300 text-xs rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-green-400';
@endphp

<section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-4" aria-labelledby="vendedores-titulo">
    <div>
        <h2 id="vendedores-titulo" class="text-base font-semibold text-white">{{ __('sellers.title') }}</h2>
        <p class="text-sm text-gray-400 mt-1">{{ __('sellers.intro') }}</p>
    </div>

    <ul class="divide-y divide-gray-800">
        @forelse ($sellers as $seller)
            <li class="py-3 flex flex-wrap items-center gap-3" wire:key="seller-{{ $seller->id }}">
                <div class="flex-1 min-w-[14rem]">
                    <p class="text-sm font-medium text-white">
                        {{ $seller->nome }}
                        @unless ($seller->ativo) <span class="text-xs text-gray-500">({{ __('sellers.inactive') }})</span> @endunless
                    </p>
                    @if ($seller->email) <p class="text-xs text-gray-400">{{ $seller->email }}</p> @endif
                    @if (blank($seller->calendar_url))
                        <p class="text-xs text-gray-500">{{ __('sellers.status_none') }}</p>
                    @elseif ($seller->calendar_error)
                        <p class="text-xs text-yellow-300">{{ __("sellers.status_{$seller->calendar_error}") }}</p>
                    @elseif ($seller->calendar_synced_at)
                        <p class="text-xs text-emerald-300">{{ __('sellers.status_ok', ['quando' => $seller->calendar_synced_at->diffForHumans()]) }}</p>
                    @else
                        <p class="text-xs text-gray-500">{{ __('sellers.status_pending') }}</p>
                    @endif
                    @error("seller.{$seller->id}") <p role="alert" class="text-xs text-red-400">{{ $message }}</p> @enderror
                </div>
                @if (filled($seller->calendar_url))
                    <button type="button" wire:click="check({{ $seller->id }})" wire:loading.attr="disabled" class="{{ $ghost }}">{{ __('sellers.check') }}</button>
                @endif
                <button type="button" wire:click="edit({{ $seller->id }})" class="{{ $ghost }}">{{ __('sellers.edit') }}</button>
                <button type="button" wire:click="toggle({{ $seller->id }})" class="{{ $ghost }}">{{ __($seller->ativo ? 'sellers.pause' : 'sellers.resume') }}</button>
                <button type="button" wire:click="remove({{ $seller->id }})" wire:confirm="{{ __('sellers.remove_confirm') }}" class="{{ $ghost }}">{{ __('sellers.remove') }}</button>
            </li>
        @empty
            <li class="py-3 text-sm text-gray-500">{{ __('sellers.empty') }}</li>
        @endforelse
    </ul>

    <form wire:submit="save" class="grid sm:grid-cols-2 gap-3 border-t border-gray-800 pt-4">
        <div>
            <label for="seller-nome" class="{{ $label }}">{{ __('sellers.name') }}</label>
            <input id="seller-nome" type="text" maxlength="80" wire:model="nome" class="{{ $input }}">
            @error('nome') <p class="text-red-400 text-xs mt-1">{{ $message }}</p> @enderror
        </div>
        <div>
            <label for="seller-email" class="{{ $label }}">{{ __('sellers.email') }}</label>
            <input id="seller-email" type="email" wire:model="email" class="{{ $input }}">
            @error('email') <p class="text-red-400 text-xs mt-1">{{ $message }}</p> @enderror
        </div>
        <div class="sm:col-span-2">
            <label for="seller-calendar" class="{{ $label }}">{{ __('sellers.calendar') }}</label>
            <input id="seller-calendar" type="password" autocomplete="off" wire:model="calendarUrl" class="{{ $input }}">
            <p class="text-xs text-gray-500 mt-1">{{ __('sellers.calendar_help') }}</p>
            @if ($editingId) <p class="text-xs text-gray-500">{{ __('sellers.calendar_keep') }}</p> @endif
            @error('calendarUrl') <p class="text-red-400 text-xs mt-1">{{ $message }}</p> @enderror
        </div>
        <div class="sm:col-span-2 flex flex-wrap gap-3">
            <button type="submit" class="px-5 py-2.5 bg-green-600 hover:bg-green-500 disabled:opacity-50 text-white text-sm font-medium rounded-xl focus:outline-none focus-visible:ring-2 focus-visible:ring-green-300" wire:loading.attr="disabled">
                {{ __($editingId ? 'sellers.save' : 'sellers.add') }}
            </button>
            @if ($editingId)
                <button type="button" wire:click="cancelEdit" class="{{ $ghost }}">{{ __('sellers.cancel') }}</button>
            @endif
        </div>
    </form>
</section>
