@php
    $input = 'ui-control';
    $statusLabels = [
        'pending' => 'Pendente',
        'verified' => __('DNS Verificado'),
        'provisioning' => __('Provisionando TLS'),
        'active' => __('Ativo'),
        'failed' => 'Falha',
        'disabled' => 'Desativado',
    ];
    $statusBadge = fn (string $s) => match ($s) {
        'active' => 'ui-badge-green',
        'verified', 'provisioning' => 'ui-badge-blue',
        'failed' => 'ui-badge-red',
        'pending' => 'ui-badge-amber',
        default => 'ui-badge-neutral',
    };
    $typeLabels = [
        'admin' => 'Administrativo',
        'product' => __('Subdomínio de Produto'),
        'tenant_subdomain' => __('Subdomínio de Empresa'),
        'tenant_custom' => __('Domínio Próprio do Cliente'),
        'partner' => __('Parceiro White Label'),
    ];
@endphp

<div class="space-y-6">
    @if ($feedback !== '')
        <div class="ui-alert ui-alert-success" role="status" aria-live="polite">
            {{ $feedback }}
        </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <section class="ui-card space-y-4">
            <h2 class="text-sm font-semibold text-white">Marcas White Label ({{ $brands->count() }})</h2>
            <div class="space-y-2">
                @forelse ($brands as $b)
                    <div wire:key="brand-{{ $b->id }}" class="p-3 rounded-xl border border-gray-800 flex flex-wrap items-center justify-between gap-2 text-xs">
                        <div class="flex items-center gap-2.5 min-w-0">
                            <span class="w-4 h-4 rounded-full border border-gray-700 shrink-0" style="background-color: {{ $b->cor_primaria }}" aria-hidden="true"></span>
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-white truncate">{{ $b->nome }} <span class="text-gray-400">({{ $b->slug }})</span></p>
                                <p class="text-gray-400">Tema: {{ $b->tema === 'light' ? 'Claro' : 'Escuro' }} · {{ $b->domains_count }} domínios</p>
                            </div>
                        </div>
                        <div class="flex items-center gap-2">
                            <a href="{{ route('brand.panel.index', $b) }}" class="ui-btn ui-btn-sm ui-btn-secondary">{{ __('Painel') }}</a>
                            <button type="button" wire:click="editBrand({{ $b->id }})" class="ui-btn ui-btn-sm ui-btn-secondary">{{ __('Editar') }}</button>
                            <button type="button" wire:click="deleteBrand({{ $b->id }})"
                                    wire:confirm="Excluir a marca '{{ $b->nome }}' e seus domínios desativados? Não dá para desfazer."
                                    class="ui-btn ui-btn-sm ui-btn-danger-soft">{{ __('Excluir') }}</button>
                        </div>
                        @error("brand.{$b->id}") <p class="ui-error w-full" role="alert">{{ $message }}</p> @enderror
                    </div>
                @empty
                    <p class="text-xs text-gray-400">{{ __('Nenhuma marca cadastrada.') }}</p>
                @endforelse
            </div>

            <form wire:submit="createBrand" class="pt-4 border-t border-gray-800 space-y-3">
                <div class="flex items-center justify-between">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">
                        {{ $editingBrandId ? __('Editar Marca') : __('Nova Marca') }}
                    </h3>
                    @if ($editingBrandId)
                        <button type="button" wire:click="cancelBrandEdit" class="text-xs text-gray-400 hover:text-white">{{ __('Cancelar edição') }}</button>
                    @endif
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="brand-slug" class="ui-label">{{ __('Slug da marca') }}</label>
                        <input id="brand-slug" type="text" wire:model="brandSlug" @disabled($editingBrandId !== null) placeholder="ex.: marca-alfa" class="{{ $input }} disabled:opacity-60">
                    </div>
                    <div>
                        <label for="brand-nome" class="ui-label">{{ __('Nome de exibição') }}</label>
                        <input id="brand-nome" type="text" wire:model="brandNome" placeholder="{{ __('Ex.: Marca Alfa') }}" class="{{ $input }}" @error('brandNome') aria-invalid="true" aria-describedby="brand-nome-error" @enderror>
                    </div>
                </div>
                @error('brandNome') <p id="brand-nome-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <div>
                        <label for="brand-cor-primaria" class="ui-label">{{ __('Cor primária (HEX)') }}</label>
                        <input id="brand-cor-primaria" type="text" wire:model="brandCorPrimaria" placeholder="#16a34a" class="{{ $input }}">
                    </div>
                    <div>
                        <label for="brand-cor-fundo" class="ui-label">{{ __('Cor de fundo (HEX)') }}</label>
                        <input id="brand-cor-fundo" type="text" wire:model="brandCorFundo" placeholder="#030712" class="{{ $input }}">
                    </div>
                    <div>
                        <label for="brand-tema" class="ui-label">{{ __('Tema') }}</label>
                        <select id="brand-tema" wire:model="brandTema" class="{{ $input }}">
                            <option value="dark">{{ __('Escuro (dark)') }}</option>
                            <option value="light">{{ __('Claro (light)') }}</option>
                        </select>
                    </div>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="brand-suporte-email" class="ui-label">{{ __('E-mail de suporte') }}</label>
                        <input id="brand-suporte-email" type="email" wire:model="brandSuporteEmail" placeholder="suporte@marca.example" class="{{ $input }}">
                    </div>
                    <div>
                        <label for="brand-suporte-url" class="ui-label">{{ __('URL de suporte (https://)') }}</label>
                        <input id="brand-suporte-url" type="url" wire:model="brandSuporteUrl" placeholder="https://suporte.marca.example" class="{{ $input }}">
                    </div>
                </div>
                <div>
                    <label for="brand-termos-url" class="ui-label">{{ __('URL dos Termos de Uso (https://)') }}</label>
                    <input id="brand-termos-url" type="url" wire:model="brandTermosUrl" placeholder="https://marca.example/termos" class="{{ $input }}">
                </div>
                <button type="submit" wire:loading.attr="disabled" class="ui-btn ui-btn-primary w-full">
                    {{ $editingBrandId ? __('Salvar Alterações da Marca') : __('Criar Marca') }}
                </button>
            </form>

            @if ($empresas->isNotEmpty())
                <form wire:submit="assignBrandToEmpresa" class="pt-4 border-t border-gray-800 space-y-3">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">{{ __('Vincular Empresa a uma Marca') }}</h3>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                        <div>
                            <label for="assign-empresa" class="ui-label">{{ __('Empresa') }}</label>
                            <select id="assign-empresa" wire:model="assignEmpresaId" class="{{ $input }}">
                                <option value="">{{ __('Selecione a empresa...') }}</option>
                                @foreach ($empresas as $emp) <option value="{{ $emp->id }}">{{ $emp->nome }}</option> @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="assign-brand" class="ui-label">Marca</label>
                            <select id="assign-brand" wire:model="assignBrandId" class="{{ $input }}">
                                <option value="">{{ __('Marca padrão') }}</option>
                                @foreach ($brands as $b) <option value="{{ $b->id }}">{{ $b->nome }}</option> @endforeach
                            </select>
                        </div>
                    </div>
                    <button type="submit" wire:loading.attr="disabled" class="ui-btn ui-btn-sm ui-btn-secondary">
                        {{ __('Aplicar Marca na Empresa') }}
                    </button>
                </form>
            @endif
        </section>

        <section class="ui-card space-y-4">
            <div>
                <h2 class="text-sm font-semibold text-white">{{ __('Cadastrar Domínio Personalizado') }}</h2>
                <p class="text-xs text-gray-400 mt-0.5">Cadastre o subdomínio ou domínio próprio do cliente; o sistema gera automaticamente TXT e CNAME para validação.</p>
            </div>
            <form wire:submit="registerDomain" class="space-y-3">
                <div>
                    <label for="dom-brand" class="ui-label">Marca</label>
                    <select id="dom-brand" wire:model="domainBrandId" class="{{ $input }}">
                        <option value="">{{ __('Selecione a marca...') }}</option>
                        @foreach ($brands as $b) <option value="{{ $b->id }}">{{ $b->nome }}</option> @endforeach
                    </select>
                </div>
                <div>
                    <label for="dom-hostname" class="ui-label">{{ __('Hostname (sem https://)') }}</label>
                    <input id="dom-hostname" type="text" wire:model="domainHostname" placeholder="app.cliente.example" class="{{ $input }}" @error('domainHostname') aria-invalid="true" aria-describedby="dom-hostname-error" @enderror>
                    @error('domainHostname') <p id="dom-hostname-error" class="ui-error" role="alert">{{ $message }}</p> @enderror
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="dom-tipo" class="ui-label">{{ __('Tipo de domínio') }}</label>
                        <select id="dom-tipo" wire:model="domainTipo" class="{{ $input }}">
                            @foreach (\App\Models\Domain::TYPES as $type)
                                <option value="{{ $type }}">{{ $typeLabels[$type] ?? $type }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="dom-empresa" class="ui-label">{{ __('Empresa vinculada (opcional)') }}</label>
                        <select id="dom-empresa" wire:model="domainEmpresaId" class="{{ $input }}">
                            <option value="">{{ __('Sem vínculo exclusivo') }}</option>
                            @foreach ($empresas as $emp) <option value="{{ $emp->id }}">{{ $emp->nome }}</option> @endforeach
                        </select>
                    </div>
                </div>
                <button type="submit" wire:loading.attr="disabled" class="ui-btn ui-btn-primary w-full">
                    {{ __('Registrar Domínio') }}
                </button>
            </form>
        </section>
    </div>

    <section class="ui-card space-y-3">
        <h2 class="text-sm font-semibold text-white">Domínios ({{ $domains->count() }})</h2>
        @forelse ($domains as $d)
            @php
                $dns = $d->dnsInstructions();
                $openUrl = $d->openUrl(request());
            @endphp
            <div wire:key="dom-{{ $d->id }}" class="p-4 rounded-xl border border-gray-800 bg-gray-950/40 space-y-3 text-xs">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <p class="text-sm font-semibold text-white font-mono">{{ $d->hostname }}</p>
                            <span class="ui-badge {{ $statusBadge($d->status) }}">{{ $statusLabels[$d->status] ?? $d->status }}</span>
                            <span class="ui-badge ui-badge-neutral">TLS: {{ $statusLabels[$d->tls_status] ?? $d->tls_status }}</span>
                        </div>
                        <p class="text-gray-400">
                            {{ $typeLabels[$d->tipo] ?? $d->tipo }} · Marca: <strong class="text-gray-200">{{ $d->brand?->nome }}</strong>
                            @if ($d->empresa)
                                · Empresa: <strong class="text-gray-200">{{ $d->empresa->nome }}</strong>
                            @endif
                        </p>
                        <p class="text-gray-300">
                            @if ($d->status === \App\Models\Domain::STATUS_DISABLED)
                                Domínio desativado.
                            @elseif ($d->isActive())
                                Domínio ativo com DNS e TLS verificados.
                            @elseif ($d->canPreviewLocally(request()))
                                Prévia local liberada · DNS e TLS públicos continuam pendentes.
                            @elseif (!$d->dns_verified_at)
                                Confira os registros abaixo e verifique o DNS.
                            @else
                                {{ config('domains.tls_provider') === 'manual' ? 'Instale o certificado no servidor e confirme o HTTPS.' : 'Confira o provisionamento do certificado TLS.' }}
                            @endif
                            @if ($d->last_checked_at) Última verificação em {{ $d->last_checked_at->format('d/m/Y H:i') }}. @endif
                            @if ($d->tls_expires_at) Vencimento do TLS em {{ $d->tls_expires_at->format('d/m/Y') }}. @endif
                        </p>
                        @if ($d->last_error)
                            <p class="text-red-400">Último erro: {{ $d->last_error }}</p>
                        @endif
                        @error("domain.{$d->id}") <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex flex-wrap gap-2">
                        @if ($openUrl)
                            <a href="{{ $openUrl }}" target="_blank" rel="noopener noreferrer" class="ui-btn ui-btn-sm ui-btn-primary">
                                {{ $d->isActive() ? __('Abrir sistema') : __('Abrir prévia local') }}
                            </a>
                        @endif
                        <button type="button" wire:click="verifyDns({{ $d->id }})" wire:loading.attr="disabled" class="ui-btn ui-btn-sm ui-btn-secondary">{{ __('Verificar DNS') }}</button>
                        <button type="button" wire:click="provisionTls({{ $d->id }})" @disabled(!$d->dns_verified_at || $d->status === \App\Models\Domain::STATUS_DISABLED) wire:loading.attr="disabled" class="ui-btn ui-btn-sm ui-btn-secondary text-blue-300">{{ __('Provisionar TLS') }}</button>
                        @if ($d->status === \App\Models\Domain::STATUS_DISABLED)
                            <button type="button" wire:click="deleteDomain({{ $d->id }})"
                                    wire:confirm="Excluir '{{ $d->hostname }}' definitivamente?"
                                    class="ui-btn ui-btn-sm ui-btn-danger-soft">{{ __('Excluir') }}</button>
                        @else
                            <button type="button" wire:click="disableDomain({{ $d->id }})"
                                    wire:confirm="Desativar '{{ $d->hostname }}', revogar TLS e rotacionar o token DNS?"
                                    class="ui-btn ui-btn-sm ui-btn-danger-soft">{{ __('Desativar') }}</button>
                        @endif
                    </div>
                </div>

                {{-- DNS Instructions (TXT + CNAME when required) with 1-click copy --}}
                <div class="grid grid-cols-1 {{ $dns['cname'] ? 'md:grid-cols-2' : '' }} gap-2 pt-2 border-t border-gray-800/80">
                    <div class="p-2.5 rounded-lg bg-gray-900 border border-gray-800 flex items-center justify-between gap-2" x-data="{ ok: false }">
                        <div class="min-w-0 font-mono text-[11px]">
                            <span class="text-violet-300 font-semibold">TXT</span>
                            <span class="text-gray-300 break-all">{{ $dns['txt']['host'] }}</span>
                            <span class="block text-gray-400 break-all">{{ $dns['txt']['value'] }}</span>
                        </div>
                        <button type="button"
                                x-on:click="navigator.clipboard?.writeText(@js($dns['txt']['host'] . ' TXT ' . $dns['txt']['value'])); ok = true; setTimeout(() => ok = false, 2000)"
                                class="ui-btn ui-btn-sm ui-btn-ghost shrink-0">
                            <span x-show="!ok">Copiar</span>
                            <span x-show="ok" x-cloak class="text-emerald-300">OK</span>
                        </button>
                    </div>
                    @if ($dns['cname'])
                        <div class="p-2.5 rounded-lg bg-gray-900 border border-gray-800 flex items-center justify-between gap-2" x-data="{ ok: false }">
                            <div class="min-w-0 font-mono text-[11px]">
                                <span class="text-blue-300 font-semibold">CNAME</span>
                                <span class="text-gray-300 break-all">{{ $dns['cname']['host'] }}</span>
                                <span class="block text-gray-400 break-all">→ {{ $dns['cname']['target'] }}</span>
                            </div>
                            <button type="button"
                                    x-on:click="navigator.clipboard?.writeText(@js($dns['cname']['host'] . ' CNAME ' . $dns['cname']['target'])); ok = true; setTimeout(() => ok = false, 2000)"
                                    class="ui-btn ui-btn-sm ui-btn-ghost shrink-0">
                                <span x-show="!ok">Copiar</span>
                                <span x-show="ok" x-cloak class="text-emerald-300">OK</span>
                            </button>
                        </div>
                    @endif
                </div>
            </div>
        @empty
            <p class="text-xs text-gray-400">{{ __('Nenhum domínio cadastrado.') }}</p>
        @endforelse
    </section>
</div>
