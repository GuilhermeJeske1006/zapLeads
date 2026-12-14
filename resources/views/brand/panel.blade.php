<x-app-layout>
    <x-slot name="title">Painel da Marca — {{ $brand->nome }}</x-slot>

    <div class="space-y-6">
        <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-3">
            <h2 class="text-sm font-semibold text-white">Empresas Autorizadas ({{ $empresas->count() }})</h2>
            <ul class="divide-y divide-gray-800 text-sm">
                @foreach ($empresas as $emp)
                    <li class="py-2 flex items-center justify-between">
                        <span class="text-gray-200">{{ $emp->nome }}</span>
                        <span class="text-xs text-gray-400">{{ $emp->quota?->kill_switch_active ? 'Kill Switch Ativo' : 'Operando' }}</span>
                    </li>
                @endforeach
            </ul>
        </section>

        <section class="bg-gray-900 border border-gray-800 rounded-2xl p-5 space-y-3">
            <h2 class="text-sm font-semibold text-white">Domínios da Marca ({{ $domains->count() }})</h2>
            <ul class="divide-y divide-gray-800 text-sm">
                @foreach ($domains as $d)
                    <li class="py-2 flex items-center justify-between">
                        <span class="text-gray-200">{{ $d->hostname }}</span>
                        <span class="text-xs text-gray-400">{{ $d->status }} / TLS {{ $d->tls_status }}</span>
                    </li>
                @endforeach
            </ul>
        </section>
    </div>
</x-app-layout>
