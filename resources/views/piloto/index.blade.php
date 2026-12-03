<x-app-layout>
    <x-slot name="title">{{ __('messages.nav_autopilot') }}</x-slot>

    <livewire:autopilot.autopilot-panel :empresa="$empresa" />

    <livewire:leads.lead-dossier :empresa="$empresa" />
</x-app-layout>
