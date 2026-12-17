@props(['name'])

@php
    $isDefaultBrand = strcasecmp(trim((string) $name), 'FA labs') === 0;
@endphp

@if ($isDefaultBrand)
    <span {{ $attributes->merge(['class' => 'tracking-tight']) }}><span class="font-extrabold">FA</span> <span class="font-normal text-green-400">labs</span></span>
@else
    <span {{ $attributes->merge(['class' => 'font-bold tracking-tight']) }}>{{ $name }}</span>
@endif
