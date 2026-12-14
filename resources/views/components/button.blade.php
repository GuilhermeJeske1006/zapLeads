@props(['variant' => 'secondary', 'sm' => false, 'href' => null])
@php
    $classes = ['ui-btn', 'ui-btn-sm' => $sm, 'ui-btn-' . $variant];
@endphp
@if ($href)
    <a href="{{ $href }}" {{ $attributes->class($classes) }}>{{ $slot }}</a>
@else
    <button {{ $attributes->class($classes)->merge(['type' => 'button']) }}>{{ $slot }}</button>
@endif
