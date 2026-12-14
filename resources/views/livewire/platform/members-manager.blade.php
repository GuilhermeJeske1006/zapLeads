@php
    $input = 'w-full px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-sm text-gray-200 focus:outline-none focus:border-green-500';
    $roleLabels = ['owner' => 'Proprietário', 'admin' => 'Administrador', 'operator' => 'Operador'];
@endphp

<div class="space-y-6">
    @if ($feedback !== '')
        <div class="px-4 py-3 rounded-xl bg-emerald-500/10 border border-emerald-500/30 text-emerald-300 text-sm">
            {{ $feedback }}
        </div>
    @endif

    <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-4">
        <div>
            <h2 class="text-sm font-semibold text-white">Membros e Permissões (RBAC)</h2>
            <p class="text-xs text-gray-400 mt-1">Proprietário principal: <strong class="text-gray-200">{{ $owner?->name ?? '—' }}</strong></p>
        </div>

        <div class="space-y-2">
            @forelse ($members as $m)
                <div wire:key="member-{{ $m->id }}" class="p-3 rounded-xl border border-gray-800 flex flex-wrap items-center justify-between gap-2 text-xs">
                    <div>
                        <p class="text-sm font-medium text-white">{{ $m->user?->name ?? "Usuário #{$m->user_id}" }}</p>
                        <p class="text-gray-400">{{ $m->user?->email ?? '—' }} · papel: <strong class="text-gray-200">{{ $roleLabels[$m->role] ?? $m->role }}</strong></p>
                    </div>
                    @if ($canAdmin && $m->role !== 'owner' && (int) $m->user_id !== (int) $empresa->user_id)
                        <div class="flex gap-2">
                            <button type="button" wire:click="updateRole({{ $m->id }}, '{{ $m->role === 'admin' ? 'operator' : 'admin' }}')"
                                    class="px-3 py-1.5 rounded-lg bg-gray-800 hover:bg-gray-700 text-gray-200">
                                Tornar {{ $m->role === 'admin' ? 'Operador' : 'Admin' }}
                            </button>
                            <button type="button" wire:click="removeMember({{ $m->id }})"
                                    wire:confirm="Remover acesso deste membro à empresa?"
                                    class="px-3 py-1.5 rounded-lg bg-red-600/20 hover:bg-red-600/30 text-red-300">
                                Remover
                            </button>
                        </div>
                    @endif
                </div>
            @empty
                <p class="text-xs text-gray-400">Nenhum vínculo adicional cadastrado.</p>
            @endforelse
        </div>

        @if ($canAdmin)
            <form wire:submit="addMember" class="pt-4 border-t border-gray-800 grid grid-cols-1 md:grid-cols-3 gap-3 items-end">
                <div>
                    <label for="member-email" class="block text-xs text-gray-400 mb-1">E-mail do usuário</label>
                    <input id="member-email" type="email" wire:model="email" placeholder="email@usuario.com" class="{{ $input }}">
                </div>
                <div>
                    <label for="member-role" class="block text-xs text-gray-400 mb-1">Papel</label>
                    <select id="member-role" wire:model="role" class="{{ $input }}">
                        <option value="operator">Operador (atendimento/leitura)</option>
                        <option value="admin">Administrador (gestão do tenant)</option>
                    </select>
                </div>
                <button type="submit" wire:loading.attr="disabled" class="py-2 px-4 rounded-xl bg-green-600 hover:bg-green-500 text-white text-sm font-medium">
                    Adicionar Membro
                </button>
            </form>
            @error('email') <p class="text-xs text-red-400">{{ $message }}</p> @enderror
        @endif
    </section>
</div>
