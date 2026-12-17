<section id="agenda-connections" aria-labelledby="agenda-connections-title" class="scroll-mt-6 space-y-4">
    <div>
        <h2 id="agenda-connections-title" class="text-xl font-semibold text-white">{{ __('calendar.connections') }}</h2>
        <p class="mt-1 text-sm text-gray-400">{{ __('calendar.connections_hint') }}</p>
    </div>

    <livewire:autopilot.sellers-panel />

    <div class="ui-card space-y-3" aria-labelledby="google-calendar-title">
        <h3 id="google-calendar-title" class="text-base font-semibold text-white">{{ __('calendar.google_title') }}</h3>
        <p class="text-sm text-gray-400">{{ __('calendar.google_hint') }}</p>
        @if (session('calendar_success')) <div class="ui-alert ui-alert-success" role="status">{{ session('calendar_success') }}</div> @endif
        @if (session('calendar_error')) <div class="ui-alert ui-alert-error" role="alert">{{ session('calendar_error') }}</div> @endif
        @unless ($googleConfigured)
            <p class="text-sm text-yellow-300">{{ __('calendar.google_not_configured') }}</p>
        @endunless
        <ul class="divide-y divide-gray-800">
            @foreach ($googleRows as $row)
                @php($connection = $row['connection'])
                <li class="py-3 flex flex-wrap items-center gap-3" wire:key="google-{{ $row['seller']?->id ?? 'empresa' }}">
                    <div class="flex-1 min-w-0 basis-56">
                        <p class="text-sm font-medium text-white">{{ $row['seller']?->nome ?? __('calendar.google_own_agenda') }}</p>
                        @if (!$connection)
                            <p class="text-xs text-gray-500">{{ __('calendar.google_status_none') }}</p>
                        @elseif ($connection->status === 'revogado')
                            <p class="text-xs text-red-400">{{ __('calendar.google_status_revoked') }}</p>
                        @elseif ($connection->status === 'erro')
                            <p class="text-xs text-yellow-300">{{ __('calendar.google_status_error') }}</p>
                        @else
                            <p class="text-xs text-emerald-300">{{ __('calendar.google_status_ok', ['conta' => $connection->conta_email ?? 'Google']) }}</p>
                        @endif
                    </div>
                    @if ($googleConfigured)
                        <a href="{{ route('agenda.google.connect', array_filter(['vendedor' => $row['seller']?->id])) }}" class="ui-btn ui-btn-sm ui-btn-secondary">
                            {{ __($connection ? 'calendar.google_reconnect' : 'calendar.google_connect') }}
                        </a>
                    @endif
                    @if ($connection)
                        <button type="button" wire:click="disconnectGoogle({{ $connection->id }})" wire:confirm="{{ __('calendar.google_disconnect_confirm') }}" class="ui-btn ui-btn-sm ui-btn-ghost">
                            {{ __('calendar.google_disconnect') }}
                        </button>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>

    <div class="ui-card space-y-3">
        <h3 class="text-base font-semibold text-white">{{ __('messages.agenda_feed') }}</h3>
        <p class="text-sm text-gray-400">{{ __('messages.agenda_feed_hint') }}</p>
        @if ($feedUrl)
            <label for="calendar-feed" class="sr-only">{{ __('messages.agenda_feed') }}</label>
            <input id="calendar-feed" type="text" readonly value="{{ $feedUrl }}" onfocus="this.select()"
                   class="ui-control min-h-11">
        @endif
        <button type="button" wire:click="generateFeed" wire:loading.attr="disabled"
                @if ($feedUrl) wire:confirm="{{ __('messages.agenda_feed_confirm') }}" @endif
                class="min-h-11 rounded-lg border border-gray-700 px-4 text-sm text-gray-200 hover:bg-gray-800 disabled:opacity-50">
            {{ __($feedUrl ? 'messages.agenda_feed_renew' : 'messages.agenda_feed_create') }}
        </button>
    </div>
</section>
