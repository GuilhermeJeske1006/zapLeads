@php
    $isSuperadminMode = (bool) ($superadminMode ?? false);
    $roleLabels = [
        'owner' => __('Proprietário da Empresa'),
        'admin' => __('Admin da Empresa'),
        'operator' => __('Operador (somente leitura)'),
        'superadmin' => 'Superadmin',
    ];
    $roleLabel = $roleLabels[$userRole ?? 'owner'] ?? __('Admin da Empresa');
    $tabs = $isSuperadminMode
        ? [
            'agentes' => 'Agentes IA',
            'workflows' => 'Fluxos (Workflows)',
            'integracoes' => 'Integrações & Ferramentas',
            'templates' => 'Templates & Campos',
            'conhecimento' => 'Conhecimento',
            'operacoes' => 'Operações',
        ]
        : [
            'conhecimento' => __('Base de Conhecimento'),
            'membros' => __('Equipe & Permissões'),
            'operacoes' => __('Operações'),
        ];
@endphp

<x-app-layout>
    <x-slot name="title">
        {{ $isSuperadminMode ? "Superadmin — Agentes & Fluxos: {$empresa->nome}" : __('Conhecimento & Equipe') . " — {$empresa->nome}" }}
    </x-slot>

    <div class="space-y-6">
        @if ($isSuperadminMode)
            <div class="p-4 rounded-xl border border-violet-500/30 bg-violet-500/10 flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0">
                    <p class="text-xs font-semibold uppercase tracking-wider text-violet-300">
                        Painel Admin — Agentes &amp; Fluxos Personalizados
                    </p>
                    <p class="text-sm text-white mt-0.5">
                        Configurando <strong>{{ $empresa->nome }}</strong> (#{{ $empresa->id }}).
                        <span class="text-gray-300">Agentes IA, fluxos, integrações, templates e personalidade da IA são exclusivos do Painel Admin.</span>
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2 shrink-0">
                    @if (isset($allEmpresas) && $allEmpresas->count() > 1)
                        <form method="GET" action="{{ route('admin.agents.index') }}" class="flex items-center gap-2">
                            <input type="hidden" name="tab" value="{{ $tab }}">
                            <label for="admin-studio-empresa" class="sr-only">Selecionar empresa</label>
                            <select id="admin-studio-empresa" name="empresa" onchange="this.form.submit()" class="ui-control ui-control-sm w-auto">
                                @foreach ($allEmpresas as $empOption)
                                    <option value="{{ $empOption->id }}" @selected((int) $empOption->id === (int) $empresa->id)>
                                        {{ $empOption->nome }} (#{{ $empOption->id }})
                                    </option>
                                @endforeach
                            </select>
                        </form>
                    @endif
                    <a href="{{ route('admin.operations.index') }}" class="ui-btn ui-btn-sm ui-btn-secondary shrink-0">
                        ← Operações &amp; Empresas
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
            @foreach ($tabs as $key => $label)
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
                   class="px-4 py-2 rounded-xl text-sm font-medium transition-colors {{ $tab === $key ? $activeTabClass : 'text-gray-400 hover:text-white hover:bg-gray-800' }}">
                    {{ $label }}
                </a>
            @endforeach
        </nav>

        @if ($isSuperadminMode)
            @if ($tab === 'integracoes')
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
