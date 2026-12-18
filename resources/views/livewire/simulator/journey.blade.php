<section class="ui-card space-y-4 text-sm">
    <details @if (!$estado) open @endif>
        <summary class="cursor-pointer text-gray-300">
            <strong class="text-white break-words">{{ $empresaNome }}</strong>
            · {{ __('simulator.configuration') }}
            <span class="ui-badge {{ in_array(false, $checks, true) ? 'ui-badge-amber' : 'ui-badge-green' }}">
                {{ count(array_filter($checks)) }}/{{ count($checks) }}
            </span>
        </summary>
        <ul class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ($checks as $key => $ok)
                <li class="flex items-center gap-2 text-gray-300">
                    <span class="ui-badge {{ $ok ? 'ui-badge-green' : 'ui-badge-amber' }}">{{ $ok ? 'OK' : __('simulator.review') }}</span>
                    {{ __("simulator.checks.$key") }}
                </li>
            @endforeach
        </ul>
        <p class="mt-3 text-xs text-gray-400">{{ __('simulator.scope') }}</p>
    </details>

    @if ($estado)
        @php($progress = $estado['progress'])
        <div class="flex flex-wrap items-center justify-between gap-2 border-t border-gray-800 pt-3">
            <h2 class="font-semibold text-white">{{ __('simulator.journey') }} · {{ $estado['lead']['nome'] }}</h2>
            <span role="status" class="text-gray-300">{{ count(array_filter($progress)) }}/{{ count($progress) }} {{ __('simulator.confirmed') }}</span>
        </div>
        <ol class="flex flex-wrap gap-2">
            @foreach ($progress as $key => $done)
                <li class="ui-badge {{ $done ? 'ui-badge-green' : ($next === $key ? 'ui-badge-blue' : 'ui-badge-neutral') }}">
                    <span class="sr-only">{{ __('simulator.'.($done ? 'done' : 'pending')) }}</span>
                    {{ $done ? '✓' : $loop->iteration }} {{ __("simulator.steps.$key") }}
                </li>
            @endforeach
        </ol>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-gray-300">{{ __('simulator.guidance.'.match (true) {
                $estado['lead']['opted_out'] => 'blocked',
                !$progress['outreach'] => 'send',
                !$progress['trial'] => 'chat',
                !$progress['welcome'] || ($progress['order'] && !$progress['congrats']) => 'missing',
                !$next => 'end',
                default => 'continue',
            }) }}</p>
            @if ($next && $progress['outreach'] && !$estado['lead']['opted_out'])
                <button type="button" class="{{ $primary }}" wire:key="journey-{{ $next }}"
                        wire:click="avancarJornada('{{ $next }}')" wire:loading.attr="disabled">
                    {{ __("simulator.actions.$next") }}
                </button>
            @endif
        </div>
    @else
        <p class="text-gray-300">{{ __('simulator.intro') }}</p>
    @endif
</section>
