@props(['sm' => false, 'error' => null])
@php
    $key = $error ?? ($attributes->whereStartsWith('wire:model')->first() ?: $attributes->get('name'));
    $hasError = $key && isset($errors) && $errors->has($key);
    $id = $attributes->get('id');
@endphp
<textarea {{ $attributes->class(['ui-control', 'ui-control-sm' => $sm])->merge([
    'rows' => 3,
    'aria-invalid' => $hasError ? 'true' : null,
    'aria-describedby' => $hasError && $id ? $id . '-error' : null,
]) }}>{{ $slot }}</textarea>
