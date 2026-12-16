<div class="flex items-start justify-between gap-2">
    <div class="min-w-0">
        <p class="text-xs text-gray-400" x-text="types[step.type].label"></p>
        <h4 class="mt-1 break-words text-sm font-semibold text-white" x-text="label(id)"></h4>
        <p class="mt-1 break-all font-mono text-[11px] text-gray-500" x-text="id"></p>
    </div>
    <button type="button" x-show="definition.entry_step !== id" @click="definition.entry_step = id"
            class="workflow-tool shrink-0">Tornar inicial</button>
</div>

<template x-if="step.type === 'ai_decision' || step.type === 'tool'">
    <label class="block">
        <span class="ui-label">Agente</span>
        <select @change="step.agent_id = Number($event.target.value) || null" class="ui-control">
            <option value="" :selected="!step.agent_id" x-text="step.type === 'tool' ? 'Automático' : 'IA padrão'"></option>
            <template x-if="step.agent_id && !agents.some(agent => agent.id === Number(step.agent_id))">
                <option :value="step.agent_id" selected x-text="'Agente indisponível #' + step.agent_id"></option>
            </template>
            <template x-for="agent in agents" :key="agent.id">
                <option :value="agent.id"
                        :selected="agent.id === Number(step.agent_id)"
                        :disabled="!agent.ativo || (step.type === 'ai_decision' && !agent.published_version_id)"
                        x-text="agent.nome + (!agent.ativo ? ' (pausado)' : step.type === 'ai_decision' && !agent.published_version_id ? ' (sem versão publicada)' : '')"></option>
            </template>
        </select>
    </label>
</template>

<template x-if="step.type === 'ai_decision' || step.type === 'approval'">
    <label class="block">
        <span class="ui-label" x-text="step.type === 'approval' ? 'Pergunta para aprovação' : 'Instrução para decidir'"></span>
        <textarea x-model="step.prompt" class="ui-control" rows="3" :maxlength="step.type === 'approval' ? 300 : 1000"
                  placeholder="Ex.: classifique a intenção do cliente"></textarea>
    </label>
</template>

<template x-if="step.type === 'condition'">
    <div class="space-y-3">
        <label class="block">
            <span class="ui-label">Campo do fluxo</span>
            <input type="text" x-model="step.field" class="ui-control" placeholder="message">
        </label>
        <label class="block">
            <span class="ui-label">Comparação</span>
            <select x-model="step.op" class="ui-control">
                @foreach (['eq' => 'Igual a', 'neq' => 'Diferente de', 'in' => 'Está na lista', 'contains' => 'Contém', 'contains_word' => 'Contém a palavra', 'gt' => 'Maior que', 'gte' => 'Maior ou igual', 'lt' => 'Menor que', 'lte' => 'Menor ou igual', 'exists' => 'Existe'] as $operator => $name)
                    <option value="{{ $operator }}">{{ $name }}</option>
                @endforeach
            </select>
        </label>
        <div x-show="step.op !== 'exists'" x-data="workflowValue(() => step.value, value => step.value = value)">
            <span class="ui-label">Valor de comparação</span>
            <div x-html="valueFields"></div>
        </div>
    </div>
</template>

<template x-if="step.type === 'action'">
    <label class="block">
        <span class="ui-label">Ação executada</span>
        <select :value="step.action" @change="changeAction($event)" class="ui-control">
            <template x-for="(label, key) in actions" :key="key">
                <option :value="key" :selected="key === step.action" x-text="label"></option>
            </template>
        </select>
    </label>
</template>

<template x-if="step.type === 'wait'">
    <label class="block">
        <span class="ui-label">Tempo de espera (minutos)</span>
        <input type="number" min="1" max="43200" x-model.number="step.minutes" class="ui-control">
    </label>
</template>

<template x-if="step.type === 'handoff'">
    <div class="space-y-3">
        <label class="block">
            <span class="ui-label">Motivo da transferência</span>
            <input type="text" x-model="step.motivo" class="ui-control" maxlength="200">
        </label>
        <label class="block">
            <span class="ui-label">Mensagem ao cliente</span>
            <textarea x-model="step.mensagem" class="ui-control" rows="2" maxlength="400"></textarea>
        </label>
    </div>
</template>

<template x-if="step.type === 'tool'">
    <label class="block">
        <span class="ui-label">Nome da ferramenta</span>
        <input type="text" x-model="step.tool" class="ui-control" placeholder="consultar_estoque">
    </label>
</template>

<template x-if="step.type === 'ai_decision' || step.type === 'tool'">
    <label class="block">
        <span class="ui-label">Salvar resultado no campo</span>
        <input type="text" x-model="step.save_to" maxlength="64" class="ui-control" placeholder="triagem">
        <span x-show="step.type === 'ai_decision'" class="mt-1 block text-xs text-gray-400">A escolha e o motivo ficam disponíveis para as próximas etapas.</span>
    </label>
</template>

@foreach ([
    'params' => ['action', 'Parâmetros da ação'],
    'input_map' => ['tool', 'Campos do fluxo enviados à ferramenta'],
    'static_input' => ['tool', 'Valores fixos enviados à ferramenta'],
] as $field => [$stepType, $fieldLabel])
    <template x-if="step.type === '{{ $stepType }}'">
        <details class="workflow-map">
            <summary class="cursor-pointer font-medium text-gray-200">{{ $fieldLabel }}</summary>
            <div class="mt-2 space-y-2">
                <template x-for="key in Object.keys(step.{{ $field }})" :key="key">
                    <div class="workflow-field-group">
                        <div class="flex items-center gap-1">
                            <input type="text" aria-label="Nome do parâmetro" class="ui-control ui-control-sm"
                                   :value="key" @change="renameKey(step.{{ $field }}, key, $event.target)">
                            <button type="button" class="workflow-tool" aria-label="Remover parâmetro"
                                    @click="delete step.{{ $field }}[key]">×</button>
                        </div>
                        @if ($field === 'input_map')
                            <input type="text" aria-label="Campo de origem" placeholder="state.codigo"
                                   x-model="step.input_map[key]" class="ui-control ui-control-sm">
                        @else
                            <div x-data="workflowValue(() => step.{{ $field }}[key], value => step.{{ $field }}[key] = value)"
                                 x-html="valueFields"></div>
                        @endif
                    </div>
                </template>
                <button type="button" class="workflow-tool" @click="step.{{ $field }}[uniqueKey(step.{{ $field }}, 'campo')] = ''">+ Parâmetro</button>
            </div>
        </details>
    </template>
@endforeach

<template x-if="outputs(step).length || step.type === 'ai_decision'">
    <div class="space-y-2 border-t border-gray-800 pt-3">
        <h5 class="text-sm font-medium text-white">Saídas</h5>
        <template x-for="output in outputs(step)" :key="JSON.stringify([output.key, !!output.route])">
            <div class="workflow-field-group">
                <div class="flex items-center gap-1">
                    <template x-if="output.route">
                        <input type="text" aria-label="Nome da saída" class="ui-control ui-control-sm" :value="output.key"
                               @change="renameKey(step.routes, output.key, $event.target)">
                    </template>
                    <span x-show="!output.route" class="min-w-0 grow truncate text-xs text-gray-300" x-text="output.label"></span>
                    <button type="button" class="workflow-tool" :aria-label="'Conectar ' + output.label" title="Conectar no fluxograma"
                            :aria-pressed="connecting?.id === id && connecting?.output.key === output.key && connecting?.output.route === output.route"
                            @click="connecting = { id, output }; $refs.viewport.focus()">↗</button>
                    <button type="button" x-show="output.route" class="workflow-tool" :aria-label="'Remover saída ' + output.label"
                            @click="delete step.routes[output.key]; connecting = null">×</button>
                </div>
                <select class="ui-control ui-control-sm" :aria-label="'Destino de ' + output.label"
                        @change="setTarget(step, output, $event.target.value); connecting = null">
                    <option value="" :selected="!target(step, output)" x-text="output.optional ? 'Sem destino (opcional)' : 'Escolha o destino'"></option>
                    <template x-for="targetId in ids" :key="targetId">
                        <option :value="targetId" :selected="target(step, output) === targetId"
                                x-text="label(targetId) + ' · ' + targetId"></option>
                    </template>
                </select>
            </div>
        </template>
        <button type="button" x-show="step.type === 'ai_decision'" class="workflow-tool"
                @click="step.routes[uniqueKey(step.routes, 'opcao')] = ''">+ Saída</button>
    </div>
</template>

<div class="border-t border-gray-800 pt-3">
    <button type="button" class="workflow-tool text-red-300" :disabled="ids.length === 1"
            @click="window.appConfirm({ message: 'Remover a etapa e suas conexões?', confirmLabel: 'Remover etapa', tone: 'danger' }).then((ok) => { if (ok) remove(); })">Remover etapa</button>
</div>
