<x-app-layout>
    <x-slot name="title">{{ __('messages.nav_prospecting') }}</x-slot>

    @push('styles')
        <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    @endpush
    @push('scripts')
        <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    @endpush

    <livewire:prospecting.prospecting-wizard :empresa="$empresa" />

    <livewire:leads.lead-dossier :empresa="$empresa" />
</x-app-layout>
