<x-app-layout>
    <x-slot name="title">Empresas</x-slot>

    <section class="ui-card space-y-5" aria-labelledby="companies-heading">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 id="companies-heading" class="text-lg font-semibold text-white">Empresas cadastradas</h2>
            <a href="{{ route('admin.tenants.create') }}" class="ui-btn ui-btn-primary">Nova empresa</a>
        </div>

        <form method="GET" action="{{ route('admin.tenants.index') }}" role="search" class="flex flex-wrap items-end gap-2">
            <div class="min-w-0 w-full sm:max-w-sm">
                <label for="company-search" class="ui-label">Nome, slug ou e-mail do proprietário</label>
                <input id="company-search" type="search" name="busca" value="{{ $search }}" class="ui-control">
            </div>
            <button type="submit" class="ui-btn ui-btn-secondary">Buscar</button>
            @if ($search !== '')
                <a href="{{ route('admin.tenants.index') }}" class="ui-btn ui-btn-ghost">Limpar busca</a>
            @endif
        </form>

        <ul class="divide-y divide-gray-800">
            @forelse ($empresas as $empresa)
                <li class="flex flex-wrap items-center justify-between gap-x-3 px-3 py-2">
                    <a href="{{ route('admin.tenants.studio', $empresa) }}"
                       class="min-w-0 flex-1 rounded-lg py-2 hover:bg-gray-800 focus-visible:outline focus-visible:outline-violet-400">
                        <span class="block break-words text-sm font-semibold text-white">
                            {{ $empresa->nome }}
                            @unless ($empresa->ativo) <span class="ui-badge ui-badge-red ml-1">Inativa</span> @endunless
                        </span>
                        <span class="block break-words text-xs text-gray-400">
                            #{{ $empresa->id }}
                            @if ($empresa->brand) · {{ $empresa->brand->nome }} @endif
                            @if ($empresa->user) · {{ $empresa->user->email }} @endif
                        </span>
                        <span class="block text-xs text-gray-300">
                            {{ match ($empresa->project_status) {
                                'draft' => 'Rascunho', 'review' => 'Em revisão', 'tested' => 'Testado',
                                'ready' => 'Pronto para piloto', 'pilot' => 'Em piloto', 'active' => 'Publicado',
                                default => 'Sem projeto',
                            } }} · {{ $empresa->channel_ready ? 'Canal conectado' : ($empresa->channel_configured ? 'Reconectar WhatsApp' : 'Configurar WhatsApp') }}
                        </span>
                    </a>
                    <div class="flex flex-wrap gap-2 py-1">
                        <a href="{{ route('admin.tenants.studio', $empresa) }}#editar-com-ia"
                           class="ui-btn ui-btn-sm ui-btn-secondary" aria-label="Editar {{ $empresa->nome }}">Editar</a>
                        <details>
                            <summary class="cursor-pointer py-2 text-xs text-gray-300">Mais ações</summary>
                            <a href="{{ route('admin.tenants.studio', $empresa) }}#excluir-empresa"
                               class="ui-btn ui-btn-sm ui-btn-danger" aria-label="Excluir {{ $empresa->nome }}">Excluir</a>
                        </details>
                    </div>
                </li>
            @empty
                <li class="px-3 py-4 text-sm text-gray-400">Nenhuma empresa encontrada.</li>
            @endforelse
        </ul>

        {{ $empresas->links() }}
    </section>
</x-app-layout>
