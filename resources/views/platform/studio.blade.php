@php
    $isSuperadminMode = (bool) ($superadminMode ?? false);
    $roleLabels = [
        'owner' => __('Proprietário da Empresa'),
        'admin' => __('Admin da Empresa'),
        'operator' => __('Operador (somente leitura)'),
        'superadmin' => 'Superadmin',
    ];
    $roleLabel = $roleLabels[$userRole ?? 'owner'] ?? __('Admin da Empresa');
    $counts = $studioCounts ?? [];
    $tabs = $isSuperadminMode
        ? [
            'projeto' => ['label' => 'Projeto', 'count' => null],
            'dados' => ['label' => 'Dados da Empresa', 'count' => null],
            'agentes' => ['label' => 'Agentes IA', 'count' => $counts['agentes'] ?? null],
            'workflows' => ['label' => 'Fluxos', 'count' => $counts['workflows'] ?? null],
            'integracoes' => ['label' => 'Integrações', 'count' => $counts['integracoes'] ?? null],
            'templates' => ['label' => 'Templates', 'count' => null],
            'conhecimento' => ['label' => 'Conhecimento', 'count' => $counts['conhecimento'] ?? null],
            'membros' => ['label' => 'Equipe', 'count' => null],
            'operacoes' => ['label' => 'Operações', 'count' => null],
        ]
        : [
            'conhecimento' => ['label' => __('Base de Conhecimento'), 'count' => null],
            'membros' => ['label' => __('Equipe & Permissões'), 'count' => null],
            'operacoes' => ['label' => __('Operações'), 'count' => null],
        ];
    $activeDomain = $isSuperadminMode ? $empresa->domains()->where('status', 'active')->value('hostname') : null;
    $anthropic30d = (float) ($anthropic30dUsd ?? 0.0);
@endphp

<x-app-layout>
    <x-slot name="title">
        {{ $isSuperadminMode ? "Superadmin — {$empresa->nome}" : __('Conhecimento & Equipe') . " — {$empresa->nome}" }}
    </x-slot>

    <div class="space-y-6">
        @if ($isSuperadminMode && $tab !== 'projeto')
            <a href="{{ route('admin.tenants.studio', ['empresa' => $empresa, 'tab' => 'projeto']) }}" class="ui-btn ui-btn-secondary">
                Acompanhar implantação e próximo passo
            </a>
        @endif
        @if ($isSuperadminMode)
            <div class="p-4 sm:p-5 rounded-2xl border border-violet-500/30 bg-gradient-to-r from-violet-500/15 via-violet-500/5 to-gray-900 flex flex-wrap items-center justify-between gap-4">
                <div class="min-w-0 space-y-1.5">
                    <div class="flex flex-wrap items-center gap-2">
                        <p class="text-[11px] font-semibold uppercase tracking-wider text-violet-300">
                            Painel Admin — Agentes &amp; Fluxos Personalizados
                        </p>
                        <span class="ui-badge {{ $empresa->agent_engine_ativo ? 'ui-badge-green' : 'ui-badge-neutral' }}">
                            {{ $empresa->agent_engine_ativo ? 'Motor IA Ativo' : 'Bot Legado' }}
                        </span>
                        @if ($activeDomain)
                            <span class="ui-badge ui-badge-blue font-mono">{{ $activeDomain }}</span>
                        @elseif ($empresa->slug)
                            <span class="ui-badge ui-badge-neutral font-mono">/loja/{{ $empresa->slug }}</span>
                        @endif
                    </div>
                    <p class="text-sm text-white">
                        Configurando <strong>{{ $empresa->nome }}</strong> <span class="text-gray-400">(#{{ $empresa->id }})</span>
                        <span class="text-gray-300"> · </span>
                        <a href="{{ route('admin.costs.index', ['empresa' => $empresa->id]) }}"
                           class="text-xs text-violet-300 hover:text-violet-200 hover:underline tabular-nums">
                            Anthropic 30d: US$ {{ number_format($anthropic30d, $anthropic30d > 0 && $anthropic30d < 1 ? 4 : 2, ',', '.') }} →
                        </a>
                    </p>
                </div>

                <div class="flex min-w-0 w-full flex-wrap items-center gap-2 xl:w-auto">
                    @if (isset($allEmpresas) && $allEmpresas->count() > 1)
                        <form method="GET" action="{{ route('admin.agents.index') }}" class="flex min-w-0 w-full flex-wrap items-center gap-2 sm:w-auto">
                            <input type="hidden" name="tab" value="{{ $tab }}">
                            <label for="admin-studio-empresa" class="text-xs text-gray-400 hidden sm:inline">Trocar empresa:</label>
                            <select id="admin-studio-empresa" name="empresa" onchange="this.form.submit()" class="ui-control ui-control-sm w-full sm:w-64">
                                @foreach ($allEmpresas as $empOption)
                                    <option value="{{ $empOption->id }}" @selected((int) $empOption->id === (int) $empresa->id)>
                                        {{ $empOption->nome }} (#{{ $empOption->id }})
                                    </option>
                                @endforeach
                            </select>
                        </form>
                    @endif
                    <a href="{{ route('admin.tenants.create') }}" class="ui-btn ui-btn-sm ui-btn-accent shrink-0">
                        + Nova Empresa
                    </a>
                    <a href="{{ route('admin.tenants.index') }}" class="ui-btn ui-btn-sm ui-btn-secondary shrink-0">
                        ← Empresas
                    </a>
                </div>
            </div>
        @else
            <div class="p-4 rounded-xl border border-gray-800 bg-gray-900/60 flex flex-wrap items-center justify-between gap-3 text-xs">
                <div>
                    <span class="inline-flex items-center px-2 py-0.5 rounded-md border border-emerald-500/30 bg-emerald-500/10 text-emerald-300 font-semibold mr-2">
                        {{ $roleLabel }}
                    </span>
                    <span class="text-gray-300">
                        @if ($canAdmin ?? true)
                            {{ __('Gerencie a base de conhecimento, a equipe e o status operacional da sua empresa.') }}
                        @else
                            {{ __('Modo Operador: você pode consultar a base de conhecimento e o status operacional. Apenas o Proprietário ou Admin da empresa pode alterar registros.') }}
                        @endif
                    </span>
                </div>
            </div>
        @endif

        <nav class="flex flex-wrap gap-2 border-b border-gray-800 pb-3" aria-label="{{ $isSuperadminMode ? 'Abas do Estúdio Admin' : __('Abas de Conhecimento e Equipe') }}">
            @php
                $sections = $isSuperadminMode ? [
                    '1. Preparar' => ['projeto', 'dados', 'conhecimento'],
                    '2. Configurar' => ['agentes', 'workflows', 'integracoes', 'templates'],
                    '3. Operar' => ['membros', 'operacoes'],
                ] : ['' => array_keys($tabs)];
            @endphp
            @foreach ($sections as $section => $keys)
                @if ($isSuperadminMode)
                    <details class="w-full rounded-xl border border-gray-800 px-2 sm:flex-1 sm:min-w-52"
                             @if (in_array($tab, $keys, true)) open @endif>
                        <summary class="cursor-pointer px-2 py-3 text-sm font-semibold text-gray-200">
                            {{ $section }}
                            @if (in_array($tab, $keys, true))
                                <span class="ml-1 text-xs text-violet-300">{{ $tabs[$tab]['label'] }}</span>
                            @endif
                        </summary>
                        <div class="flex flex-wrap gap-1 pb-2">
                @endif
                @foreach ($keys as $key)
                    @php $meta = $tabs[$key]; @endphp
                    @php
                        $tabHref = $isSuperadminMode
                            ? route('admin.tenants.studio', ['empresa' => $empresa->id, 'tab' => $key])
                            : route('platform.studio', ['tab' => $key]);
                        $activeTabClass = $isSuperadminMode
                            ? 'bg-violet-600/20 text-violet-200 border border-violet-500/30'
                            : 'bg-green-600/20 text-green-300 border border-green-500/30';
                    @endphp
                    <a href="{{ $tabHref }}"
                       @if ($tab === $key) aria-current="page" @endif
                       class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl text-xs sm:text-sm font-medium transition-colors {{ $tab === $key ? $activeTabClass : 'text-gray-400 hover:text-white hover:bg-gray-800' }}">
                        <span>{{ $meta['label'] }}</span>
                        @if ($meta['count'] !== null)
                            <span class="px-1.5 py-0.5 rounded-full text-[11px] tabular-nums {{ $tab === $key ? 'bg-violet-500/30 text-violet-100' : 'bg-gray-800 text-gray-400' }}">
                                {{ $meta['count'] }}
                            </span>
                        @endif
                    </a>
                @endforeach
                @if ($isSuperadminMode)
                        </div>
                    </details>
                @endif
            @endforeach
        </nav>

        @if ($isSuperadminMode)
            @if ($tab === 'projeto')
                <livewire:agency.project-manager :empresa="$empresa" />
            @elseif ($tab === 'dados')
                <livewire:admin.edit-company-with-ai :empresa="$empresa" />
                @include('empresa.partials.settings', ['updateUrl' => route('admin.tenants.update', $empresa), 'requireContactDetails' => false])
                @include('platform.partials.tenant-danger-zone', ['empresa' => $empresa])
            @elseif ($tab === 'membros')
                <livewire:platform.members-manager :empresa="$empresa" />
            @elseif ($tab === 'integracoes')
                <livewire:platform.integrations-manager :empresa="$empresa" />
            @elseif ($tab === 'workflows')
                <livewire:platform.workflows-manager :empresa="$empresa" />
            @elseif ($tab === 'conhecimento')
                <livewire:platform.knowledge-manager :empresa="$empresa" />
            @elseif ($tab === 'templates')
                <livewire:platform.templates-and-fields-manager :empresa="$empresa" />
            @elseif ($tab === 'operacoes' && is_array($operationsData ?? null))
                @include('operations.partials.tenant-overview', $operationsData)
            @else
                <livewire:platform.agents-manager :empresa="$empresa" />
            @endif
        @else
            @if ($tab === 'membros')
                <livewire:platform.members-manager :empresa="$empresa" />
            @elseif ($tab === 'operacoes' && is_array($operationsData ?? null))
                @include('operations.partials.tenant-overview', $operationsData)
            @else
                <livewire:platform.knowledge-manager :empresa="$empresa" />
            @endif
        @endif
    </div>
</x-app-layout>
