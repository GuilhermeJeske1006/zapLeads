<x-app-layout>
    <x-slot name="title">Superadmin — Operações da Plataforma</x-slot>

    <div class="space-y-6">
        <div class="p-4 rounded-xl border border-violet-500/30 bg-violet-500/10 text-xs text-gray-200 flex flex-wrap items-center justify-between gap-3">
            <div>
                <p class="font-semibold text-violet-200 uppercase tracking-wider">Área Exclusiva Superadmin</p>
                <p class="mt-0.5 text-gray-300">
                    Controle global de empresas (tenants), criação guiada de novas empresas, configuração exclusiva de <strong>Agentes IA</strong>, <strong>Fluxos (Workflows)</strong> e integrações por empresa, marcas/domínios, franquias, custos e kill switch.
                </p>
            </div>
            <a href="{{ route('admin.tenants.create') }}" class="ui-btn ui-btn-sm ui-btn-primary shrink-0">
                + Nova Empresa
            </a>
        </div>

        @if (session('status'))
            <div class="ui-alert ui-alert-success" role="status">
                {{ session('status') }}
            </div>
        @endif

        @if ($errors->any())
            <div class="ui-alert ui-alert-error text-xs" role="alert">
                {{ $errors->first() }}
            </div>
        @endif

        <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
            <div class="ui-card">
                <p class="text-xs text-gray-400">Execuções de Agentes ({{ $days }}d)</p>
                <p class="text-2xl font-bold text-white mt-1">{{ $metrics['agents']['total_runs'] }}</p>
                <p class="text-xs text-gray-400 mt-1">Sucesso: {{ $metrics['agents']['success_rate_pct'] }}% | Latência média: {{ $metrics['agents']['avg_latency_ms'] }}ms</p>
            </div>
            <div class="ui-card">
                <p class="text-xs text-gray-400">Delegações Multiagente</p>
                <p class="text-2xl font-bold text-white mt-1">{{ $metrics['delegations']['total'] }}</p>
                <p class="text-xs text-gray-400 mt-1">Bloqueadas: {{ $metrics['delegations']['blocked'] }}</p>
            </div>
            <div class="ui-card">
                <p class="text-xs text-gray-400">Fila &amp; Recuperação</p>
                <p class="text-2xl font-bold text-white mt-1">{{ $metrics['queue']['pending_jobs'] }} pendentes</p>
                <p class="text-xs text-gray-400 mt-1">Falhos: {{ $metrics['queue']['failed_jobs'] }}</p>
            </div>
            <div class="ui-card">
                <div class="flex items-center justify-between gap-2">
                    <p class="text-xs text-gray-400">Custo API ({{ $days }}d)</p>
                    <a href="{{ route('admin.costs.index') }}" class="text-xs text-emerald-400 hover:underline">Detalhar →</a>
                </div>
                <p class="text-2xl font-bold text-white mt-1">US$ {{ number_format((float) $metrics['costs']['total_usd'], 4, ',', '.') }}</p>
                <p class="text-xs text-gray-400 mt-1">Incidentes abertos: {{ $metrics['open_incidents'] }}</p>
            </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <section class="ui-card space-y-3">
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
                            <a href="{{ route('brand.panel.index', $b) }}" class="ui-btn ui-btn-sm ui-btn-secondary shrink-0">
                                Painel da Marca
                            </a>
                        </li>
                    @endforeach
                </ul>
            </section>

            <section class="ui-card space-y-3">
                <div class="flex items-center justify-between gap-2">
                    <h2 class="text-sm font-semibold text-white">Empresas / Tenants ({{ $empresas->count() }})</h2>
                    <a href="{{ route('admin.tenants.create') }}" class="ui-btn ui-btn-sm ui-btn-primary shrink-0">
                        + Nova Empresa
                    </a>
                </div>
                @if ($empresas->isEmpty())
                    <div class="p-4 rounded-xl border border-dashed border-gray-800 bg-gray-950/40 text-center space-y-2.5">
                        <p class="text-sm font-medium text-gray-200">Nenhuma empresa cadastrada ainda</p>
                        <p class="text-xs text-gray-400">
                            Use o assistente para criar a primeira empresa já com conta do proprietário, módulos, agente IA e fluxo prontos.
                        </p>
                        <a href="{{ route('admin.tenants.create') }}" class="ui-btn ui-btn-sm ui-btn-primary">
                            Criar Primeira Empresa →
                        </a>
                    </div>
                @else
                <ul class="divide-y divide-gray-800 text-sm">
                    @foreach ($empresas as $emp)
                        <li class="py-2.5 flex flex-wrap items-center justify-between gap-3">
                            <div class="min-w-0">
                                <span class="text-gray-200 font-medium">{{ $emp->nome }}</span>
                                <span class="block text-xs text-gray-400">
                                    @if ($emp->user?->email)
                                        {{ $emp->user->email }} ·
                                    @endif
                                    {{ $emp->brand?->nome ?? 'Padrão' }} ·
                                    {{ $emp->agents_count ?? 0 }} agente(s) · {{ $emp->workflows_count ?? 0 }} fluxo(s) ·
                                    {{ $emp->quota?->kill_switch_active ? 'KILL SWITCH ATIVO' : 'Ativo' }}
                                    @if ($emp->quota?->monthly_agent_runs_limit)
                                        · Limite: {{ $emp->quota->monthly_agent_runs_limit }} exec/mês
                                    @endif
                                    @if ($emp->quota?->implantation_status && $emp->quota->implantation_status !== 'none')
                                        · Implantação: {{ $emp->quota->implantation_status }}
                                    @endif
                                </span>
                            </div>
                            <div class="flex flex-wrap items-center gap-1.5 shrink-0">
                                <a href="{{ route('admin.tenants.studio', ['empresa' => $emp->id, 'tab' => 'agentes']) }}"
                                   class="ui-btn ui-btn-sm ui-btn-secondary">
                                    Agentes
                                </a>
                                <a href="{{ route('admin.tenants.studio', ['empresa' => $emp->id, 'tab' => 'workflows']) }}"
                                   class="ui-btn ui-btn-sm ui-btn-secondary">
                                    Fluxos
                                </a>
                                <form method="POST" action="{{ route('admin.operations.kill-switch') }}"
                                      onsubmit="return confirm('{{ $emp->quota?->kill_switch_active ? 'Retomar automação desta empresa?' : 'Pausar TODA automação (Kill Switch) para esta empresa?' }}')">
                                    @csrf
                                    <input type="hidden" name="empresa_id" value="{{ $emp->id }}">
                                    <input type="hidden" name="action" value="{{ $emp->quota?->kill_switch_active ? 'resume' : 'halt' }}">
                                    <button type="submit" class="px-2.5 py-1.5 rounded-lg text-xs font-medium {{ $emp->quota?->kill_switch_active ? 'bg-emerald-600/20 text-emerald-300 border border-emerald-500/30' : 'bg-red-600/20 text-red-300 border border-red-500/30' }}">
                                        {{ $emp->quota?->kill_switch_active ? 'Retomar' : 'Pausar' }}
                                    </button>
                                </form>
                            </div>
                        </li>
                    @endforeach
                </ul>
                @endif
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
            <section class="ui-card space-y-4">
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
                        <input id="queue-limit" type="number" name="limit" value="20" min="1" max="100" class="ui-control ui-control-sm w-20 ml-1">
                    </label>
                    <label class="inline-flex items-center gap-1.5 text-gray-300">
                        <input type="checkbox" name="dry_run" value="1" checked>
                        Simular (dry-run)
                    </label>
                    <button type="submit" class="ui-btn ui-btn-sm ui-btn-secondary">
                        Verificar / Recuperar Fila
                    </button>
                </form>
            </section>

            <section class="ui-card space-y-4">
                <div>
                    <h2 class="text-sm font-semibold text-white">Franquias Mensais &amp; Implantação (Controle Interno)</h2>
                    <p class="text-xs text-gray-400 mt-1">Configura limites operacionais de uso e controle de implantação sem cobrança automática.</p>
                </div>
                <form method="POST" action="{{ route('admin.operations.quotas.update') }}" class="space-y-3 text-xs">
                    @csrf
                    <div>
                        <label for="quota-empresa" class="block text-gray-400 mb-1">Empresa (Tenant)</label>
                        <select id="quota-empresa" name="empresa_id" required class="ui-control">
                            @foreach ($empresas as $emp)
                                <option value="{{ $emp->id }}">{{ $emp->nome }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                        <div>
                            <label for="quota-runs" class="block text-gray-400 mb-1">Execuções/mês</label>
                            <input id="quota-runs" type="number" name="monthly_agent_runs_limit" min="1" placeholder="Ilimitado" class="ui-control">
                        </div>
                        <div>
                            <label for="quota-delegations" class="block text-gray-400 mb-1">Delegações/mês</label>
                            <input id="quota-delegations" type="number" name="monthly_delegations_limit" min="1" placeholder="Ilimitado" class="ui-control">
                        </div>
                        <div>
                            <label for="quota-cost" class="block text-gray-400 mb-1">Teto IA (US$)</label>
                            <input id="quota-cost" type="number" name="monthly_cost_usd_limit" min="0" step="0.01" placeholder="Ilimitado" class="ui-control">
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                        <div>
                            <label for="quota-impl-fee" class="block text-gray-400 mb-1">Implantação (centavos)</label>
                            <input id="quota-impl-fee" type="number" name="implantation_fee_cents" min="0" value="0" class="ui-control">
                        </div>
                        <div>
                            <label for="quota-impl-status" class="block text-gray-400 mb-1">Status Implantação</label>
                            <select id="quota-impl-status" name="implantation_status" class="ui-control">
                                @foreach (\App\Models\TenantQuota::IMPLANTATION_STATUSES as $st)
                                    <option value="{{ $st }}">{{ $implantationLabels[$st] ?? $st }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div>
                        <label for="quota-impl-notes" class="block text-gray-400 mb-1">Observações comerciais (opcional)</label>
                        <input id="quota-impl-notes" type="text" name="implantation_notes" maxlength="255" placeholder="Ex.: Pacote onboarding + 2 agentes" class="ui-control">
                    </div>
                    <button type="submit" class="ui-btn ui-btn-sm ui-btn-primary">
                        Salvar Franquias e Implantação
                    </button>
                </form>
            </section>
        </div>

        <section class="ui-card space-y-4">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-sm font-semibold text-white">Provisionar Nova Empresa</h2>
                    <p class="text-xs text-gray-400 mt-1">
                        Para criar empresa com <strong>novo usuário proprietário</strong>, escolha de módulos, marca e franquias, use o assistente completo. Abaixo fica o atalho rápido para usuários já cadastrados.
                    </p>
                </div>
                <a href="{{ route('admin.tenants.create') }}" class="ui-btn ui-btn-sm ui-btn-primary shrink-0">
                    Abrir Assistente Completo →
                </a>
            </div>
            <form method="POST" action="{{ route('admin.operations.tenants.provision') }}" class="grid grid-cols-1 md:grid-cols-3 gap-3 text-xs items-end pt-3 border-t border-gray-800">
                @csrf
                <div>
                    <label for="sa-prov-template" class="block text-gray-400 mb-1">Template Comercial</label>
                    <select id="sa-prov-template" name="template_slug" required class="ui-control">
                        @foreach ($templates as $tpl)
                            <option value="{{ $tpl->slug }}" @selected(old('template_slug') === $tpl->slug)>{{ $tpl->nome }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="sa-prov-nome" class="block text-gray-400 mb-1">Nome da nova empresa</label>
                    <input id="sa-prov-nome" type="text" name="empresa_nome" value="{{ old('empresa_nome') }}" required placeholder="Ex.: Clínica Saúde Total" class="ui-control">
                </div>
                <div>
                    <label for="sa-prov-email" class="block text-gray-400 mb-1">E-mail do proprietário (usuário existente)</label>
                    <input id="sa-prov-email" type="email" name="owner_email" value="{{ old('owner_email') }}" required placeholder="dono@empresa.com" class="ui-control">
                </div>
                <div class="md:col-span-2 flex items-center gap-2 text-gray-300">
                    <input id="sa-prov-kb" type="checkbox" name="create_knowledge_base" value="1" checked>
                    <label for="sa-prov-kb">Criar base de conhecimento inicial vinculada ao agente</label>
                </div>
                <div class="flex md:justify-end">
                    <button type="submit" class="ui-btn ui-btn-sm ui-btn-secondary">
                        Provisionar Rápido
                    </button>
                </div>
            </form>
        </section>

        <section class="ui-card space-y-3">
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
