@props(['cols' => 1])
<tr><td colspan="{{ $cols }}" {{ $attributes->class(['ui-table-empty']) }}>{{ $slot->isEmpty() ? __('messages.no_results') : $slot }}</td></tr>
