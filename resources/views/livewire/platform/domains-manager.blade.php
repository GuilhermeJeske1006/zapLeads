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
        <div class="ui-alert ui-alert-success" role="status">
            {{ $feedback }}
        </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <section class="ui-card space-y-4">
            <h2 class="text-sm font-semibold text-white">Marcas White Label ({{ $brands->count() }})</h2>
            <div class="space-y-2">
                @forelse ($brands as $b)
                    <div wire:key="brand-{{ $b->id }}" class="p-3 rounded-xl border border-gray-800 flex flex-wrap items-center justify-between gap-2 text-xs">
                        <div>
                            <p class="text-sm font-medium text-white">{{ $b->nome }} <span class="text-gray-400">({{ $b->slug }})</span></p>
                            <p class="text-gray-400">Tema: {{ $b->tema === 'light' ? 'Claro' : 'Escuro' }} · Cor: {{ $b->cor_primaria }} · {{ $b->domains_count }} domínios</p>
                        </div>
                        <div class="flex items-center gap-2">
                            <a href="{{ route('brand.panel.index', $b) }}" class="ui-btn ui-btn-sm ui-btn-secondary">{{ __('Painel') }}</a>
                            <button type="button" wire:click="editBrand({{ $b->id }})" class="ui-btn ui-btn-sm ui-btn-secondary">{{ __('Editar') }}</button>
                        </div>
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
            <h2 class="text-sm font-semibold text-white">{{ __('Cadastrar Domínio Personalizado') }}</h2>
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
            <div wire:key="dom-{{ $d->id }}" class="p-3 rounded-xl border border-gray-800 flex flex-wrap items-center justify-between gap-3 text-xs">
                <div class="space-y-0.5">
                    <p class="text-sm font-medium text-white">{{ $d->hostname }} <span class="text-gray-400">({{ $typeLabels[$d->tipo] ?? $d->tipo }})</span></p>
                    <p class="text-gray-400">Marca: {{ $d->brand?->nome }} · Status: <strong>{{ $statusLabels[$d->status] ?? $d->status }}</strong> · TLS: <strong>{{ $statusLabels[$d->tls_status] ?? $d->tls_status }}</strong></p>
                    <p class="font-mono text-[11px] text-gray-400">TXT {{ $d->txtRecordHost() }} = {{ $d->txtRecordValue() }}</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button type="button" wire:click="verifyDns({{ $d->id }})" wire:loading.attr="disabled" class="ui-btn ui-btn-sm ui-btn-secondary">{{ __('Verificar DNS') }}</button>
                    <button type="button" wire:click="provisionTls({{ $d->id }})" wire:loading.attr="disabled" class="ui-btn ui-btn-sm ui-btn-secondary text-blue-300">{{ __('Provisionar TLS') }}</button>
                    <button type="button" wire:click="disableDomain({{ $d->id }})"
                            wire:confirm="Desativar '{{ $d->hostname }}', revogar TLS e rotacionar o token DNS?"
                            class="ui-btn ui-btn-sm ui-btn-danger-soft">{{ __('Desativar') }}</button>
                </div>
            </div>
        @empty
            <p class="text-xs text-gray-400">{{ __('Nenhum domínio cadastrado.') }}</p>
        @endforelse
    </section>
</div>
