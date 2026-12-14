@props(['disabled' => false, 'sm' => false, 'error' => null])
{{-- Legacy Breeze name; same control as <x-input>. --}}
<x-input :disabled="$disabled" :sm="$sm" :error="$error" {{ $attributes }} />
