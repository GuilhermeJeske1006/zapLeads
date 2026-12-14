<x-app-layout>
    <x-slot name="title">Operações da Plataforma</x-slot>

    <div class="space-y-6">
        <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
            <div class="bg-gray-900 border border-gray-800 rounded-2xl p-5">
                <p class="text-xs text-gray-400">Execuções de Agentes ({{ $days }}d)</p>
                <p class="text-2xl font-bold text-white mt-1">{{ $metrics['agents']['total_runs'] }}</p>
                <p class="text-xs text-gray-400 mt-1">Sucesso: {{ $metrics['agents']['success_rate_pct'] }}% | Latência média: {{ $metrics['agents']['avg_latency_ms'] }}ms</p>
            </div>
            <div class="bg-gray-900 border border-gray-800 rounded-2xl p-5">
                <p class="text-xs text-gray-400">Delegações Multiagente</p>
                <p class="text-2xl font-bold text-white mt-1">{{ $metrics['delegations']['total'] }}</p>
                <p class="text-xs text-gray-400 mt-1">Bloqueadas: {{ $metrics['delegations']['blocked'] }}</p>
            </div>
            <div class="bg-gray-900 border border-gray-800 rounded-2xl p-5">
                <p class="text-xs text-gray-400">Fila &amp; Recuperação</p>
                <p class="text-2xl font-bold text-white mt-1">{{ $metrics['queue']['pending_jobs'] }} pendentes</p>
                <p class="text-xs text-gray-400 mt-1">Falhos: {{ $metrics['queue']['failed_jobs'] }}</p>
            </div>
            <div class="bg-gray-900 border border-gray-800 rounded-2xl p-5">
                <p class="text-xs text-gray-400">Custo API ({{ $days }}d)</p>
                <p class="text-2xl font-bold text-white mt-1">US$ {{ number_format((float) $metrics['costs']['total_usd'], 4, ',', '.') }}</p>
                <p class="text-xs text-gray-400 mt-1">Incidentes abertos: {{ $metrics['open_incidents'] }}</p>
            </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-3">
                <h2 class="text-sm font-semibold text-white">Marcas ({{ $brands->count() }})</h2>
                <ul class="divide-y divide-gray-800 text-sm">
                    @foreach ($brands as $b)
                        <li class="py-2 flex items-center justify-between">
                            <span class="text-gray-200">{{ $b->nome }} ({{ $b->slug }})</span>
                            <span class="text-xs text-gray-400">{{ $b->empresas_count }} empresas · {{ $b->domains_count }} domínios</span>
                        </li>
                    @endforeach
                </ul>
            </section>

            <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-3">
                <h2 class="text-sm font-semibold text-white">Tenants ({{ $empresas->count() }})</h2>
                <ul class="divide-y divide-gray-800 text-sm">
                    @foreach ($empresas as $emp)
                        <li class="py-2 flex items-center justify-between">
                            <span class="text-gray-200">{{ $emp->nome }}</span>
                            <span class="text-xs text-gray-400">
                                {{ $emp->brand?->nome ?? 'Padrão' }} ·
                                {{ $emp->quota?->kill_switch_active ? 'KILL SWITCH ATIVO' : 'Ativo' }}
                            </span>
                        </li>
                    @endforeach
                </ul>
            </section>
        </div>

        <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-3">
            <h2 class="text-sm font-semibold text-white">Auditoria Recente (PII redigida)</h2>
            <ul class="divide-y divide-gray-800 text-xs text-gray-300">
                @foreach ($auditLogs as $log)
                    <li class="py-2 flex items-center justify-between gap-4">
                        <span>{{ $log->action }} ({{ $log->actor_role ?? 'system' }})</span>
                        <span class="text-gray-500">{{ $log->created_at?->toIso8601String() }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    </div>
</x-app-layout>
