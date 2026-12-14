@props(['sm' => false, 'error' => null])
@php
    // The error key is the wire:model / name of the field unless given.
    $key = $error ?? ($attributes->whereStartsWith('wire:model')->first() ?: $attributes->get('name'));
    $hasError = $key && isset($errors) && $errors->has($key);
    $id = $attributes->get('id');
@endphp
<input {{ $attributes->class(['ui-control', 'ui-control-sm' => $sm])->merge([
    'type' => 'text',
    'aria-invalid' => $hasError ? 'true' : null,
    'aria-describedby' => $hasError && $id ? $id . '-error' : null,
]) }}>
