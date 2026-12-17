<div class="space-y-5 lg:flex lg:h-[calc(100dvh-7rem)] lg:min-h-[42rem] lg:flex-col lg:gap-5 lg:space-y-0" wire:poll.30s>
    <div class="flex shrink-0 flex-wrap items-start justify-between gap-4">
        <div>
            <h2 class="text-2xl font-bold text-white">{{ __('calendar.title') }}</h2>
            <p class="mt-1 text-sm text-gray-400">{{ __('calendar.subtitle') }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="#agenda-connections" class="inline-flex min-h-11 items-center rounded-lg bg-green-600 px-4 text-sm text-white hover:bg-green-500">{{ __('calendar.connections') }}</a>
            <a href="{{ route('piloto.index') }}" class="inline-flex min-h-11 items-center rounded-lg border border-gray-700 px-4 text-sm text-gray-200 hover:bg-gray-800">{{ __('calendar.settings') }}</a>
        </div>
    </div>

    @if (config('simulator.enabled'))
        <div class="shrink-0">
            <label for="calendar-source" class="ui-label">{{ __('calendar.source') }}</label>
            <select id="calendar-source" wire:model.live="source" class="ui-control min-h-11 sm:w-auto">
                <option value="real">{{ __('calendar.real') }}</option>
                <option value="simulation">{{ __('calendar.simulation') }}</option>
            </select>
        </div>
    @endif

    @if ($simulation)
        <p role="status" class="shrink-0 rounded-xl border border-amber-700/50 bg-amber-950/30 p-4 text-sm text-amber-200">{{ __($simulationAvailable ? 'calendar.simulation_hint' : 'calendar.no_simulation') }}</p>
    @elseif (!$enabled)
        <p role="status" class="shrink-0 rounded-xl border border-amber-700/50 bg-amber-950/30 p-4 text-sm text-amber-200">{{ __('calendar.disabled') }}</p>
    @endif

    <section aria-label="{{ __('calendar.title') }}" class="ui-card overflow-hidden p-0 lg:flex lg:min-h-0 lg:flex-1 lg:flex-col">
        <div class="flex shrink-0 flex-wrap items-center justify-between gap-3 border-b border-gray-800 p-4">
            <div aria-live="polite">
                <h2 class="text-lg font-semibold capitalize">{{ $start->locale(app()->getLocale())->translatedFormat('F Y') }}</h2>
                <p class="text-xs text-gray-400">{{ __('calendar.count', ['count' => $count]) }} · {{ $timezone }}</p>
            </div>
            <div class="flex items-center gap-2">
                <button type="button" wire:click="moveMonth(-1)" aria-label="{{ __('calendar.previous') }}" class="min-h-11 min-w-11 rounded-lg border border-gray-700 hover:bg-gray-800">‹</button>
                <button type="button" wire:click="today" class="min-h-11 rounded-lg border border-gray-700 px-3 text-sm hover:bg-gray-800">{{ __('calendar.today') }}</button>
                <button type="button" wire:click="moveMonth(1)" aria-label="{{ __('calendar.next') }}" class="min-h-11 min-w-11 rounded-lg border border-gray-700 hover:bg-gray-800">›</button>
            </div>
        </div>
        <div class="hidden shrink-0 grid-cols-7 border-b border-gray-800 lg:grid" aria-hidden="true">
            @foreach (__('calendar.weekdays') as $weekday)
                <div class="p-3 text-center text-xs font-medium text-gray-400">{{ $weekday }}</div>
            @endforeach
        </div>
        <div class="lg:grid lg:min-h-0 lg:flex-1 lg:grid-cols-7 lg:overflow-y-auto {{ $events->isEmpty() ? 'lg:auto-rows-fr' : 'lg:auto-rows-[minmax(8rem,1fr)]' }}">
            @foreach ($days as $day)
                @php($dayEvents = $events->get($day->format('Y-m-d'), collect()))
                <div wire:key="day-{{ $source }}-{{ $day->format('Y-m-d') }}"
                     class="border-b border-gray-800 p-3 lg:min-h-0 lg:border-r lg:p-2 {{ $day->format('Y-m') !== $month ? 'bg-gray-950/50' : '' }} {{ $dayEvents->isEmpty() ? 'hidden lg:block lg:overflow-hidden' : 'lg:overflow-y-auto' }}">
                    <time datetime="{{ $day->format('Y-m-d') }}" class="mb-2 block text-sm {{ $dayEvents->isEmpty() ? 'lg:mb-0' : '' }} {{ $day->isToday() ? 'font-bold text-green-400' : 'text-gray-400' }}">
                        <span class="lg:hidden">{{ $day->locale(app()->getLocale())->translatedFormat('D, d/m') }}</span>
                        <span class="hidden lg:inline">{{ $day->day }}</span>
                    </time>
                    <div class="space-y-2">
                        @foreach ($dayEvents as $event)
                            <article wire:key="event-{{ $source }}-{{ $event['id'] }}" class="min-w-0 rounded-lg border p-2 text-xs {{ $event['status'] === 'scheduled' ? 'border-green-700/50 bg-green-950/30' : 'border-gray-700 bg-gray-800/50' }}">
                                <p class="font-semibold text-gray-100">{{ $event['time'] }}–{{ $event['end'] }}</p>
                                <p class="mt-1 break-words text-gray-200">{{ $event['name'] }}</p>
                                @if ($event['seller'])<p class="mt-1 break-words text-gray-400">{{ $event['seller'] }}</p>@endif
                                @if ($event['phone'])<p class="mt-1 break-all text-gray-400">{{ $event['phone'] }}</p>@endif
                                <p class="mt-1 text-gray-400">{{ __('calendar.status_'.$event['status']) }}</p>
                                @if (($event['sync'] ?? null) && $event['status'] === 'scheduled')
                                    <p class="mt-1 {{ $event['sync'] === 'falhou' ? 'text-red-300' : 'text-gray-400' }}">{{ __('calendar.sync_'.$event['sync']) }}</p>
                                @endif
                                @if ($event['conference'] ?? null)
                                    <a href="{{ $event['conference'] }}" target="_blank" rel="noopener noreferrer" class="mt-1 inline-flex min-h-11 items-center text-green-300 underline">{{ __('calendar.join_call') }}</a>
                                @endif
                                @if (!$simulation && $event['status'] === 'scheduled')
                                    <div class="mt-2 flex flex-wrap gap-1">
                                        @if ($event['past'])
                                            <button type="button" wire:click="close({{ $event['id'] }}, 'done')" class="min-h-11 rounded px-2 text-green-300 hover:bg-gray-800">{{ __('messages.meeting_done') }}</button>
                                            <button type="button" wire:click="close({{ $event['id'] }}, 'no_show')" class="min-h-11 rounded px-2 text-gray-300 hover:bg-gray-800">{{ __('messages.meeting_no_show') }}</button>
                                        @else
                                            <button type="button" wire:click="cancel({{ $event['id'] }})" wire:confirm="{{ __('messages.meeting_cancel_confirm') }}" class="min-h-11 rounded px-2 text-red-300 hover:bg-gray-800">{{ __('messages.meeting_cancel') }}</button>
                                        @endif
                                    </div>
                                @endif
                            </article>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
        @if ($count === 0)
            <p class="shrink-0 border-t border-gray-800 p-4 text-sm text-gray-400">{{ __('calendar.empty') }}</p>
        @endif
    </section>
</div>
