<section id="agenda-connections" aria-labelledby="agenda-connections-title" class="scroll-mt-6 space-y-4">
    <div>
        <h2 id="agenda-connections-title" class="text-xl font-semibold text-white">{{ __('calendar.connections') }}</h2>
        <p class="mt-1 text-sm text-gray-400">{{ __('calendar.connections_hint') }}</p>
    </div>

    <livewire:autopilot.sellers-panel />

    <div class="space-y-3 rounded-2xl border border-gray-800 bg-gray-900 p-5">
        <h3 class="text-base font-semibold text-white">{{ __('messages.agenda_feed') }}</h3>
        <p class="text-sm text-gray-400">{{ __('messages.agenda_feed_hint') }}</p>
        @if ($feedUrl)
            <label for="calendar-feed" class="sr-only">{{ __('messages.agenda_feed') }}</label>
            <input id="calendar-feed" type="text" readonly value="{{ $feedUrl }}" onfocus="this.select()"
                   class="min-h-11 w-full rounded-xl border-gray-700 bg-gray-800 text-sm text-gray-200 focus:border-green-500 focus:ring-green-400">
        @endif
        <button type="button" wire:click="generateFeed" wire:loading.attr="disabled"
                @if ($feedUrl) wire:confirm="{{ __('messages.agenda_feed_confirm') }}" @endif
                class="min-h-11 rounded-lg border border-gray-700 px-4 text-sm text-gray-200 hover:bg-gray-800 disabled:opacity-50 focus-visible:ring-2 focus-visible:ring-green-400">
            {{ __($feedUrl ? 'messages.agenda_feed_renew' : 'messages.agenda_feed_create') }}
        </button>
    </div>
</section>
