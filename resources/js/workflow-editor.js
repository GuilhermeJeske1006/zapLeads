const NODE_WIDTH = 188;
const NODE_HEIGHT = 82;
const GAP_X = 106;
const GAP_Y = 52;
const MARGIN = 32;
const MAX_POSITION = 50000;

const types = {
    ai_decision: { label: 'Decisão por IA', icon: 'AI', color: 'violet', defaults: { prompt: '', routes: { sim: '' }, fallback_step: '', save_to: '' } },
    condition: { label: 'Condição', icon: '◇', color: 'sky', defaults: { field: 'message', op: 'contains', value: '', then: '', else: '' } },
    action: { label: 'Ação', icon: '⚡', color: 'amber', defaults: { action: 'log_note', params: { note: '' }, next: '' } },
    tool: { label: 'Ferramenta', icon: '↗', color: 'sky', defaults: { tool: '', input_map: {}, static_input: {}, save_to: 'tool_result', next: '', on_error: '' } },
    wait: { label: 'Espera', icon: '◷', color: 'amber', defaults: { minutes: 60, next: '' } },
    approval: { label: 'Aprovação', icon: '✓', color: 'violet', defaults: { prompt: 'Aprovação necessária', next: '' } },
    handoff: { label: 'Atendimento humano', icon: '⇥', color: 'amber', defaults: { motivo: '', mensagem: '' } },
    end: { label: 'Fim', icon: '■', color: 'green', defaults: {} },
};

const actions = {
    set_state: 'Gravar dados no fluxo',
    set_lead_status: 'Alterar situação do lead',
    set_custom_field: 'Preencher campo personalizado',
    log_note: 'Registrar nota',
    notify_team: 'Notificar a equipe',
};

const defaultParams = {
    set_state: {},
    set_lead_status: { status: '' },
    set_custom_field: { entity_type: 'lead', key: '', value: '' },
    log_note: { note: '' },
    notify_team: { message: '' },
};

const targetFields = {
    then: 'Se verdadeiro', else: 'Se falso', fallback_step: 'Alternativa', next: 'Próxima etapa', on_error: 'Se ocorrer erro',
};

export function workflowEditor(initialJson, agents, fromPreset, wire) {
    const definition = JSON.parse(initialJson);

    return {
        definition,
        agents,
        types,
        actions,
        selected: definition.entry_step,
        newType: 'ai_decision',
        connecting: null,
        drag: null,
        preview: false,
        zoom: 1,
        saved: '',
        saving: false,
        error: '',

        init() {
            for (const step of Object.values(this.steps)) {
                for (const field of ['routes', 'params', 'input_map', 'static_input']) {
                    if (step[field]) step[field] = { ...step[field] };
                }
            }
            this.definition.layout = { ...this.autoLayout(), ...this.definition.layout };
            if (!fromPreset) this.saved = JSON.stringify(this.definition);
        },

        get steps() { return this.definition.steps; },
        get ids() { return Object.keys(this.steps); },
        get step() { return this.steps[this.selected]; },
        get dirty() { return this.saved !== JSON.stringify(this.definition); },

        outputs(step) {
            if (step.type === 'ai_decision') {
                return [
                    ...Object.keys(step.routes ?? {}).map(key => ({ key, label: key, route: true })),
                    { key: 'fallback_step', label: targetFields.fallback_step },
                ];
            }
            const fields = step.type === 'condition' ? ['then', 'else']
                : step.type === 'tool' ? ['next', 'on_error']
                : ['action', 'wait', 'approval'].includes(step.type) ? ['next'] : [];
            return fields.map(key => ({ key, label: targetFields[key], optional: key === 'on_error' }));
        },

        target(step, output) {
            return output.route ? step.routes?.[output.key] : step[output.key];
        },

        setTarget(step, output, target) {
            if (output.route) {
                step.routes[output.key] = target;
            } else {
                step[output.key] = target;
            }
        },

        autoLayout() {
            const columns = Object.create(null);
            const queue = [this.definition.entry_step];
            const seen = new Set(queue);
            for (let index = 0; index < queue.length; index++) {
                const id = queue[index];
                if (!Object.hasOwn(this.steps, id)) continue;
                columns[id] ??= 0;
                for (const output of this.outputs(this.steps[id])) {
                    const target = this.target(this.steps[id], output);
                    if (!target || seen.has(target)) continue;
                    seen.add(target);
                    columns[target] = columns[id] + 1;
                    queue.push(target);
                }
            }

            // Push shared destinations after all their predecessors when the reachable graph is acyclic.
            const incoming = Object.fromEntries(queue.map(id => [id, 0]));
            const outgoing = Object.fromEntries(queue.map(id => [id, this.outputs(this.steps[id])
                .map(output => this.target(this.steps[id], output)).filter(target => seen.has(target))]));
            for (const targets of Object.values(outgoing)) {
                for (const target of targets) incoming[target]++;
            }
            const ready = queue.filter(id => incoming[id] === 0);
            const depths = { ...columns };
            for (let index = 0; index < ready.length; index++) {
                const id = ready[index];
                for (const target of outgoing[id]) {
                    depths[target] = Math.max(depths[target], depths[id] + 1);
                    if (--incoming[target] === 0) ready.push(target);
                }
            }
            const positions = ready.length === queue.length ? depths : columns;
            const rows = {};
            const ordered = [...queue, ...this.ids.filter(id => !seen.has(id))]
                .sort((a, b) => Number(this.steps[a].type === 'end') - Number(this.steps[b].type === 'end'));
            return Object.fromEntries(ordered.map(id => {
                const column = positions[id] ?? 0;
                const row = rows[column] ?? 0;
                rows[column] = row + 1;
                return [id, { x: MARGIN + column * (NODE_WIDTH + GAP_X), y: 54 + row * (NODE_HEIGHT + GAP_Y) }];
            }));
        },

        organize() {
            this.definition.layout = this.autoLayout();
            this.fit();
        },

        get size() {
            const positions = Object.values(this.definition.layout);
            return {
                width: Math.max(490, ...positions.map(p => p.x + NODE_WIDTH + MARGIN)),
                height: Math.max(340, ...positions.map(p => p.y + NODE_HEIGHT + MARGIN)),
            };
        },

        setZoom(value) {
            this.zoom = Math.min(1.5, Math.max(0.25, Math.round(value * 100) / 100));
        },

        fit() {
            this.setZoom(Math.min(1, this.$refs.viewport.clientWidth / this.size.width));
            this.$refs.viewport.scrollTo(0, 0);
        },

        label(id) {
            const step = this.steps[id];
            return (step.type === 'ai_decision' && this.agents.find(agent => agent.id === Number(step.agent_id))?.nome)
                || this.types[step.type].label;
        },

        summary(id) {
            const step = this.steps[id];
            if (this.definition.entry_step === id) return 'Etapa inicial';
            if (step.type === 'condition') return step.field;
            if (step.type === 'action') return this.actions[step.action];
            if (step.type === 'tool') return step.tool || 'Escolher ferramenta';
            if (step.type === 'ai_decision') return step.prompt || 'Definir instrução';
            if (step.type === 'wait') return step.minutes + ' min';
            return id;
        },

        get edges() {
            return this.ids.flatMap(id => {
                const source = this.definition.layout[id];
                const outputs = this.outputs(this.steps[id]);
                return outputs.flatMap((output, index) => {
                    const targetId = this.target(this.steps[id], output);
                    if (!Object.hasOwn(this.definition.layout, targetId)) return [];
                    const target = this.definition.layout[targetId];
                    const x1 = source.x + NODE_WIDTH;
                    const y1 = source.y + NODE_HEIGHT * (index + 1) / (outputs.length + 1);
                    const x2 = target.x - 7;
                    const y2 = target.y + NODE_HEIGHT / 2;
                    const curve = x2 > x1 ? Math.max(34, (x2 - x1) / 2) : Math.max(68, (x1 - x2) / 4);
                    const obstacles = Object.entries(this.definition.layout).filter(([nodeId, node]) =>
                        nodeId !== id && nodeId !== targetId && node.x < x2 && node.x + NODE_WIDTH > x1
                        && node.y <= Math.max(y1, y2) && node.y + NODE_HEIGHT >= Math.min(y1, y2));
                    let path = `M ${x1} ${y1} C ${x1 + curve} ${y1}, ${x2 - curve} ${y2}, ${x2} ${y2}`;
                    if (obstacles.length && x2 - x1 > GAP_X) {
                        const lane = Math.max(y1, y2, ...obstacles.map(([, node]) => node.y + NODE_HEIGHT)) + 18;
                        path = `M ${x1} ${y1} Q ${x1 + 24} ${y1} ${x1 + 28} ${lane - 8}
                            Q ${x1 + 28} ${lane} ${x1 + 38} ${lane} H ${x2 - 38}
                            Q ${x2 - 28} ${lane} ${x2 - 28} ${lane - 8} Q ${x2 - 24} ${y2} ${x2} ${y2}`;
                    }
                    return [{
                        id: JSON.stringify([id, output.key, !!output.route]),
                        source: id,
                        target: targetId,
                        label: outputs.length > 1 ? output.label : '',
                        path,
                        x: x1 + 11,
                        y: y1 - 7,
                    }];
                });
            });
        },

        uniqueKey(object, prefix) {
            let index = 1;
            while (Object.hasOwn(object, prefix + '_' + index)) index++;
            return prefix + '_' + index;
        },

        add() {
            const id = this.uniqueKey(this.steps, this.newType);
            this.steps[id] = { type: this.newType, ...structuredClone(types[this.newType].defaults) };
            this.definition.layout[id] = {
                x: MARGIN + this.$refs.viewport.scrollLeft / this.zoom,
                y: Math.min(MAX_POSITION, Math.max(...Object.values(this.definition.layout).map(p => p.y)) + NODE_HEIGHT + GAP_Y),
            };
            this.select(id);
            this.$nextTick(() => this.$refs.viewport.scrollTo({
                left: Math.max(0, this.definition.layout[id].x * this.zoom - MARGIN),
                top: Math.max(0, this.definition.layout[id].y * this.zoom - MARGIN),
            }));
        },

        select(id) {
            if (this.connecting) {
                this.setTarget(this.steps[this.connecting.id], this.connecting.output, id);
                this.selected = this.connecting.id;
                this.connecting = null;
            } else {
                this.selected = id;
            }
        },

        remove() {
            if (this.ids.length === 1) return;
            const id = this.selected;
            for (const step of Object.values(this.steps)) {
                for (const output of this.outputs(step)) {
                    if (this.target(step, output) === id) this.setTarget(step, output, '');
                }
            }
            delete this.steps[id];
            delete this.definition.layout[id];
            if (this.definition.entry_step === id) this.definition.entry_step = this.ids[0];
            this.selected = this.definition.entry_step;
            this.connecting = null;
        },

        renameKey(map, key, input) {
            const name = input.value.trim();
            if (name === key) return;
            if (!name || Object.hasOwn(map, name) || name === '__proto__') {
                input.value = key;
                return;
            }
            const value = map[key];
            delete map[key];
            map[name] = value;
        },

        changeAction(event) {
            this.step.action = event.target.value;
            this.step.params = structuredClone(defaultParams[this.step.action]);
        },

        startDrag(event, id) {
            if (event.button !== 0 || this.connecting) return;
            event.preventDefault();
            event.currentTarget.focus();
            event.currentTarget.setPointerCapture(event.pointerId);
            this.selected = id;
            const { x, y } = this.definition.layout[id];
            this.drag = { id, x, y, clientX: event.clientX, clientY: event.clientY, pointerId: event.pointerId };
        },

        moveDrag(event) {
            if (this.drag?.pointerId !== event.pointerId) return;
            const { id, x, y, clientX, clientY } = this.drag;
            this.move(id, x + (event.clientX - clientX) / this.zoom, y + (event.clientY - clientY) / this.zoom);
        },

        nudge(event, id) {
            const offsets = { ArrowLeft: [-16, 0], ArrowRight: [16, 0], ArrowUp: [0, -16], ArrowDown: [0, 16] };
            if (!Object.hasOwn(offsets, event.key)) return;
            event.preventDefault();
            const [dx, dy] = offsets[event.key];
            const { x, y } = this.definition.layout[id];
            this.move(id, x + dx, y + dy);
        },

        move(id, x, y) {
            this.definition.layout[id] = {
                x: Math.max(0, Math.min(MAX_POSITION, Math.round(x))),
                y: Math.max(0, Math.min(MAX_POSITION, Math.round(y))),
            };
        },

        async save() {
            this.error = '';
            for (const [id, step] of Object.entries(this.steps)) {
                if (step.type === 'ai_decision' && Object.keys(step.routes).length === 0) {
                    this.error = `Adicione uma saída em “${this.label(id)}” (${id}).`;
                    this.selected = id;
                    return;
                }
                const missing = this.outputs(step).find(output => !output.optional && !this.target(step, output));
                if (missing) {
                    this.error = `Conecte a saída “${missing.label}” em “${this.label(id)}” (${id}).`;
                    this.selected = id;
                    return;
                }
            }
            const payload = JSON.stringify(this.definition);
            this.saving = true;
            try {
                await wire.$set('definicaoJson', payload, false);
                if (await wire.saveDraft()) this.saved = payload;
            } catch {
                this.error = 'Falha ao salvar. Tente novamente.';
            } finally {
                this.saving = false;
            }
        },
    };
}

export function workflowValue(read, write) {
    return {
        get type() {
            const value = this.value;
            return value == null ? 'null' : Array.isArray(value) ? 'list' : typeof value;
        },
        get valueFields() { return document.getElementById('workflow-value-fields').innerHTML; },
        get value() { return read(); },
        set value(value) { write(value); },
        change(type) {
            this.value = { string: '', number: 0, boolean: false, null: null, list: [], object: {} }[type];
        },
        addItem() {
            this.value = [...this.value, ''];
        },
        addProperty() {
            const object = this.value;
            let index = 1;
            while (Object.hasOwn(object, 'campo_' + index)) index++;
            this.value = { ...object, ['campo_' + index]: '' };
        },
        removeItem(key) {
            if (this.type === 'list') {
                this.value = this.value.filter((_, index) => index !== Number(key));
            } else {
                this.value = Object.fromEntries(Object.entries(this.value).filter(([name]) => name !== key));
            }
        },
        child(key) {
            return workflowValue(
                () => this.value[key],
                value => { this.value[key] = value; },
            );
        },
    };
}
