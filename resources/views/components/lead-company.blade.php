@props(['lead'])

{{-- The lead's company in a list row: who decides and the CNPJ, or a nudge to pick among candidates. --}}
@if ($lead->cnpj_match_status === 'ambiguo' && !$lead->cnpj)
    <span {{ $attributes->merge(['class' => 'inline-flex items-center px-1.5 py-0.5 rounded text-xs bg-amber-500/15 text-amber-300 border border-amber-500/30']) }}>
        {{ __('messages.choose_company') }}
    </span>
@elseif ($lead->decisor_nome || $lead->cnpj)
    <p {{ $attributes->merge(['class' => 'text-xs text-gray-400 truncate']) }}>
        @if ($lead->decisor_nome)
            <span class="text-gray-300">{{ $lead->decisor_nome }}</span>@if ($lead->decisor_cargo) · {{ $lead->decisor_cargo }}@endif
        @endif
        @if ($lead->cnpj)
            @if ($lead->decisor_nome) · @endif<span class="font-mono">{{ \App\Support\Cnpj::format($lead->cnpj) }}</span>
        @endif
    </p>
@endif
