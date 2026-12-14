@props(['type' => 'info'])
{{-- errors are announced at once (role=alert), the rest politely (role=status) --}}
<div role="{{ $type === 'error' ? 'alert' : 'status' }}" {{ $attributes->class(['ui-alert', 'ui-alert-' . $type]) }}>{{ $slot }}</div>
