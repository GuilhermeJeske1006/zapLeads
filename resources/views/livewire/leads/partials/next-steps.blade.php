{{-- What the person can do about a blocked draft; a step without url opens the lead's dossier. --}}
@foreach ($steps as $step)
    @if ($step['url'])
        <a href="{{ $step['url'] }}" class="ui-btn ui-btn-sm ui-btn-secondary">{{ $step['label'] }}</a>
    @else
        <button type="button" wire:click="$dispatch('open-lead-dossier', { id: {{ $leadId }} })" class="ui-btn ui-btn-sm ui-btn-secondary">{{ $step['label'] }}</button>
    @endif
@endforeach
