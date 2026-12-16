<x-app-layout>
    <x-slot name="title">{{ __('messages.empresa') }}</x-slot>

    @include('empresa.partials.settings', ['updateUrl' => route('empresa.update')])
</x-app-layout>
