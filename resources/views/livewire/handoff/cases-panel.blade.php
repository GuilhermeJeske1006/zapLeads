<section class="space-y-4" aria-labelledby="handoff-title">
    <div>
        <h1 id="handoff-title" class="text-xl font-semibold text-white">{{ __('handoff.title') }}</h1>
        <p class="mt-1 text-sm text-gray-400">{{ __('handoff.intro') }}</p>
    </div>

    <div class="flex flex-wrap items-end gap-3">
        <div>
            <label for="handoff-filter" class="ui-label">{{ __('handoff.filter_status') }}</label>
            <select id="handoff-filter" wire:model.live="filtro" class="ui-control">
                <option value="abertos">{{ __('handoff.filter_open') }}</option>
                <option value="todos">{{ __('handoff.filter_all') }}</option>
            </select>
        </div>
        <div class="flex-1 min-w-56">
            <label for="handoff-search" class="ui-label">{{ __('handoff.search') }}</label>
            <input id="handoff-search" type="search" wire:model.live.debounce.400ms="busca" maxlength="80" class="ui-control">
        </div>
    </div>

    <ul class="space-y-3">
        @forelse ($cases as $case)
            <li wire:key="case-{{ $case->id }}" class="ui-card space-y-2">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-mono text-sm font-semibold text-white">{{ $case->protocolo }}</span>
                    <span class="ui-badge {{ $case->gravidade === 'alta' ? 'ui-badge-red' : ($case->gravidade === 'media' ? 'ui-badge-amber' : 'ui-badge-neutral') }}">{{ __('handoff.gravidade_' . $case->gravidade) }}</span>
                    <span class="ui-badge ui-badge-neutral">{{ __('handoff.status_' . $case->status) }}</span>
                    <span class="text-xs text-gray-400">{{ __('handoff.motivo_' . $case->motivo) }}</span>
                    <span class="text-xs text-gray-500">· {{ __('handoff.opened', ['quando' => $case->created_at->diffForHumans()]) }}</span>
                    @if ($case->tentativas > 1) <span class="text-xs text-gray-500">· {{ __('handoff.attempts', ['n' => $case->tentativas]) }}</span> @endif
                    @if ($case->atendente) <span class="text-xs text-gray-400">· {{ __('handoff.taken_by', ['nome' => $case->atendente->name]) }}</span> @endif
                </div>
                <p class="text-sm text-gray-200">
                    {{ $case->lead?->nome ?? $case->conversation?->perfil_nome ?? $case->conversation?->telefone }}
                    @if ($case->conversation?->telefone_e164) <span class="text-gray-500">· {{ $case->conversation->telefone_e164 }}</span> @endif
                    @if ($case->channel) <span class="text-gray-500">· {{ $case->channel->nome }}</span> @endif
                </p>
                @if ($case->resumo)
                    <p class="whitespace-pre-line text-sm text-gray-400">{{ $case->resumo }}</p>
                @endif
                <div class="flex flex-wrap gap-2">
                    <a href="{{ route('chat.index', ['conversation' => $case->conversation_id]) }}" class="ui-btn ui-btn-sm ui-btn-secondary">{{ __('handoff.open_chat') }}</a>
                    @if ($case->status === 'aberto')
                        <button type="button" wire:click="take({{ $case->id }})" class="ui-btn ui-btn-sm ui-btn-primary">{{ __('handoff.take') }}</button>
                    @endif
                    @if ($case->isOpen())
                        <button type="button" wire:click="resolve({{ $case->id }})" class="ui-btn ui-btn-sm ui-btn-secondary">{{ __('handoff.resolve') }}</button>
                        <button type="button" wire:click="handBack({{ $case->id }})" class="ui-btn ui-btn-sm ui-btn-ghost">{{ __('handoff.hand_back') }}</button>
                    @endif
                </div>
            </li>
        @empty
            <li class="ui-card text-sm text-gray-500">{{ __('handoff.empty') }}</li>
        @endforelse
    </ul>

    {{ $cases->links() }}
</section>
