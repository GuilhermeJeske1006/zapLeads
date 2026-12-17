@php $nextTask = $lead->openTasks->first(); @endphp
<p class="mt-1 text-xs break-words text-gray-400">
    @if ($nextTask)
        <span class="sr-only">{{ __('prospecting.next_action') }}</span>
        {{ __('prospecting.action_'.$nextTask->kind) }}
        @if ($nextTask->due_at)
            <time datetime="{{ $nextTask->due_at->toIso8601String() }}"
                  @class(['text-amber-300' => $nextTask->due_at->isPast()])>
                · {{ $nextTask->due_at->timezone($empresa->timezone ?: config('app.timezone'))->format('d/m H:i') }}
            </time>
        @endif
    @else
        {{ __('Sem próxima ação') }}
    @endif
</p>
