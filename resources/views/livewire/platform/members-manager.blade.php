@php
    $input = 'ui-control';
    $roleLabels = ['owner' => __('Proprietário'), 'admin' => __('Administrador'), 'operator' => __('Operador')];
@endphp

<div class="space-y-6">
    @if ($feedback !== '')
        <div class="ui-alert ui-alert-success" role="status">
            {{ $feedback }}
        </div>
    @endif

    <section class="ui-card space-y-4">
        <div>
            <h2 class="text-sm font-semibold text-white">{{ __('Membros e Permissões (RBAC)') }}</h2>
            <p class="text-xs text-gray-400 mt-1">{{ __('Proprietário principal:') }} <strong class="text-gray-200">{{ $owner?->name ?? '—' }}</strong></p>
        </div>

        <div class="space-y-2">
            @forelse ($members as $m)
                <div wire:key="member-{{ $m->id }}" class="p-3 rounded-xl border border-gray-800 flex flex-wrap items-center justify-between gap-2 text-xs">
                    <div>
                        <p class="text-sm font-medium text-white">{{ $m->user?->name ?? __('Usuário') . ' #' . $m->user_id }}</p>
                        <p class="text-gray-400">{{ $m->user?->email ?? '—' }} · {{ __('papel') }}: <strong class="text-gray-200">{{ $roleLabels[$m->role] ?? $m->role }}</strong></p>
                    </div>
                    @if ($canAdmin && $m->role !== 'owner' && (int) $m->user_id !== (int) $empresa->user_id)
                        <div class="flex gap-2">
                            <button type="button" wire:click="updateRole({{ $m->id }}, '{{ $m->role === 'admin' ? 'operator' : 'admin' }}')"
                                    class="ui-btn ui-btn-sm ui-btn-secondary">
                                {{ $m->role === 'admin' ? __('Tornar Operador') : __('Tornar Admin') }}
                            </button>
                            <button type="button" wire:click="removeMember({{ $m->id }})"
                                    wire:confirm="{{ __('Remover acesso deste membro à empresa?') }}"
                                    class="ui-btn ui-btn-sm ui-btn-danger-soft">
                                {{ __('Remover') }}
                            </button>
                        </div>
                    @endif
                </div>
            @empty
                <p class="text-xs text-gray-400">{{ __('Nenhum vínculo adicional cadastrado.') }}</p>
            @endforelse
        </div>

        @if ($canAdmin)
            <form wire:submit="addMember" class="pt-4 border-t border-gray-800 grid grid-cols-1 md:grid-cols-3 gap-3 items-end">
                <div>
                    <label for="member-email" class="ui-label">{{ __('E-mail do usuário') }}</label>
                    <input id="member-email" type="email" wire:model="email" placeholder="email@usuario.com" class="{{ $input }}" @error('email') aria-invalid="true" aria-describedby="member-email-error" @enderror>
                </div>
                <div>
                    <label for="member-role" class="ui-label">{{ __('Papel') }}</label>
                    <select id="member-role" wire:model="role" class="{{ $input }}">
                        <option value="operator">{{ __('Operador (atendimento/leitura)') }}</option>
                        <option value="admin">{{ __('Administrador (gestão do tenant)') }}</option>
                    </select>
                </div>
                <button type="submit" wire:loading.attr="disabled" class="ui-btn ui-btn-primary">
                    {{ __('Adicionar Membro') }}
                </button>
            </form>
            @error('email') <p id="member-email-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
        @endif
    </section>
</div>
