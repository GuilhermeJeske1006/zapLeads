@php
$user = auth()->user();
$brand = app(\App\Services\WhiteLabel\BrandContext::class);
$activeEmpresa = app(\App\Services\Tenancy\TenantContext::class)->empresa() ?? $user?->resolvedEmpresa();
$accessibleEmpresas = $user ? $user->accessibleEmpresas() : collect();
$canSwitchTenant = $accessibleEmpresas->count() > 1 && $brand->domain()?->empresa_id === null;
$isMasterAdmin = (bool) $user?->isMasterAdmin();
$isSuperAdminArea = $isMasterAdmin && request()->routeIs('admin.*');
$currentTab = (string) request()->query('tab', 'conhecimento');

$tenantRole = $activeEmpresa ? $user?->roleIn($activeEmpresa) : null;
$tenantRoleLabel = match ($tenantRole) {
    'owner' => __('Proprietário'),
    'admin' => __('Admin da Empresa'),
    'operator' => __('Operador'),
    default => $isMasterAdmin ? __('Superadmin') : __('Admin da Empresa'),
};

if ($isSuperAdminArea) {
    $superAdminItems = [
        ['route' => 'admin.operations.index', 'match' => ['admin.operations.*'], 'label' => 'Operações & Empresas', 'icon' => 'M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
        ['route' => 'admin.tenants.create', 'match' => ['admin.tenants.create'], 'label' => 'Nova Empresa', 'icon' => 'M12 4v16m8-8H4'],
        ['route' => 'admin.agents.index', 'match' => ['admin.agents.*', 'admin.tenants.studio'], 'label' => 'Agentes & Fluxos', 'icon' => 'M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z'],
        ['route' => 'admin.costs.index', 'match' => ['admin.costs.*'], 'label' => __('messages.nav_admin_costs'), 'icon' => 'M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z'],
        ['route' => 'admin.domains.index', 'match' => ['admin.domains.*'], 'label' => 'Marcas e Domínios', 'icon' => 'M21 12a9 9 0 01-9 9m9-9a9 9 0 00-9-9m9 9H3m9 9a9 9 0 01-9-9m9 9c1.657 0 3-4.03 3-9s-1.343-9-3-9m0 18c-1.657 0-3-4.03-3-9s1.343-9 3-9'],
    ];

    if (config('services.billing.ui_enabled')) {
        $superAdminItems[] = ['route' => 'admin.subscriptions.index', 'match' => ['admin.subscriptions.*'], 'label' => 'Assinaturas', 'icon' => 'M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z'];
    }

    $navGroups = [
        [
            'label' => 'Superadmin',
            'items' => $superAdminItems,
        ],
    ];
} else {
    $prospeccaoItems = [
        ['module' => 'prospeccao', 'route' => 'prospeccao.index', 'label' => __('messages.nav_prospecting'), 'icon' => 'M9 20l-5.447-2.724A1 1 0 013 16.382V5.618a1 1 0 01.553-.894L9 2m0 18l6-3m-6 3V2m6 15l5.447 2.724A1 1 0 0021 18.382V7.618a1 1 0 00-.553-.894L15 4m0 13V4m0 13l-6 3'],
        ['module' => 'piloto', 'route' => 'piloto.index', 'label' => __('messages.nav_autopilot'), 'icon' => 'M13 10V3L4 14h7v7l9-11h-7z'],
    ];

    if (config('simulator.enabled')) {
        $prospeccaoItems[] = ['module' => 'simulador', 'route' => 'simulador.index', 'label' => __('simulator.title'), 'icon' => 'M9.75 3v6.75L5.25 18a2 2 0 001.8 3h9.9a2 2 0 001.8-3l-4.5-8.25V3M8.25 3h7.5M7.5 15h9'];
    }

    $navGroups = [
        [
            'label' => null,
            'items' => [
                ['module' => 'dashboard', 'route' => 'dashboard', 'label' => __('messages.nav_dashboard'), 'icon' => 'M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6'],
            ],
        ],
        [
            'label' => __('messages.nav_group_clientes'),
            'items' => [
                ['module' => 'leads', 'route' => 'leads.index', 'label' => __('messages.nav_leads'), 'icon' => 'M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z'],
                ['module' => 'chat', 'route' => 'chat.index', 'label' => __('messages.nav_chat'), 'icon' => 'M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z'],
                ['module' => 'agenda', 'route' => 'agenda.index', 'label' => __('calendar.title'), 'icon' => 'M8 2v4m8-4v4M3 10h18M5 4h14a2 2 0 012 2v14a2 2 0 01-2 2H5a2 2 0 01-2-2V6a2 2 0 012-2z'],
            ],
        ],
        [
            'label' => __('messages.nav_group_prospeccao'),
            'items' => $prospeccaoItems,
        ],
        [
            'label' => __('messages.nav_group_loja'),
            'items' => [
                ['module' => 'produtos', 'route' => 'produtos.index', 'label' => __('messages.nav_products'), 'icon' => 'M20 13V7a2 2 0 00-1-1l-7-4a2 2 0 00-2 0L3 6a2 2 0 00-1 1v6a2 2 0 001 1l7 4a2 2 0 002 0l7-4a2 2 0 001-1zM3 7l9 5 9-5M12 22V12'],
                ['module' => 'empresa', 'route' => 'empresa.edit', 'label' => __('messages.nav_empresa'), 'icon' => 'M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4'],
                ['module' => 'empresa', 'route' => 'platform.studio', 'query' => ['tab' => 'conhecimento'], 'tab_group' => ['conhecimento', 'membros', 'operacoes'], 'label' => __('Conhecimento & Equipe'), 'icon' => 'M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253'],
            ],
        ],
    ];

    $navGroups = array_values(array_filter(array_map(function (array $group) use ($brand, $activeEmpresa) {
        $group['items'] = array_values(array_filter(
            $group['items'],
            fn (array $item) => !isset($item['module']) || $brand->hasModule($item['module'], $activeEmpresa),
        ));

        return $group;
    }, $navGroups), fn (array $group) => count($group['items']) > 0));

    $managedBrands = $user
        ? $user->brands()->orderBy('nome')->get(['brands.id', 'brands.nome'])
        : collect();

    if ($managedBrands->isNotEmpty()) {
        $navGroups[] = [
            'label' => 'Marca',
            'items' => $managedBrands->map(fn ($b) => [
                'route' => 'brand.panel.index',
                'params' => ['brand' => $b->id],
                'label' => $managedBrands->count() === 1 ? 'Painel da Marca' : "Marca: {$b->nome}",
                'icon' => 'M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z',
            ])->all(),
        ];
    }
}
@endphp

@if ($isSuperAdminArea)
    <div class="mx-2 mb-3 px-3 py-2.5 rounded-xl border border-violet-500/30 bg-violet-500/10">
        <p class="text-[10px] font-semibold uppercase tracking-widest text-violet-300">Painel Superadmin</p>
        <p class="text-xs text-gray-300 mt-0.5">Gestão global da plataforma</p>
    </div>
@elseif ($activeEmpresa)
    <div class="mx-2 mb-2.5 px-3 py-2 rounded-xl border border-gray-800 bg-gray-950/50">
        <p class="text-[10px] font-semibold uppercase tracking-widest text-emerald-400">{{ $tenantRoleLabel }}</p>
        <p class="text-xs font-medium text-white truncate mt-0.5">{{ $activeEmpresa->nome ?: __('Minha Empresa') }}</p>
    </div>
@endif

@if (!$isSuperAdminArea && $canSwitchTenant && \Illuminate\Support\Facades\Route::has('tenant.switch'))
    <form method="POST" action="{{ route('tenant.switch') }}" class="px-2 pb-2.5 mb-2 border-b border-gray-800/80">
        @csrf
        <label for="tenant-switcher" class="block px-1 mb-1 text-[10px] font-semibold uppercase tracking-widest text-gray-400">{{ __('Empresa ativa') }}</label>
        <select id="tenant-switcher" name="empresa_id" onchange="this.form.submit()"
                class="ui-control ui-control-sm">
            @foreach ($accessibleEmpresas as $empOption)
                <option value="{{ $empOption->id }}" @selected($activeEmpresa && (int) $activeEmpresa->id === (int) $empOption->id)>
                    {{ $empOption->nome }}
                </option>
            @endforeach
        </select>
    </form>
@endif

@foreach ($navGroups as $groupIndex => $group)
    @if ($groupIndex > 0)
        <div class="pt-2.5 mt-1">
            @if ($group['label'])
                <p class="px-3 mb-1 text-[10px] font-semibold uppercase tracking-widest text-gray-400 select-none">{{ $group['label'] }}</p>
            @endif
        </div>
    @elseif ($group['label'])
        <p class="px-3 mb-1 text-[10px] font-semibold uppercase tracking-widest text-gray-400 select-none">{{ $group['label'] }}</p>
    @endif
    @foreach ($group['items'] as $item)
        @if (\Illuminate\Support\Facades\Route::has($item['route']))
            @php
                $params = $item['params'] ?? [];
                $query = $item['query'] ?? [];
                $href = route($item['route'], array_merge($params, $query));
                if (isset($item['tab'])) {
                    $isActive = request()->routeIs($item['route']) && $currentTab === $item['tab'];
                } elseif (isset($item['tab_group'])) {
                    $isActive = request()->routeIs($item['route']) && in_array($currentTab, $item['tab_group'], true);
                } elseif (isset($item['match'])) {
                    $isActive = collect($item['match'])->contains(fn ($pattern) => request()->routeIs($pattern));
                } elseif ($params !== []) {
                    $isActive = request()->fullUrlIs($href . '*');
                } else {
                    $isActive = request()->routeIs($item['route'] . '*');
                }
                $activeClasses = $isSuperAdminArea
                    ? 'bg-violet-600/15 text-violet-200'
                    : 'bg-green-600/15 text-green-300';
                $barClasses = $isSuperAdminArea ? 'bg-violet-400' : 'bg-green-400';
                $iconActiveClasses = $isSuperAdminArea ? 'text-violet-300' : 'text-green-400';
            @endphp
            <a href="{{ $href }}"
               @if ($isActive) aria-current="page" @endif
               class="relative flex items-center gap-3 px-3 py-2 rounded-lg text-sm font-medium transition-colors group
                      {{ $isActive ? $activeClasses : 'text-gray-400 hover:text-white hover:bg-gray-800/70' }}">
                @if ($isActive)
                    <span class="absolute left-0 inset-y-2 w-0.5 rounded-r {{ $barClasses }}" aria-hidden="true"></span>
                @endif
                <svg class="w-[18px] h-[18px] flex-shrink-0 {{ $isActive ? $iconActiveClasses : 'text-gray-500 group-hover:text-gray-300' }} transition-colors" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="{{ $item['icon'] }}"/>
                </svg>
                {{ $item['label'] }}
            </a>
        @endif
    @endforeach
@endforeach

@if ($isMasterAdmin)
    <div class="pt-3 mt-3 border-t border-gray-800/80 px-2">
        @if ($isSuperAdminArea)
            @if ($activeEmpresa && \Illuminate\Support\Facades\Route::has('dashboard'))
                <a href="{{ route('dashboard') }}"
                   class="flex items-center justify-between gap-2 px-3 py-2 rounded-lg text-xs font-medium border border-gray-700 bg-gray-800/70 text-gray-200 hover:bg-gray-800 hover:text-white transition-colors">
                    <span>Painel da Empresa</span>
                    <span aria-hidden="true">→</span>
                </a>
            @endif
        @elseif (\Illuminate\Support\Facades\Route::has('admin.operations.index'))
            <a href="{{ route('admin.operations.index') }}"
               class="flex items-center justify-between gap-2 px-3 py-2 rounded-lg text-xs font-medium border border-violet-500/30 bg-violet-500/10 text-violet-200 hover:bg-violet-500/20 transition-colors">
                <span>Painel Superadmin</span>
                <span aria-hidden="true">→</span>
            </a>
        @endif
    </div>
@endif
