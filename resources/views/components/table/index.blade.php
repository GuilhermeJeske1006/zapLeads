{{--
    Standard table. Wrap order: <x-table :caption="..."><x-slot:head><tr><x-table.th>..</x-table.th></tr></x-slot:head> rows </x-table>
    Scroll container + caption (sr-only) included; empty state via <x-table.empty :cols="n">.
--}}
@props(['caption' => null, 'flush' => false])
<div {{ $attributes->class(['ui-table-wrap']) }}>
    <table class="ui-table">
        @if ($caption)<caption class="sr-only">{{ $caption }}</caption>@endif
        <thead>{{ $head }}</thead>
        <tbody>{{ $slot }}</tbody>
    </table>
</div>
