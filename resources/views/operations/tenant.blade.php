<x-app-layout>
    <x-slot name="title">{{ __('Operações') }} — {{ $empresa->nome }}</x-slot>

    @include('operations.partials.tenant-overview')
</x-app-layout>
