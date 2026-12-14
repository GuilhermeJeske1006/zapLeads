<x-app-layout>
    <x-slot name="title">Operações — {{ $empresa->nome }}</x-slot>

    <div class="space-y-6">
        <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
            <div class="bg-gray-900 border border-gray-800 rounded-2xl p-5">
                <p class="text-xs text-gray-400">Agentes / Canais</p>
                <p class="text-2xl font-bold text-white mt-1">{{ $agents->count() }} / {{ $channels->count() }}</p>
            </div>
            <div class="bg-gray-900 border border-gray-800 rounded-2xl p-5">
                <p class="text-xs text-gray-400">Contatos / Conversas</p>
                <p class="text-2xl font-bold text-white mt-1">{{ $leadsCount }} / {{ $conversationsCount }}</p>
            </div>
            <div class="bg-gray-900 border border-gray-800 rounded-2xl p-5">
                <p class="text-xs text-gray-400">Integrações / Conhecimento</p>
                <p class="text-2xl font-bold text-white mt-1">{{ $integrations->count() }} / {{ $knowledgeBases->count() }}</p>
            </div>
            <div class="bg-gray-900 border border-gray-800 rounded-2xl p-5">
                <p class="text-xs text-gray-400">Assinatura vs Implantação</p>
                <p class="text-sm font-semibold text-white mt-1">
                    Assinatura: US$ {{ number_format((float) $usage['subscription']['total_cost_usd'], 4, ',', '.') }}
                    @if ($usage['limits']['monthly_cost_usd_limit'] !== null)
                        <span class="text-xs text-gray-400 font-normal">/ US$ {{ number_format((float) $usage['limits']['monthly_cost_usd_limit'], 2, ',', '.') }}</span>
                    @endif
                </p>
                <p class="text-xs text-gray-400 mt-1">
                    Implantação: {{ $usage['implantation']['status'] }} ({{ $usage['implantation']['fee_cents'] }}c)
                </p>
                @if ($usage['limits']['monthly_agent_runs_limit'] !== null || $usage['limits']['monthly_delegations_limit'] !== null)
                    <p class="text-[11px] text-gray-500 mt-1">
                        Franquias: {{ $usage['limits']['monthly_agent_runs_limit'] ?? '∞' }} exec. · {{ $usage['limits']['monthly_delegations_limit'] ?? '∞' }} deleg.
                    </p>
                @endif
            </div>
        </div>

        @if (!empty($usage['alerts']))
            <div class="px-4 py-3 rounded-xl bg-amber-500/10 border border-amber-500/30 text-amber-200 text-xs flex flex-wrap gap-3">
                @foreach ($usage['alerts'] as $alert)
                    <span>[{{ strtoupper($alert['level']) }}] {{ $alert['code'] }}</span>
                @endforeach
            </div>
        @endif

        <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 flex items-center justify-between">
            <div>
                <h2 class="text-sm font-semibold text-white">Status de Automação ({{ $role }})</h2>
                <p class="text-xs text-gray-400 mt-1">
                    {{ $usage['kill_switch_active'] ? 'Kill switch do tenant ATIVO' : 'Operação normal' }} ·
                    Taxa de sucesso: {{ $metrics['agents']['success_rate_pct'] }}%
                </p>
            </div>
            @if ($canAdmin)
                <form method="POST" action="{{ route('tenant.operations.kill-switch') }}">
                    @csrf
                    <input type="hidden" name="action" value="{{ $usage['kill_switch_active'] ? 'resume' : 'halt' }}">
                    <button type="submit" class="px-4 py-2 rounded-lg text-sm font-medium bg-red-600 text-white">
                        {{ $usage['kill_switch_active'] ? 'Retomar Automação' : 'Acionar Kill Switch' }}
                    </button>
                </form>
            @endif
        </section>
    </div>
</x-app-layout>
