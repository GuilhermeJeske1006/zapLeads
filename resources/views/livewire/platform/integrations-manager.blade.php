@php
    $input = 'w-full px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-sm text-gray-200 focus:outline-none focus:border-green-500';
@endphp

<div class="space-y-6">
    @if ($feedback !== '')
        <div class="px-4 py-3 rounded-xl bg-emerald-500/10 border border-emerald-500/30 text-emerald-300 text-sm">
            {{ $feedback }}
        </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-4">
            <h2 class="text-sm font-semibold text-white">Integrações HTTP ({{ $integrations->count() }})</h2>
            <div class="space-y-2">
                @forelse ($integrations as $int)
                    <div wire:key="int-{{ $int->id }}" class="p-3 rounded-xl border border-gray-800 flex items-center justify-between gap-2 text-xs">
                        <div class="min-w-0">
                            <p class="text-sm font-medium text-white truncate">{{ $int->nome }}</p>
                            <p class="text-gray-400 truncate">{{ $int->base_url }} · {{ $int->auth_type }}</p>
                        </div>
                        @if ($canAdmin)
                            <button type="button" wire:click="testIntegration({{ $int->id }})"
                                    class="px-3 py-1.5 rounded-lg bg-gray-800 hover:bg-gray-700 text-gray-200">
                                Testar
                            </button>
                        @endif
                    </div>
                @empty
                    <p class="text-xs text-gray-500">Nenhuma integração cadastrada.</p>
                @endforelse
            </div>

            @if ($canAdmin)
                <form wire:submit="createIntegration" class="pt-4 border-t border-gray-800 space-y-3">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Nova Integração</h3>
                    <input type="text" wire:model="intNome" placeholder="Nome (ex.: ERP Estoque)" class="{{ $input }}">
                    <input type="url" wire:model="intBaseUrl" placeholder="https://api.cliente.example" class="{{ $input }}">
                    @error('intBaseUrl') <p class="text-xs text-red-400">{{ $message }}</p> @enderror
                    <div class="grid grid-cols-2 gap-2">
                        <select wire:model.live="intAuthType" class="{{ $input }}">
                            <option value="none">Sem autenticação</option>
                            <option value="bearer">Bearer Token</option>
                            <option value="api_key">API Key (Header)</option>
                        </select>
                        <input type="text" wire:model="intHealthPath" placeholder="/health" class="{{ $input }}">
                    </div>
                    @if ($intAuthType === 'api_key')
                        <input type="text" wire:model="intAuthHeader" placeholder="Header (padrão: X-API-Key)" class="{{ $input }}">
                    @endif
                    <input type="password" wire:model="intSecretToken" placeholder="Token/Chave (armazenado criptografado)" class="{{ $input }}">
                    <button type="submit" class="w-full py-2 rounded-xl bg-green-600 hover:bg-green-500 text-white text-sm font-medium">
                        Salvar Integração
                    </button>
                </form>
            @endif
        </section>

        <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-4">
            <h2 class="text-sm font-semibold text-white">Ferramentas ({{ $tools->count() }})</h2>
            <div class="space-y-2">
                @forelse ($tools as $tool)
                    <div wire:key="tool-{{ $tool->id }}" class="p-3 rounded-xl border border-gray-800 text-xs">
                        <p class="text-sm font-medium text-white">{{ $tool->name }} <span class="text-gray-400">({{ $tool->risk }})</span></p>
                        <p class="text-gray-400">{{ $tool->description }}</p>
                    </div>
                @empty
                    <p class="text-xs text-gray-500">Nenhuma ferramenta registrada.</p>
                @endforelse
            </div>

            @if ($canAdmin)
                <form wire:submit="registerTool" class="pt-4 border-t border-gray-800 space-y-3">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Registrar Ferramenta</h3>
                    <input type="text" wire:model="toolName" placeholder="nome_snake_case" class="{{ $input }}">
                    @error('toolName') <p class="text-xs text-red-400">{{ $message }}</p> @enderror
                    <input type="text" wire:model="toolDescription" placeholder="Descrição clara para o agente" class="{{ $input }}">
                    <div class="grid grid-cols-2 gap-2">
                        <select wire:model="toolHandlerType" class="{{ $input }}">
                            <option value="internal">Interna</option>
                            <option value="http">HTTP (Integração)</option>
                        </select>
                        <select wire:model="toolRisk" class="{{ $input }}">
                            <option value="read_only">read_only</option>
                            <option value="write_safe">write_safe</option>
                            <option value="write_critical">write_critical</option>
                        </select>
                    </div>
                    <textarea rows="2" wire:model="toolInputSchemaJson" class="{{ $input }} font-mono text-xs"></textarea>
                    @error('toolInputSchemaJson') <p class="text-xs text-red-400">{{ $message }}</p> @enderror
                    <button type="submit" class="w-full py-2 rounded-xl bg-green-600 hover:bg-green-500 text-white text-sm font-medium">
                        Registrar Ferramenta
                    </button>
                </form>

                @if ($agents->isNotEmpty() && $tools->isNotEmpty())
                    <form wire:submit="attachTool" class="pt-4 border-t border-gray-800 flex flex-wrap gap-2">
                        <select wire:model="attachAgentId" class="flex-1 px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-xs text-gray-200">
                            <option value="">Agente...</option>
                            @foreach ($agents as $a) <option value="{{ $a->id }}">{{ $a->nome }}</option> @endforeach
                        </select>
                        <select wire:model="attachToolId" class="flex-1 px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-xs text-gray-200">
                            <option value="">Ferramenta...</option>
                            @foreach ($tools as $t) <option value="{{ $t->id }}">{{ $t->name }}</option> @endforeach
                        </select>
                        <button type="submit" class="px-4 py-2 rounded-xl bg-gray-800 hover:bg-gray-700 text-xs text-white border border-gray-700">Vincular</button>
                    </form>
                @endif
            @endif
        </section>
    </div>

    <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-3">
        <h2 class="text-sm font-semibold text-white">Aprovações de Ações Críticas ({{ $approvals->count() }})</h2>
        @forelse ($approvals as $ap)
            <div wire:key="approval-{{ $ap->id }}" class="p-3 rounded-xl border border-gray-800 flex flex-wrap items-center justify-between gap-2 text-xs">
                <div>
                    <p class="text-white font-medium">#{{ $ap->id }} · {{ $ap->status }}</p>
                    <p class="text-gray-400">Expira em: {{ $ap->expires_at?->toIso8601String() ?? '—' }}</p>
                </div>
                @if ($canAdmin && $ap->status === 'pending')
                    <div class="flex gap-2">
                        <button type="button" wire:click="approveRequest({{ $ap->id }})" class="px-3 py-1.5 rounded-lg bg-green-600 text-white">Aprovar</button>
                        <button type="button" wire:click="rejectRequest({{ $ap->id }})" class="px-3 py-1.5 rounded-lg bg-red-600 text-white">Rejeitar</button>
                    </div>
                @endif
            </div>
        @empty
            <p class="text-xs text-gray-500">Nenhuma solicitação de aprovação registrada.</p>
        @endforelse
    </section>
</div>
