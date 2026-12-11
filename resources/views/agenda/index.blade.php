<x-app-layout>
    <x-slot name="title">{{ __('calendar.title') }}</x-slot>

    <div class="space-y-8">
        <livewire:agenda.calendar-panel />
        <livewire:agenda.connections-panel />
    </div>
</x-app-layout>
