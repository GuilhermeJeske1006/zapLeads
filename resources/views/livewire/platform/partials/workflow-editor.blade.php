<div wire:key="workflow-editor-{{ $selected->id }}-{{ $editorRevision }}"
     x-data="workflowEditor(@js($definicaoJson), @js($agents), @js($editorFromPreset), $wire)"
     @keydown.escape.window="connecting = null">
    <header class="flex flex-wrap items-center justify-between gap-3 pb-4">
        <div class="min-w-0">
            <h3 class="text-lg font-semibold text-white">{{ $selected->nome }}</h3>
            <p class="mt-1 text-xs text-gray-400" aria-live="polite" x-text="dirty ? 'Alterações pendentes' : 'Editor de fluxo'">Editor de fluxo</p>
        </div>
        <div class="flex flex-wrap gap-2">
            <button type="button" class="ui-btn ui-btn-sm ui-btn-secondary" :aria-pressed="preview"
                    @click="preview = !preview; connecting = null; $nextTick(() => fit())"
                    x-text="preview ? 'Voltar ao editor' : 'Prévia'">Prévia</button>
            <button type="button" class="ui-btn ui-btn-sm ui-btn-secondary" :disabled="saving"
                    @click="save()" x-text="saving ? 'Salvando…' : 'Salvar rascunho'">Salvar rascunho</button>
            <button type="button" class="ui-btn ui-btn-sm ui-btn-primary" :disabled="saving || dirty"
                    wire:click="publish" wire:loading.attr="disabled">Publicar</button>
        </div>
    </header>

    @error('definicaoJson')
        <p role="alert" class="ui-alert ui-alert-error mb-3">{{ $message }}</p>
    @enderror
    <p x-cloak x-show="error" x-text="error" role="alert" class="ui-alert ui-alert-error mb-3"></p>

    <div class="workflow-workspace" :class="{ 'workflow-workspace-preview': preview }">
        <div class="min-w-0">
            <div class="workflow-toolbar">
                <div x-show="!preview" class="flex flex-wrap items-center gap-2">
                    <label for="workflow-step-type" class="sr-only">Tipo da nova etapa</label>
                    <select id="workflow-step-type" class="ui-control ui-control-sm workflow-type-select" x-model="newType">
                        <template x-for="(type, key) in types" :key="key">
                            <option :value="key" x-text="type.label"></option>
                        </template>
                    </select>
                    <button type="button" @click="add()" class="ui-btn ui-btn-sm ui-btn-secondary">+ Etapa</button>
                </div>
                <div class="flex flex-wrap items-center gap-1">
                    <button type="button" class="workflow-tool" x-show="!preview" @click="organize()">Organizar</button>
                    <button type="button" class="workflow-tool" aria-label="Reduzir zoom" @click="setZoom(zoom - .1)">−</button>
                    <button type="button" class="workflow-tool tabular-nums" title="Ajustar fluxo à tela" @click="fit()" x-text="Math.round(zoom * 100) + '%'"></button>
                    <button type="button" class="workflow-tool" aria-label="Aumentar zoom" @click="setZoom(zoom + .1)">+</button>
                </div>
            </div>
            <p x-cloak x-show="connecting" class="workflow-connect-hint" role="status">
                Selecione no fluxograma a etapa de destino.
                <button type="button" class="underline" @click="connecting = null">Cancelar</button>
            </p>
            <div x-ref="viewport" class="workflow-viewport" :class="{ 'workflow-connecting': connecting }"
                 tabindex="0" role="region" aria-label="Fluxograma">
                <div class="relative overflow-hidden" :style="{ width: size.width * zoom + 'px', height: size.height * zoom + 'px' }">
                    <div class="workflow-plane" :style="{ width: size.width + 'px', height: size.height + 'px', transform: 'scale(' + zoom + ')' }">
                        <svg class="workflow-lines" aria-hidden="true" width="0" height="0">
                            <defs>
                                <marker id="workflow-arrow" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="6" markerHeight="6" orient="auto-start-reverse">
                                    <path d="M 0 0 L 10 5 L 0 10 z" fill="#a78bfa"/>
                                </marker>
                            </defs>
                        </svg>
                        <template x-for="edge in edges" :key="edge.id">
                            <svg class="workflow-lines" aria-hidden="true" :width="size.width" :height="size.height">
                                <path :d="edge.path" fill="none" stroke="#a78bfa" stroke-width="2"
                                      :opacity="preview || selected === edge.source || selected === edge.target ? .95 : .55"
                                      marker-end="url(#workflow-arrow)"/>
                            </svg>
                        </template>

                        <template x-for="edge in edges.filter(edge => edge.label)" :key="edge.id">
                            <span class="workflow-edge-label" :style="{ left: edge.x + 'px', top: edge.y + 'px' }" x-text="edge.label"></span>
                        </template>

                        <template x-for="id in ids" :key="id">
                            <div class="workflow-node" :data-color="types[steps[id].type].color"
                                 :class="{ 'workflow-node-selected': !preview && selected === id }"
                                 :style="{ left: definition.layout[id].x + 'px', top: definition.layout[id].y + 'px' }">
                                <span x-show="definition.entry_step === id" class="workflow-entry">Início</span>
                                <button type="button" x-show="!preview" class="workflow-node-main" @click="select(id)"
                                        :title="label(id) + ' · ' + id" :aria-pressed="selected === id"
                                        :aria-label="label(id) + ' · ' + id">
                                    <span class="workflow-node-icon" aria-hidden="true" x-text="types[steps[id].type].icon"></span>
                                    <span class="min-w-0">
                                        <strong class="block truncate" x-text="label(id)"></strong>
                                        <small class="block truncate" x-text="summary(id)"></small>
                                    </span>
                                </button>
                                <div x-show="preview" class="workflow-node-main">
                                    <span class="workflow-node-icon" aria-hidden="true" x-text="types[steps[id].type].icon"></span>
                                    <span class="min-w-0">
                                        <strong class="block truncate" x-text="label(id)"></strong>
                                        <small class="block truncate" x-text="summary(id)"></small>
                                    </span>
                                </div>
                                <button type="button" x-show="!preview" class="workflow-drag" title="Arraste ou use as setas do teclado"
                                        :aria-label="'Mover ' + label(id) + ' · ' + id" @pointerdown="startDrag($event, id)"
                                        @pointermove="moveDrag($event)" @lostpointercapture="drag = null" @keydown="nudge($event, id)">⠿</button>
                            </div>
                        </template>
                    </div>
                </div>
            </div>
            <div class="workflow-footer">
                <span x-text="ids.length + (ids.length === 1 ? ' etapa' : ' etapas')"></span>
                <span x-text="edges.length + (edges.length === 1 ? ' conexão' : ' conexões')"></span>
                <span x-show="!preview" class="ml-auto">Arraste pelo ícone ⠿ para mover</span>
            </div>
        </div>

        <aside x-show="!preview" class="workflow-inspector" aria-label="Configuração da etapa">
            <template x-for="id in [selected]" :key="id">
                <div class="space-y-4" x-data="{ step: steps[id] }">
                    @include('livewire.platform.partials.workflow-step')
                </div>
            </template>
        </aside>
    </div>

    <details x-show="!preview" class="mt-3">
        <summary class="cursor-pointer text-sm text-gray-300">Modelos de fluxo</summary>
        <div class="mt-2 flex flex-wrap gap-2">
            @foreach (['handoff' => 'Triagem + atendimento humano', 'espera' => 'Espera 24h', 'aprovacao' => 'Aprovação humana', 'tool_externa' => 'Consulta externa'] as $preset => $label)
                <button type="button" class="ui-btn ui-btn-sm ui-btn-secondary"
                        @click="!dirty ? $wire.applyPreset(@js($preset)) : window.appConfirm({ message: 'Substituir as alterações pendentes pelo modelo?', confirmLabel: 'Substituir', tone: 'warning' }).then((ok) => { if (ok) $wire.applyPreset(@js($preset)); })">{{ $label }}</button>
            @endforeach
        </div>
    </details>
</div>

<template id="workflow-value-fields">
    <div class="space-y-2">
        <select aria-label="Tipo do valor" :value="type" @change="change($event.target.value)"
                class="ui-control ui-control-sm">
            <option value="string" :selected="type === 'string'">Texto</option>
            <option value="number" :selected="type === 'number'">Número</option>
            <option value="boolean" :selected="type === 'boolean'">Sim ou não</option>
            <option value="null" :selected="type === 'null'">Vazio</option>
            <option value="list" :selected="type === 'list'">Lista</option>
            <option value="object" :selected="type === 'object'">Objeto</option>
        </select>
        <template x-if="type === 'string'">
            <input type="text" aria-label="Valor" x-model="value" class="ui-control ui-control-sm">
        </template>
        <template x-if="type === 'number'">
            <input type="number" step="any" aria-label="Valor" :value="value"
                   @change="value = $event.target.valueAsNumber || 0" class="ui-control ui-control-sm">
        </template>
        <template x-if="type === 'boolean'">
            <label class="flex items-center gap-2 text-xs text-gray-300">
                <input type="checkbox" x-model="value"> Sim
            </label>
        </template>
        <template x-if="type === 'list' || type === 'object'">
            <div class="space-y-2 border-l border-gray-700 pl-2">
                <template x-for="key in Object.keys(value)" :key="key">
                    <div class="space-y-1">
                        <div class="flex items-center gap-1">
                            <input x-show="type === 'object'" type="text" aria-label="Nome do campo" :value="key"
                                   class="ui-control ui-control-sm" @change="renameKey(value, key, $event.target)">
                            <span x-show="type === 'list'" class="grow text-xs text-gray-400" x-text="'Item ' + (Number(key) + 1)"></span>
                            <button type="button" class="workflow-tool" aria-label="Remover valor" @click="removeItem(key)">×</button>
                        </div>
                        <div x-data="child(key)" x-html="valueFields"></div>
                    </div>
                </template>
                <button type="button" class="workflow-tool" @click="type === 'list' ? addItem() : addProperty()"
                        x-text="type === 'list' ? '+ Item' : '+ Campo'"></button>
            </div>
        </template>
    </div>
</template>
