<x-app-layout>
    <x-slot name="title">Superadmin — Operações da Plataforma</x-slot>

    @php
        $anthropicUsd = (float) ($metrics['costs_anthropic']['total_usd'] ?? 0);
        $otherApiUsd = (float) ($metrics['costs_other']['total_usd'] ?? 0);
        $usd = fn (float $v) => 'US$ ' . number_format($v, $v > 0 && $v < 1 ? 4 : 2, ',', '.');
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
        $quotaMap = $empresas->mapWithKeys(fn ($e) => [
            (string) $e->id => [
                'runs' => $e->quota?->monthly_agent_runs_limit ?? '',
                'delegations' => $e->quota?->monthly_delegations_limit ?? '',
                'cost' => $e->quota?->monthly_cost_usd_limit ?? '',
                'fee' => $e->quota?->implantation_fee_cents ?? 0,
                'status' => $e->quota?->implantation_status ?? 'none',
                'notes' => $e->quota?->implantation_notes ?? '',
            ],
        ])->all();
    @endphp

    <div class="space-y-6">
        {{-- Top Banner --}}
        <div class="p-4 sm:p-5 rounded-2xl border border-violet-500/30 bg-gradient-to-r from-violet-500/15 via-violet-500/5 to-gray-900 flex flex-wrap items-center justify-between gap-4">
            <div>
                <p class="text-[11px] font-semibold text-violet-300 uppercase tracking-wider">Área Exclusiva Superadmin</p>
                <p class="mt-0.5 text-sm text-gray-200 max-w-3xl">
                    Crie empresas em 1 tela, edite <strong>Agentes IA</strong>, <strong>Fluxos</strong> e integrações por empresa, e acompanhe custos da <strong>API Anthropic</strong> isoladamente.
                </p>
            </div>
            <div class="flex min-w-0 flex-wrap items-center gap-2">
                <a href="{{ route('admin.tenants.create', ['modo' => 'ia']) }}" class="ui-btn ui-btn-sm ui-btn-accent">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11a7 7 0 01-7 7m0 0a7 7 0 01-7-7m7 7v4m0 0H8m4 0h4m-4-8a3 3 0 01-3-3V5a3 3 0 116 0v6a3 3 0 01-3 3z"/></svg>
                    Criar por Texto / Áudio (IA)
                </a>
                <a href="{{ route('admin.costs.index') }}" class="ui-btn ui-btn-sm ui-btn-secondary">
                    Custos Anthropic →
                </a>
                <a href="{{ route('admin.tenants.create') }}" class="ui-btn ui-btn-sm ui-btn-primary">
                    + Nova Empresa
                </a>
            </div>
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

        {{-- KPI Cards (Anthropic separated from Other APIs) --}}
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
            <div class="ui-card border-violet-500/35">
                <div class="flex items-center justify-between gap-2">
                    <p class="text-xs text-violet-300 font-medium">API Anthropic ({{ $days }}d)</p>
                    <a href="{{ route('admin.costs.index') }}" class="text-xs text-violet-300 hover:underline">Detalhar →</a>
                </div>
                <p class="text-2xl font-bold text-white mt-1 tabular-nums">{{ $usd($anthropicUsd) }}</p>
                <p class="text-xs text-gray-400 mt-1 tabular-nums">Outras APIs: {{ $usd($otherApiUsd) }}</p>
            </div>
            <div class="ui-card">
                <p class="text-xs text-gray-400">Execuções de Agentes ({{ $days }}d)</p>
                <p class="text-2xl font-bold text-white mt-1 tabular-nums">{{ $metrics['agents']['total_runs'] }}</p>
                <p class="text-xs text-gray-400 mt-1 tabular-nums">@if ($metrics['agents']['success_rate_pct'] === null)
                    {{ __('Sem execuções') }}
                @else
                    Sucesso: {{ $metrics['agents']['success_rate_pct'] }}% · Média: {{ $metrics['agents']['avg_latency_ms'] }}ms
                @endif</p>
            </div>
            <div class="ui-card">
                <p class="text-xs text-gray-400">Empresas &amp; Delegações</p>
                <p class="text-2xl font-bold text-white mt-1 tabular-nums">{{ $empresas->count() }} empresas</p>
                <p class="text-xs text-gray-400 mt-1 tabular-nums">Delegações: {{ $metrics['delegations']['total'] }} (bloq.: {{ $metrics['delegations']['blocked'] }})</p>
            </div>
            <div class="ui-card">
                <p class="text-xs text-gray-400">Fila &amp; Saúde</p>
                <p class="text-2xl font-bold text-white mt-1 tabular-nums">{{ $metrics['queue']['pending_jobs'] }} pendentes</p>
                <p class="text-xs {{ $metrics['queue']['failed_jobs'] > 0 || $metrics['open_incidents'] > 0 ? 'text-amber-300' : 'text-gray-400' }} mt-1 tabular-nums">
                    Falhos: {{ $metrics['queue']['failed_jobs'] }} · Incidentes: {{ $metrics['open_incidents'] }}
                </p>
            </div>
        </div>

        {{-- Main Companies Hub (Front & Center with Instant Search) --}}
        <section class="ui-card space-y-4" x-data="{ search: '' }">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="text-base font-semibold text-white">Empresas / Tenants ({{ $empresas->count() }})</h2>
                    <p class="text-xs text-gray-400">Acesso direto para editar agentes, fluxos, integrações, custos Anthropic ou pausar automação.</p>
                </div>
                <div class="flex flex-wrap items-center gap-2 w-full sm:w-auto">
                    @if ($empresas->count() > 2)
                        <label for="admin-emp-search" class="sr-only">Buscar empresa</label>
                        <input id="admin-emp-search" type="search" x-model="search" placeholder="Filtrar empresa ou e-mail..."
                               class="ui-control ui-control-sm w-full sm:w-56">
                    @endif
                    <a href="{{ route('admin.tenants.create') }}" class="ui-btn ui-btn-sm ui-btn-primary shrink-0">
                        + Nova Empresa
                    </a>
                </div>
            </div>

            @if ($empresas->isEmpty())
                <div class="p-6 rounded-xl border border-dashed border-gray-800 bg-gray-950/40 text-center space-y-3">
                    <p class="text-sm font-medium text-gray-200">Nenhuma empresa cadastrada ainda</p>
                    <p class="text-xs text-gray-400 max-w-md mx-auto">
                        Crie a primeira empresa em 1 tela — já com conta do proprietário, módulos, agente IA e base de conhecimento prontos.
                    </p>
                    <a href="{{ route('admin.tenants.create') }}" class="ui-btn ui-btn-sm ui-btn-primary">
                        Criar Primeira Empresa →
                    </a>
                </div>
            @else
                <div class="divide-y divide-gray-800">
                    @foreach ($empresas as $emp)
                        @php
                            $empAnthropic = (float) ($anthropicByEmpresa[$emp->id]->usd ?? 0.0);
                            $activeDom = $emp->domains->firstWhere('status', 'active');
                            $searchKey = mb_strtolower($emp->nome . ' ' . ($emp->user?->email ?? '') . ' ' . ($emp->brand?->nome ?? '') . ' ' . ($activeDom?->hostname ?? ''));
                        @endphp
                        <div class="py-3 flex flex-col lg:flex-row lg:items-center justify-between gap-3"
                             x-show="!search || @js($searchKey).includes(search.toLowerCase())">
                            <div class="min-w-0 flex-1 space-y-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <a href="{{ route('admin.tenants.studio', $emp) }}" class="text-sm font-semibold text-white hover:underline">{{ $emp->nome }}</a>
                                    @if ($emp->quota?->kill_switch_active)
                                        <span class="ui-badge ui-badge-red">KILL SWITCH ATIVO</span>
                                    @else
                                        <span class="ui-badge {{ $emp->agent_engine_ativo ? 'ui-badge-green' : 'ui-badge-neutral' }}">
                                            {{ $emp->agent_engine_ativo ? 'Motor IA' : 'Legado' }}
                                        </span>
                                    @endif
                                    @if ($activeDom)
                                        <span class="ui-badge ui-badge-blue font-mono">{{ $activeDom->hostname }}</span>
                                    @endif
                                    @if ($emp->hasCustomAnthropicApiKey())
                                        <span class="ui-badge ui-badge-violet">Anthropic própria</span>
                                    @else
                                        <span class="ui-badge ui-badge-neutral">Anthropic fallback</span>
                                    @endif
                                </div>
                                <p class="text-xs text-gray-400">
                                    @if ($emp->user?->email)
                                        {{ $emp->user->email }} ·
                                    @endif
                                    {{ $emp->brand?->nome ?? 'Padrão' }} ·
                                    {{ $emp->agents_count ?? 0 }} agente(s) · {{ $emp->workflows_count ?? 0 }} fluxo(s) ·
                                    <span class="text-violet-300 tabular-nums">Anthropic: {{ $usd($empAnthropic) }}</span>
                                    @if ($emp->quota?->monthly_cost_usd_limit)
                                        <span class="tabular-nums">/ teto {{ $usd((float) $emp->quota->monthly_cost_usd_limit) }}</span>
                                    @endif
                                    @if ($emp->quota?->monthly_agent_runs_limit)
                                        · Limite: {{ $emp->quota->monthly_agent_runs_limit }} exec/mês
                                    @endif
                                </p>
                            </div>
                            <div class="flex min-w-0 flex-wrap items-center gap-1.5">
                                <a href="{{ route('admin.tenants.studio', ['empresa' => $emp->id, 'tab' => 'agentes']) }}"
                                   class="ui-btn ui-btn-sm ui-btn-accent">
                                    Agentes
                                </a>
                                <a href="{{ route('admin.tenants.studio', ['empresa' => $emp->id, 'tab' => 'workflows']) }}"
                                   class="ui-btn ui-btn-sm ui-btn-secondary">
                                    Fluxos
                                </a>
                                <a href="{{ route('admin.tenants.studio', ['empresa' => $emp->id, 'tab' => 'integracoes']) }}"
                                   class="ui-btn ui-btn-sm ui-btn-secondary">
                                    Integrações
                                </a>
                                <a href="{{ route('admin.costs.index', ['empresa' => $emp->id]) }}"
                                   class="ui-btn ui-btn-sm ui-btn-ghost">
                                    Custos
                                </a>
                                <form method="POST" action="{{ route('admin.operations.kill-switch') }}"
                                      data-confirm="{{ $emp->quota?->kill_switch_active ? 'Retomar automação desta empresa?' : 'Pausar TODA automação (Kill Switch) para esta empresa?' }}"
                                      data-confirm-tone="{{ $emp->quota?->kill_switch_active ? 'primary' : 'danger' }}"
                                      data-confirm-action="{{ $emp->quota?->kill_switch_active ? 'Retomar' : 'Pausar' }}">
                                    @csrf
                                    <input type="hidden" name="empresa_id" value="{{ $emp->id }}">
                                    <input type="hidden" name="action" value="{{ $emp->quota?->kill_switch_active ? 'resume' : 'halt' }}">
                                    <button type="submit" class="ui-btn ui-btn-sm {{ $emp->quota?->kill_switch_active ? 'ui-btn-soft' : 'ui-btn-danger-soft' }}">
                                        {{ $emp->quota?->kill_switch_active ? 'Retomar' : 'Pausar' }}
                                    </button>
                                </form>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </section>

        {{-- Secondary Operational Panels --}}
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            {{-- Brands --}}
            <section class="ui-card space-y-3">
                <div class="flex items-center justify-between gap-2">
                    <h2 class="text-sm font-semibold text-white">Marcas &amp; Domínios ({{ $brands->count() }})</h2>
                    <a href="{{ route('admin.domains.index') }}" class="text-xs text-emerald-400 hover:underline">Gerenciar links →</a>
                </div>
                <ul class="divide-y divide-gray-800 text-sm">
                    @forelse ($brands as $b)
                        <li class="py-2 flex items-center justify-between gap-3">
                            <div>
                                <span class="text-gray-200 font-medium">{{ $b->nome }}</span>
                                <span class="text-xs text-gray-400">({{ $b->slug }})</span>
                                <span class="block text-xs text-gray-400">{{ $b->empresas_count }} empresas · {{ $b->domains_count }} domínios</span>
                            </div>
                            <a href="{{ route('brand.panel.index', $b) }}" class="ui-btn ui-btn-sm ui-btn-secondary shrink-0">
                                Painel da Marca
                            </a>
                        </li>
                    @empty
                        <li class="py-3 text-xs text-gray-400">Nenhuma marca White Label cadastrada ainda.</li>
                    @endforelse
                </ul>
            </section>

            {{-- Quotas & Implantation (auto-prefills selected company quota!) --}}
            <section class="ui-card space-y-4"
                     x-data="{
                         quotas: @js($quotaMap),
                         selected: @js((string) ($empresas->first()?->id ?? '')),
                         runs: '', delegations: '', cost: '', fee: 0, status: 'none', notes: '',
                         load() {
                             const q = this.quotas[this.selected] || { runs: '', delegations: '', cost: '', fee: 0, status: 'none', notes: '' };
                             this.runs = q.runs; this.delegations = q.delegations; this.cost = q.cost;
                             this.fee = q.fee; this.status = q.status; this.notes = q.notes;
                         }
                     }"
                     x-init="load()">
                <div>
                    <h2 class="text-sm font-semibold text-white">Franquias Mensais &amp; Teto Anthropic</h2>
                    <p class="text-xs text-gray-400 mt-1">Ao escolher a empresa, os valores atuais são carregados automaticamente.</p>
                </div>
                <form method="POST" action="{{ route('admin.operations.quotas.update') }}" class="space-y-3 text-xs">
                    @csrf
                    <div>
                        <label for="quota-empresa" class="ui-label">Empresa (Tenant)</label>
                        <select id="quota-empresa" name="empresa_id" x-model="selected" @change="load()" required class="ui-control">
                            @foreach ($empresas as $emp)
                                <option value="{{ $emp->id }}">{{ $emp->nome }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                        <div>
                            <label for="quota-runs" class="ui-label text-xs">Execuções/mês</label>
                            <input id="quota-runs" type="number" name="monthly_agent_runs_limit" x-model="runs" min="1" placeholder="Ilimitado" class="ui-control ui-control-sm">
                        </div>
                        <div>
                            <label for="quota-delegations" class="ui-label text-xs">Delegações/mês</label>
                            <input id="quota-delegations" type="number" name="monthly_delegations_limit" x-model="delegations" min="1" placeholder="Ilimitado" class="ui-control ui-control-sm">
                        </div>
                        <div>
                            <label for="quota-cost" class="ui-label text-xs">Teto IA (US$)</label>
                            <input id="quota-cost" type="number" name="monthly_cost_usd_limit" x-model="cost" min="0" step="0.01" placeholder="Ilimitado" class="ui-control ui-control-sm">
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                        <div>
                            <label for="quota-impl-fee" class="ui-label text-xs">Implantação (centavos)</label>
                            <input id="quota-impl-fee" type="number" name="implantation_fee_cents" x-model="fee" min="0" class="ui-control ui-control-sm">
                        </div>
                        <div>
                            <label for="quota-impl-status" class="ui-label text-xs">Status Implantação</label>
                            <select id="quota-impl-status" name="implantation_status" x-model="status" class="ui-control ui-control-sm">
                                @foreach (\App\Models\TenantQuota::IMPLANTATION_STATUSES as $st)
                                    <option value="{{ $st }}">{{ $implantationLabels[$st] ?? $st }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div>
                        <label for="quota-impl-notes" class="ui-label text-xs">Observações comerciais (opcional)</label>
                        <input id="quota-impl-notes" type="text" name="implantation_notes" x-model="notes" maxlength="255" placeholder="Ex.: Pacote onboarding + 2 agentes" class="ui-control ui-control-sm">
                    </div>
                    <button type="submit" class="ui-btn ui-btn-sm ui-btn-primary">
                        Salvar Franquias e Implantação
                    </button>
                </form>
            </section>
        </div>

        {{-- Technical Ops (Kill Switch Global + Queue + Audit) --}}
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <section class="ui-card space-y-4">
                <h2 class="text-sm font-semibold text-white">Controles Globais — Kill Switch &amp; Fila</h2>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                    @foreach (\App\Services\Operations\KillSwitchService::SCOPES as $scope)
                        @php $active = (bool) ($metrics['kill_switch'][$scope] ?? false); @endphp
                        <form method="POST" action="{{ route('admin.operations.kill-switch') }}"
                              data-confirm="{{ $active ? "Retomar escopo global {$scope}?" : "Acionar Kill Switch global para {$scope}? Isso interrompe todas as empresas imediatamente." }}"
                              data-confirm-tone="{{ $active ? 'primary' : 'danger' }}"
                              data-confirm-action="{{ $active ? 'Retomar' : 'Acionar' }}"
                              class="p-3 rounded-xl border border-gray-800 flex flex-wrap items-center justify-between gap-2 text-xs">
                            @csrf
                            <input type="hidden" name="scope" value="{{ $scope }}">
                            <input type="hidden" name="action" value="{{ $active ? 'resume' : 'halt' }}">
                            <div class="min-w-0">
                                <p class="font-medium text-white break-words">{{ $scopeLabels[$scope] ?? $scope }}</p>
                                <p class="{{ $active ? 'text-red-400 font-semibold' : 'text-gray-400' }}">{{ $active ? 'ATIVO' : 'Normal' }}</p>
                            </div>
                            <button type="submit" class="ui-btn ui-btn-sm shrink-0 {{ $active ? 'ui-btn-primary' : 'ui-btn-danger-soft' }}">
                                {{ $active ? 'Retomar' : 'Acionar' }}
                            </button>
                        </form>
                    @endforeach
                </div>

                <form method="POST" action="{{ route('admin.operations.queue-recover') }}" class="pt-3 border-t border-gray-800 flex flex-wrap items-center gap-3 text-xs">
                    @csrf
                    <label for="queue-limit" class="text-gray-400">
                        Limite:
                        <input id="queue-limit" type="number" name="limit" value="20" min="1" max="100" class="ui-control ui-control-sm w-20 ml-1 inline-block">
                    </label>
                    <label class="inline-flex items-center gap-1.5 text-gray-300 cursor-pointer">
                        <input type="checkbox" name="dry_run" value="1" checked>
                        Simular (dry-run)
                    </label>
                    <button type="submit" class="ui-btn ui-btn-sm ui-btn-secondary">
                        Verificar / Recuperar Fila
                    </button>
                </form>
            </section>

            <section class="ui-card space-y-3">
                <h2 class="text-sm font-semibold text-white">Auditoria Recente (PII redigida)</h2>
                <ul class="divide-y divide-gray-800 text-xs text-gray-300 max-h-64 overflow-y-auto">
                    @forelse ($auditLogs as $log)
                        <li class="py-2 flex items-center justify-between gap-4">
                            <span class="truncate">{{ $log->action }} <span class="text-gray-400">({{ $log->actor_role ?? 'system' }})</span></span>
                            <span class="text-gray-400 shrink-0 tabular-nums">{{ $log->created_at?->format('d/m H:i') }}</span>
                        </li>
                    @empty
                        <li class="py-3 text-gray-400">Nenhum evento de auditoria registrado.</li>
                    @endforelse
                </ul>
            </section>
        </div>
    </div>
</x-app-layout>
