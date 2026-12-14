<x-app-layout>
    <x-slot name="title">Plataforma IA — {{ $empresa->nome }}</x-slot>

    @php
        $tabs = [
            'agentes' => 'Agentes',
            'integracoes' => 'Integrações & Ferramentas',
            'workflows' => 'Workflows',
            'conhecimento' => 'Conhecimento',
            'templates' => 'Templates & Campos',
            'membros' => 'Membros & RBAC',
            'operacoes' => 'Operações',
        ];
    @endphp

    <div class="space-y-6">
        <nav class="flex flex-wrap gap-2 border-b border-gray-800 pb-3" aria-label="{{ __('Abas da Plataforma IA') }}">
            @foreach ($tabs as $key => $label)
                <a href="{{ route('platform.studio', ['tab' => $key]) }}"
                   class="px-4 py-2 rounded-xl text-sm font-medium transition-colors {{ $tab === $key ? 'bg-green-600/20 text-green-300 border border-green-500/30' : 'text-gray-400 hover:text-white hover:bg-gray-800' }}">
                    {{ $label }}
                </a>
            @endforeach
        </nav>

        @if ($tab === 'integracoes')
            <livewire:platform.integrations-manager :empresa="$empresa" />
        @elseif ($tab === 'workflows')
            <livewire:platform.workflows-manager :empresa="$empresa" />
        @elseif ($tab === 'conhecimento')
            <livewire:platform.knowledge-manager :empresa="$empresa" />
        @elseif ($tab === 'templates')
            <livewire:platform.templates-and-fields-manager :empresa="$empresa" />
        @elseif ($tab === 'membros')
            <livewire:platform.members-manager :empresa="$empresa" />
        @elseif ($tab === 'operacoes' && is_array($operationsData ?? null))
            @include('operations.partials.tenant-overview', $operationsData)
        @else
            <livewire:platform.agents-manager :empresa="$empresa" />
        @endif
    </div>
</x-app-layout>
