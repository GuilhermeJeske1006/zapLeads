@php
    $roleLabels = [
        'owner' => __('Proprietário'),
        'admin' => 'Administrador',
        'operator' => __('Operador'),
        'superadmin' => 'Superadmin',
    ];
    $implantationLabels = [
        'none' => __('Não aplicável'),
        'pending' => 'Pendente',
        'invoiced' => 'Faturada',
        'paid' => 'Paga',
        'waived' => 'Isenta',
    ];
    $implStatus = (string) ($usage['implantation']['status'] ?? 'none');
    $implFee = (int) ($usage['implantation']['fee_cents'] ?? 0);
@endphp

<div class="space-y-6">
    @if (session('status'))
        <div class="ui-alert ui-alert-success" role="status">
            {{ session('status') }}
        </div>
    @endif

    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
        <div class="ui-card">
            <p class="text-xs text-gray-400">{{ __('Agentes / Canais') }}</p>
            <p class="text-2xl font-bold text-white mt-1">{{ $agents->count() }} / {{ $channels->count() }}</p>
        </div>
        <div class="ui-card">
            <p class="text-xs text-gray-400">{{ __('Contatos / Conversas') }}</p>
            <p class="text-2xl font-bold text-white mt-1">{{ $leadsCount }} / {{ $conversationsCount }}</p>
        </div>
        <div class="ui-card">
            <p class="text-xs text-gray-400">{{ __('Integrações / Conhecimento') }}</p>
            <p class="text-2xl font-bold text-white mt-1">{{ $integrations->count() }} / {{ $knowledgeBases->count() }}</p>
        </div>
        <div class="ui-card">
            <p class="text-xs text-gray-400">{{ __('Consumo IA & Limites') }}</p>
            <p class="text-sm font-semibold text-white mt-1">
                {{ __('Consumo mensal') }}: US$ {{ number_format((float) $usage['subscription']['total_cost_usd'], 4, ',', '.') }}
                @if ($usage['limits']['monthly_cost_usd_limit'] !== null)
                    <span class="text-xs text-gray-400 font-normal">/ US$ {{ number_format((float) $usage['limits']['monthly_cost_usd_limit'], 2, ',', '.') }}</span>
                @endif
            </p>
            @if ($implStatus !== 'none' || $implFee > 0)
                <p class="text-xs text-gray-400 mt-1">
                    Implantação: {{ $implantationLabels[$implStatus] ?? $implStatus }}
                    @if ($implFee > 0)
                        (R$ {{ number_format($implFee / 100, 2, ',', '.') }})
                    @endif
                </p>
            @endif
            @if ($usage['limits']['monthly_agent_runs_limit'] !== null || $usage['limits']['monthly_delegations_limit'] !== null)
                <p class="text-xs text-gray-400 mt-1">
                    Franquias: {{ $usage['limits']['monthly_agent_runs_limit'] ?? '∞' }} exec. · {{ $usage['limits']['monthly_delegations_limit'] ?? '∞' }} deleg.
                </p>
            @endif
        </div>
    </div>

    @if (!empty($usage['alerts']))
        <div class="ui-alert ui-alert-warning text-xs flex flex-wrap gap-3" role="status">
            @foreach ($usage['alerts'] as $alert)
                <span>[{{ strtoupper($alert['level']) }}] {{ $alert['code'] }}</span>
            @endforeach
        </div>
    @endif

    <section class="ui-card flex flex-wrap items-center justify-between gap-4">
        <div>
            <h2 class="text-sm font-semibold text-white">Status de Automação ({{ $roleLabels[$role] ?? $role }})</h2>
            <p class="text-xs text-gray-400 mt-1">
                {{ $usage['kill_switch_active'] ? __('Automações pausadas') : __('Operação normal') }} ·
                @if ($metrics['agents']['success_rate_pct'] === null)
                    {{ __('Sem execuções') }}
                @else
                    Taxa de sucesso: {{ $metrics['agents']['success_rate_pct'] }}% ·
                Latência média: {{ $metrics['agents']['avg_latency_ms'] }}ms
                @endif
            </p>
        </div>
        @if ($canAdmin)
            <form method="POST" action="{{ route('tenant.operations.kill-switch') }}"
                  data-confirm="{{ $usage['kill_switch_active'] ? __('Retomar a automação de agentes, ferramentas e workflows desta empresa?') : __('Pausar agentes, ferramentas e fluxos desta empresa agora?') }}"
                  data-confirm-tone="{{ $usage['kill_switch_active'] ? 'primary' : 'danger' }}"
                  data-confirm-action="{{ $usage['kill_switch_active'] ? __('Retomar Automação') : __('Pausar automações') }}">
                @csrf
                <input type="hidden" name="action" value="{{ $usage['kill_switch_active'] ? 'resume' : 'halt' }}">
                <button type="submit" class="px-4 py-2 rounded-xl text-sm font-medium {{ $usage['kill_switch_active'] ? 'bg-emerald-600 hover:bg-emerald-500' : 'bg-red-600 hover:bg-red-500' }} text-white">
                    {{ $usage['kill_switch_active'] ? __('Retomar Automação') : __('Pausar automações') }}
                </button>
            </form>
        @endif
    </section>

    <section class="ui-card space-y-3">
        <h2 class="text-sm font-semibold text-white">Auditoria Recente da Empresa ({{ $auditLogs->count() }})</h2>
        @forelse ($auditLogs as $log)
            <div class="py-2 border-b border-gray-800/60 flex flex-wrap items-center justify-between gap-2 text-xs">
                <span class="text-gray-200">{{ $log->action }} <span class="text-gray-400">({{ $log->actor_role ?? 'sistema' }})</span></span>
                <span class="text-gray-400">{{ $log->created_at?->format('d/m/Y H:i') }}</span>
            </div>
        @empty
            <p class="text-xs text-gray-400">{{ __('Nenhum evento de auditoria registrado ainda.') }}</p>
        @endforelse
    </section>
</div>
