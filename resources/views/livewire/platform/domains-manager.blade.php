@php
    $input = 'w-full px-3 py-2 bg-gray-800 border border-gray-700 rounded-xl text-sm text-gray-200 focus:outline-none focus:border-green-500';
@endphp

<div class="space-y-6">
    @if ($feedback !== '')
        <div class="px-4 py-3 rounded-xl bg-emerald-500/10 border border-emerald-500/30 text-emerald-300 text-sm">
            {{ $feedback }}
        </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-4">
            <h2 class="text-sm font-semibold text-white">Marcas White Label ({{ $brands->count() }})</h2>
            <div class="space-y-2">
                @forelse ($brands as $b)
                    <div wire:key="brand-{{ $b->id }}" class="p-3 rounded-xl border border-gray-800 flex items-center justify-between text-xs">
                        <div>
                            <p class="text-sm font-medium text-white">{{ $b->nome }} <span class="text-gray-400">({{ $b->slug }})</span></p>
                            <p class="text-gray-400">Tema: {{ $b->tema }} · Cor: {{ $b->cor_primaria }}</p>
                        </div>
                        <span class="text-gray-400">{{ $b->domains_count }} domínios</span>
                    </div>
                @empty
                    <p class="text-xs text-gray-500">Nenhuma marca cadastrada.</p>
                @endforelse
            </div>

            <form wire:submit="createBrand" class="pt-4 border-t border-gray-800 space-y-3">
                <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">Nova Marca</h3>
                <div class="grid grid-cols-2 gap-2">
                    <input type="text" wire:model="brandSlug" placeholder="slug-marca" class="{{ $input }}">
                    <input type="text" wire:model="brandNome" placeholder="Nome da marca" class="{{ $input }}">
                </div>
                @error('brandNome') <p class="text-xs text-red-400">{{ $message }}</p> @enderror
                <div class="grid grid-cols-3 gap-2">
                    <input type="text" wire:model="brandCorPrimaria" placeholder="#16a34a" class="{{ $input }}">
                    <input type="text" wire:model="brandCorFundo" placeholder="#030712" class="{{ $input }}">
                    <select wire:model="brandTema" class="{{ $input }}">
                        <option value="dark">dark</option>
                        <option value="light">light</option>
                    </select>
                </div>
                <input type="email" wire:model="brandSuporteEmail" placeholder="suporte@marca.example" class="{{ $input }}">
                <button type="submit" class="w-full py-2 rounded-xl bg-green-600 hover:bg-green-500 text-white text-sm font-medium">
                    Criar Marca
                </button>
            </form>
        </section>

        <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-4">
            <h2 class="text-sm font-semibold text-white">Cadastrar Domínio Personalizado</h2>
            <form wire:submit="registerDomain" class="space-y-3">
                <select wire:model="domainBrandId" class="{{ $input }}">
                    <option value="">Selecione a marca...</option>
                    @foreach ($brands as $b) <option value="{{ $b->id }}">{{ $b->nome }}</option> @endforeach
                </select>
                <input type="text" wire:model="domainHostname" placeholder="app.cliente.example" class="{{ $input }}">
                @error('domainHostname') <p class="text-xs text-red-400">{{ $message }}</p> @enderror
                <div class="grid grid-cols-2 gap-2">
                    <select wire:model="domainTipo" class="{{ $input }}">
                        @foreach (\App\Models\Domain::TYPES as $type)
                            <option value="{{ $type }}">{{ $type }}</option>
                        @endforeach
                    </select>
                    <select wire:model="domainEmpresaId" class="{{ $input }}">
                        <option value="">Sem vínculo de tenant</option>
                        @foreach ($empresas as $emp) <option value="{{ $emp->id }}">{{ $emp->nome }}</option> @endforeach
                    </select>
                </div>
                <button type="submit" class="w-full py-2 rounded-xl bg-green-600 hover:bg-green-500 text-white text-sm font-medium">
                    Registrar Domínio
                </button>
            </form>
        </section>
    </div>

    <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-3">
        <h2 class="text-sm font-semibold text-white">Domínios ({{ $domains->count() }})</h2>
        @forelse ($domains as $d)
            <div wire:key="dom-{{ $d->id }}" class="p-3 rounded-xl border border-gray-800 flex flex-wrap items-center justify-between gap-3 text-xs">
                <div class="space-y-0.5">
                    <p class="text-sm font-medium text-white">{{ $d->hostname }} <span class="text-gray-400">({{ $d->tipo }})</span></p>
                    <p class="text-gray-400">Marca: {{ $d->brand?->nome }} · Status: <strong>{{ $d->status }}</strong> · TLS: <strong>{{ $d->tls_status }}</strong></p>
                    <p class="font-mono text-[11px] text-gray-500">TXT {{ $d->txtRecordHost() }} = {{ $d->txtRecordValue() }}</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <button type="button" wire:click="verifyDns({{ $d->id }})" class="px-2.5 py-1.5 rounded-lg bg-gray-800 text-gray-200">Verificar DNS</button>
                    <button type="button" wire:click="provisionTls({{ $d->id }})" class="px-2.5 py-1.5 rounded-lg bg-gray-800 text-blue-300">Provisionar TLS</button>
                    <button type="button" wire:click="disableDomain({{ $d->id }})" class="px-2.5 py-1.5 rounded-lg bg-red-600/20 text-red-300">Desativar</button>
                </div>
            </div>
        @empty
            <p class="text-xs text-gray-500">Nenhum domínio cadastrado.</p>
        @endforelse
    </section>
</div>
