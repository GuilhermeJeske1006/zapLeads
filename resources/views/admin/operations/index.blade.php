<x-app-layout>
    <x-slot name="title">Operações da Plataforma</x-slot>

    <div class="space-y-6">
        @if (session('status'))
            <div class="px-4 py-3 rounded-xl bg-emerald-500/10 border border-emerald-500/30 text-emerald-300 text-sm">
                {{ session('status') }}
            </div>
        @endif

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
                <div class="flex items-center justify-between gap-2">
                    <p class="text-xs text-gray-400">Custo API ({{ $days }}d)</p>
                    <a href="{{ route('admin.costs.index') }}" class="text-xs text-emerald-400 hover:underline">Detalhar →</a>
                </div>
                <p class="text-2xl font-bold text-white mt-1">US$ {{ number_format((float) $metrics['costs']['total_usd'], 4, ',', '.') }}</p>
                <p class="text-xs text-gray-400 mt-1">Incidentes abertos: {{ $metrics['open_incidents'] }}</p>
            </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-3">
                <div class="flex items-center justify-between gap-2">
                    <h2 class="text-sm font-semibold text-white">Marcas ({{ $brands->count() }})</h2>
                    <a href="{{ route('admin.domains.index') }}" class="text-xs text-emerald-400 hover:underline">Gerenciar →</a>
                </div>
                <ul class="divide-y divide-gray-800 text-sm">
                    @foreach ($brands as $b)
                        <li class="py-2 flex items-center justify-between gap-3">
                            <div>
                                <span class="text-gray-200">{{ $b->nome }} ({{ $b->slug }})</span>
                                <span class="block text-xs text-gray-400">{{ $b->empresas_count }} empresas · {{ $b->domains_count }} domínios</span>
                            </div>
                            <a href="{{ route('brand.panel.index', $b) }}" class="px-2.5 py-1.5 rounded-lg text-xs bg-gray-800 hover:bg-gray-700 text-gray-200 border border-gray-700 shrink-0">
                                Painel da Marca
                            </a>
                        </li>
                    @endforeach
                </ul>
            </section>

            <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-3">
                <h2 class="text-sm font-semibold text-white">Tenants ({{ $empresas->count() }})</h2>
                <ul class="divide-y divide-gray-800 text-sm">
                    @foreach ($empresas as $emp)
                        <li class="py-2 flex items-center justify-between gap-3">
                            <div class="min-w-0">
                                <span class="text-gray-200">{{ $emp->nome }}</span>
                                <span class="block text-xs text-gray-400">
                                    {{ $emp->brand?->nome ?? 'Padrão' }} ·
                                    {{ $emp->quota?->kill_switch_active ? 'KILL SWITCH ATIVO' : 'Ativo' }}
                                    @if ($emp->quota?->monthly_agent_runs_limit)
                                        · Limite: {{ $emp->quota->monthly_agent_runs_limit }} exec/mês
                                    @endif
                                    @if ($emp->quota?->implantation_status && $emp->quota->implantation_status !== 'none')
                                        · Implantação: {{ $emp->quota->implantation_status }}
                                    @endif
                                </span>
                            </div>
                            <form method="POST" action="{{ route('admin.operations.kill-switch') }}" class="shrink-0"
                                  onsubmit="return confirm('{{ $emp->quota?->kill_switch_active ? 'Retomar automação desta empresa?' : 'Pausar TODA automação (Kill Switch) para esta empresa?' }}')">
                                @csrf
                                <input type="hidden" name="empresa_id" value="{{ $emp->id }}">
                                <input type="hidden" name="action" value="{{ $emp->quota?->kill_switch_active ? 'resume' : 'halt' }}">
                                <button type="submit" class="px-2.5 py-1.5 rounded-lg text-xs font-medium {{ $emp->quota?->kill_switch_active ? 'bg-emerald-600/20 text-emerald-300 border border-emerald-500/30' : 'bg-red-600/20 text-red-300 border border-red-500/30' }}">
                                    {{ $emp->quota?->kill_switch_active ? 'Retomar' : 'Pausar' }}
                                </button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            </section>
        </div>

        @php
            $scopeLabels = [
                'all' => 'Tudo (Global)',
                'agent_engine' => 'Motor de Agentes',
                'delegations' => 'Delegações',
                'tools' => 'Ferramentas',
                'workflows' => 'Workflows',
            ];
            $implantationLabels = [
                'none' => 'Não aplicável',
                'pending' => 'Pendente',
                'invoiced' => 'Faturada',
                'paid' => 'Paga',
                'waived' => 'Isenta',
            ];
        @endphp

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-4">
                <h2 class="text-sm font-semibold text-white">Controles Globais — Kill Switch &amp; Fila</h2>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                    @foreach (\App\Services\Operations\KillSwitchService::SCOPES as $scope)
                        @php $active = (bool) ($metrics['kill_switch'][$scope] ?? false); @endphp
                        <form method="POST" action="{{ route('admin.operations.kill-switch') }}"
                              onsubmit="return confirm('{{ $active ? "Retomar escopo global {$scope}?" : "Acionar Kill Switch global para {$scope}? Isso interrompe todas as empresas imediatamente." }}')"
                              class="p-3 rounded-xl border border-gray-800 flex items-center justify-between gap-2 text-xs">
                            @csrf
                            <input type="hidden" name="scope" value="{{ $scope }}">
                            <input type="hidden" name="action" value="{{ $active ? 'resume' : 'halt' }}">
                            <div>
                                <p class="font-medium text-white">{{ $scopeLabels[$scope] ?? $scope }}</p>
                                <p class="{{ $active ? 'text-red-400' : 'text-gray-400' }}">{{ $active ? 'ATIVO' : 'Normal' }}</p>
                            </div>
                            <button type="submit" class="px-2.5 py-1.5 rounded-lg font-medium {{ $active ? 'bg-emerald-600 text-white' : 'bg-red-600/20 text-red-300 border border-red-500/30' }}">
                                {{ $active ? 'Retomar' : 'Acionar' }}
                            </button>
                        </form>
                    @endforeach
                </div>

                <form method="POST" action="{{ route('admin.operations.queue-recover') }}" class="pt-3 border-t border-gray-800 flex flex-wrap items-center gap-3 text-xs">
                    @csrf
                    <label for="queue-limit" class="text-gray-400">
                        Limite:
                        <input id="queue-limit" type="number" name="limit" value="20" min="1" max="100" class="w-20 ml-1 px-2 py-1.5 bg-gray-800 border border-gray-700 rounded-lg text-gray-200">
                    </label>
                    <label class="inline-flex items-center gap-1.5 text-gray-300">
                        <input type="checkbox" name="dry_run" value="1" checked>
                        Simular (dry-run)
                    </label>
                    <button type="submit" class="px-3 py-1.5 rounded-lg bg-gray-800 hover:bg-gray-700 text-gray-200 font-medium border border-gray-700">
                        Verificar / Recuperar Fila
                    </button>
                </form>
            </section>

            <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-4">
                <div>
                    <h2 class="text-sm font-semibold text-white">Franquias Mensais &amp; Implantação (Controle Interno)</h2>
                    <p class="text-xs text-gray-400 mt-1">Configura limites operacionais de uso e controle de implantação sem cobrança automática.</p>
                </div>
                <form method="POST" action="{{ route('admin.operations.quotas.update') }}" class="space-y-3 text-xs">
                    @csrf
                    <div>
                        <label for="quota-empresa" class="block text-gray-400 mb-1">Empresa (Tenant)</label>
                        <select id="quota-empresa" name="empresa_id" required class="w-full px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-sm text-gray-200">
                            @foreach ($empresas as $emp)
                                <option value="{{ $emp->id }}">{{ $emp->nome }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                        <div>
                            <label for="quota-runs" class="block text-gray-400 mb-1">Execuções/mês</label>
                            <input id="quota-runs" type="number" name="monthly_agent_runs_limit" min="1" placeholder="Ilimitado" class="w-full px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-gray-200">
                        </div>
                        <div>
                            <label for="quota-delegations" class="block text-gray-400 mb-1">Delegações/mês</label>
                            <input id="quota-delegations" type="number" name="monthly_delegations_limit" min="1" placeholder="Ilimitado" class="w-full px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-gray-200">
                        </div>
                        <div>
                            <label for="quota-cost" class="block text-gray-400 mb-1">Teto IA (US$)</label>
                            <input id="quota-cost" type="number" name="monthly_cost_usd_limit" min="0" step="0.01" placeholder="Ilimitado" class="w-full px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-gray-200">
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                        <div>
                            <label for="quota-impl-fee" class="block text-gray-400 mb-1">Implantação (centavos)</label>
                            <input id="quota-impl-fee" type="number" name="implantation_fee_cents" min="0" value="0" class="w-full px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-gray-200">
                        </div>
                        <div>
                            <label for="quota-impl-status" class="block text-gray-400 mb-1">Status Implantação</label>
                            <select id="quota-impl-status" name="implantation_status" class="w-full px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-gray-200">
                                @foreach (\App\Models\TenantQuota::IMPLANTATION_STATUSES as $st)
                                    <option value="{{ $st }}">{{ $implantationLabels[$st] ?? $st }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div>
                        <label for="quota-impl-notes" class="block text-gray-400 mb-1">Observações comerciais (opcional)</label>
                        <input id="quota-impl-notes" type="text" name="implantation_notes" maxlength="255" placeholder="Ex.: Pacote onboarding + 2 agentes" class="w-full px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-gray-200">
                    </div>
                    <button type="submit" class="px-4 py-2 rounded-xl bg-green-600 hover:bg-green-500 text-white text-xs font-medium">
                        Salvar Franquias e Implantação
                    </button>
                </form>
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
