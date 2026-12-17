<x-app-layout>
    <x-slot name="title">Painel da Marca — {{ $brand->nome }}</x-slot>

    <div class="space-y-6">
        <section class="ui-card space-y-3">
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

        <section class="ui-card space-y-3">
            <h2 class="text-sm font-semibold text-white">Domínios da Marca ({{ $domains->count() }})</h2>
            <ul class="divide-y divide-gray-800 text-sm">
                @forelse ($domains as $d)
                    @php($openUrl = $d->openUrl(request()))
                    <li class="py-2 flex flex-wrap items-center justify-between gap-2">
                        <div class="min-w-0">
                            <span class="text-gray-200 font-mono">{{ $d->hostname }}</span>
                            <span class="ml-2 text-xs text-gray-400">{{ $d->status }} / TLS {{ $d->tls_status }}</span>
                        </div>
                        @if ($openUrl)
                            <a href="{{ $openUrl }}" target="_blank" rel="noopener noreferrer" class="ui-btn ui-btn-sm ui-btn-secondary shrink-0">
                                {{ $d->isActive() ? __('Abrir sistema') : __('Abrir prévia local') }}
                            </a>
                        @endif
                    </li>
                @empty
                    <li class="py-2 text-xs text-gray-400">{{ __('Nenhum domínio cadastrado.') }}</li>
                @endforelse
            </ul>
        </section>
    </div>
</x-app-layout>
