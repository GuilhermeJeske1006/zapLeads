{{--
    Label + control + hint + error, wired for screen readers.
    <x-field :label="__('messages.name')" for="empresa-nome" error="nome" required :hint="...">
        <x-input id="empresa-nome" wire:model="nome" />
    </x-field>
    The control gets aria-invalid/aria-describedby from x-input|x-select|x-textarea (same id + "-error").
--}}
@props(['label', 'for', 'error' => null, 'hint' => null, 'required' => false])
@php $message = $error && isset($errors) ? $errors->first($error) : null; @endphp
<div {{ $attributes->class(['min-w-0']) }}>
    <label for="{{ $for }}" class="ui-label">
        {{ $label }}@if ($required)<span class="ui-required" aria-hidden="true">*</span><span class="sr-only"> ({{ __('messages.required') }})</span>@endif
    </label>
    {{ $slot }}
    @if ($hint)
        <p id="{{ $for }}-hint" class="ui-hint">{{ $hint }}</p>
    @endif
    @if ($message)
        <p id="{{ $for }}-error" class="ui-error" role="alert">{{ $message }}</p>
    @endif
</div>
