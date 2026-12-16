@php
    $agents = empty($plan['agent']) ? [] : ['agent' => $plan['agent'] + ['key' => 'principal']];
    foreach ($plan['additional_agents'] ?? [] as $index => $agent) {
        $agents['additional_agents.' . $index] = $agent;
    }
    $roles = ['principal' => 'Atendimento principal', 'especialista' => 'Especialista', 'prospeccao' => 'Prospecção'];
    $triggers = ['message.received' => 'Mensagem recebida', 'lead.created' => 'Novo lead', 'manual' => 'Execução manual'];
    $toolPresets = \App\Services\Tools\ToolPresets::definitions();
@endphp

@if ($agents !== [])
    <section class="space-y-2">
        <h3 class="text-sm font-semibold text-white">Agentes ({{ count($agents) }})</h3>
        @foreach ($agents as $path => $agent)
            <details class="space-y-3 rounded-lg border border-gray-800 bg-gray-950/70 p-3 text-sm" wire:key="briefing-agent-{{ $path }}">
                <summary class="cursor-pointer text-gray-200">
                    <strong>{{ $agent['nome'] }}</strong> · {{ $roles[$path === 'agent' ? 'principal' : $agent['tipo']] ?? $agent['tipo'] }}
                </summary>
                <p class="text-xs text-gray-400">Identificador nos fluxos <code>{{ $agent['key'] }}</code></p>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="ui-label">Nome
                        <input class="ui-control" type="text" maxlength="80" wire:model="aiPlanPreview.{{ $path }}.nome">
                    </label>
                    <label class="ui-label">Tom de voz
                        <input class="ui-control" type="text" maxlength="120" wire:model="aiPlanPreview.{{ $path }}.tom">
                    </label>
                </div>
                <label class="ui-label">Objetivo
                    <input class="ui-control" type="text" maxlength="300" wire:model="aiPlanPreview.{{ $path }}.objetivo">
                </label>
                <label class="ui-label">Instruções
                    <textarea class="ui-control" rows="8" maxlength="4000" wire:model="aiPlanPreview.{{ $path }}.instrucoes"></textarea>
                </label>
                <div class="flex flex-wrap gap-4 text-xs text-gray-200">
                    <label class="flex items-center gap-2">
                        <input type="checkbox" wire:model="aiPlanPreview.{{ $path }}.catalogo"> Consultar catálogo
                    </label>
                    <label class="flex items-center gap-2">
                        <input type="checkbox" wire:model="aiPlanPreview.{{ $path }}.handoff"> Permitir encaminhamento humano
                    </label>
                </div>
                <fieldset class="flex flex-wrap gap-4 text-xs text-gray-200">
                    <legend class="ui-label mb-2">Ferramentas internas</legend>
                    @foreach (\App\Services\Admin\AiAutoSetupService::BRIEFING_TOOLS as $name)
                        <label class="flex items-center gap-2">
                            <input type="checkbox" value="{{ $name }}" wire:model="aiPlanPreview.{{ $path }}.ferramentas">
                            {{ $toolPresets[$name]['label'] }}
                        </label>
                    @endforeach
                </fieldset>
            </details>
        @endforeach
    </section>
@endif

@if (!empty($plan['workflows']))
    <section class="space-y-2">
        <h3 class="text-sm font-semibold text-white">Fluxos ({{ count($plan['workflows']) }})</h3>
        @foreach ($plan['workflows'] as $index => $flow)
            @php($definition = json_decode($flow['definition_json'], true))
            <details class="space-y-3 rounded-lg border border-gray-800 bg-gray-950/70 p-3 text-sm" wire:key="briefing-workflow-{{ $index }}">
                <summary class="cursor-pointer text-gray-200">
                    <strong>{{ $flow['nome'] }}</strong> · {{ $triggers[$flow['trigger_type']] ?? $flow['trigger_type'] }}
                </summary>
                <p class="text-sm text-gray-300">{{ $flow['objetivo'] }}</p>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="ui-label">Nome
                        <input class="ui-control" type="text" maxlength="100" wire:model="aiPlanPreview.workflows.{{ $index }}.nome">
                    </label>
                    <label class="ui-label">Gatilho
                        <select class="ui-control" wire:model="aiPlanPreview.workflows.{{ $index }}.trigger_type">
                            @foreach ($triggers as $trigger => $label)
                                <option value="{{ $trigger }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                @if (is_array($definition['steps'] ?? null))
                    <ul class="space-y-1 text-xs text-gray-300" aria-label="Passos do fluxo">
                        @foreach ($definition['steps'] as $id => $step)
                            @if (is_array($step))
                                <li>
                                    <strong>{{ str_replace('_', ' ', $id) }}</strong>
                                    @if ($id === ($definition['entry_step'] ?? null)) <span class="text-gray-400">(início)</span> @endif
                                    @php($description = $step['motivo'] ?? $step['prompt'] ?? $step['params']['message'] ?? $step['params']['note'] ?? null)
                                    @if (is_string($description)) · {{ $description }} @endif
                                    @if (is_string($step['agent_key'] ?? null)) <span class="text-gray-400">· Agente {{ $step['agent_key'] }}</span> @endif
                                </li>
                            @endif
                        @endforeach
                    </ul>
                @endif
                <details class="space-y-2">
                    <summary class="cursor-pointer text-xs text-violet-300">Editar passos e condições</summary>
                    <textarea class="ui-control font-mono" aria-label="Definição JSON do fluxo" rows="10" spellcheck="false" wire:model="aiPlanPreview.workflows.{{ $index }}.definition_json"></textarea>
                </details>
            </details>
        @endforeach
    </section>
@endif

@include('livewire.agency.partials.briefing-notes', ['notes' => $plan])
