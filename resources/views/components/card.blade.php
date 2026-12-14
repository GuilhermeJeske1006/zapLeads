@props(['flush' => false])
<div {{ $attributes->class(['ui-card', 'p-0 overflow-hidden' => $flush]) }}>{{ $slot }}</div>
