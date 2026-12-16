@if (!empty($notes['suggestions']))
    <details class="space-y-2 rounded-lg border border-gray-800 p-3 text-sm" open>
        <summary class="cursor-pointer font-semibold text-white">Sugestões de automação e integração</summary>
        <ul class="space-y-2 text-gray-300">
            @foreach ($notes['suggestions'] as $suggestion)
                <li>
                    <strong class="text-gray-100">{{ $suggestion['titulo'] }}</strong>
                    <p>{{ $suggestion['uso'] }}</p>
                    <p class="text-xs text-gray-400">Pré-requisitos · {{ $suggestion['requisitos'] }}</p>
                </li>
            @endforeach
        </ul>
    </details>
@endif

@if (!empty($notes['test_scenarios']))
    <details class="space-y-2 rounded-lg border border-gray-800 p-3 text-sm">
        <summary class="cursor-pointer font-semibold text-white">Cenários de homologação</summary>
        <ul class="space-y-2 text-gray-300">
            @foreach ($notes['test_scenarios'] as $scenario)
                <li>
                    <p class="font-semibold text-gray-100">{{ $scenario['mensagem'] }}</p>
                    <p>{{ $scenario['resultado'] }}</p>
                </li>
            @endforeach
        </ul>
    </details>
@endif
