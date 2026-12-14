<x-app-layout>
    <x-slot name="title">{{ __('messages.leads') }}</x-slot>

    @push('styles')
        <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    @endpush
    @push('scripts')
        <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    @endpush

    <livewire:leads.leads-table :empresa="$empresa" />

    <livewire:leads.lead-dossier :empresa="$empresa" />
</x-app-layout>
