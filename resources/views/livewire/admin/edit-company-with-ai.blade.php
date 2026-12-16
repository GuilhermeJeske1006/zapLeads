<section id="editar-com-ia" class="ui-card scroll-mt-6 space-y-4" aria-labelledby="company-ai-heading">
    <h2 id="company-ai-heading" class="text-lg font-semibold text-white">Editar empresa, fluxos e agentes com IA</h2>
    <p class="ui-hint">Altere dados da empresa, fluxos e agentes que já existem, num pedido só. Para criar ou excluir, use as abas.</p>

    <x-studio-ai-briefing id="company-ai-briefing"
        label="O que deseja alterar?"
        placeholder="Mude a cidade para Curitiba, deixe o agente Alex mais informal e faça o fluxo de triagem esperar 30 minutos antes de avisar a equipe."
        model="aiEditBriefing"
        audio-model="aiEditAudio"
        :actions="['generatePreview' => 'Gerar prévia']" />

    @if ($feedback !== '')
        <p class="ui-hint" role="status">{{ $feedback }}</p>
    @endif

    @if ($pending !== [])
        <div class="flex flex-wrap items-center gap-2" role="status">
            <p class="ui-hint">Gerando: {{ $pending[0]['titulo'] }} (faltam {{ count($pending) }}).</p>
            <button type="button" wire:click="generateNext" wire:loading.attr="disabled" class="ui-btn ui-btn-sm ui-btn-secondary">Continuar</button>
        </div>
    @endif

    @if ($notes !== [])
        <ul class="ui-alert-warning space-y-1" role="status">
            @foreach ($notes as $note)
                <li>{{ $note }}</li>
            @endforeach
        </ul>
    @endif

    @if ($changes !== [] || $drafts !== [])
        @php
            $blocks = $changes === [] ? [] : [['titulo' => 'Empresa', 'aviso' => '', 'linhas' => collect($changes)->map(fn ($value, $field) => [
                'rotulo' => $labels[$field], 'antes' => $original[$field] ?? 'Sem valor', 'depois' => $value ?? 'Sem valor',
            ])->values()->all()]];
        @endphp
        <div class="space-y-3" aria-live="polite">
            <h3 class="text-base font-semibold text-white">Revise as alterações propostas</h3>
            @foreach ([...$blocks, ...$drafts] as $block)
                <div>
                    <h4 class="text-sm font-semibold text-violet-200">{{ $block['titulo'] }}</h4>
                    @if ($block['aviso'] !== '')
                        <p class="ui-hint">{{ $block['aviso'] }}</p>
                    @endif
                    <dl class="divide-y divide-gray-800">
                        @foreach ($block['linhas'] as $line)
                            <div class="grid gap-2 py-3 sm:grid-cols-3">
                                <dt class="break-words text-sm font-semibold text-white">{{ $line['rotulo'] }}</dt>
                                <dd class="whitespace-pre-wrap break-words text-sm"><span class="block text-xs text-gray-400">Atual</span>{{ $line['antes'] }}</dd>
                                <dd class="whitespace-pre-wrap break-words text-sm"><span class="block text-xs text-gray-400">Proposto</span>{{ $line['depois'] }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </div>
            @endforeach
            @if ($pending === [])
                <div class="flex flex-wrap gap-2">
                    <button type="button" wire:click="applyPreview" wire:loading.attr="disabled" class="ui-btn ui-btn-primary">{{ $drafts === [] ? 'Aplicar alterações' : 'Aplicar (fluxos e agentes em rascunho)' }}</button>
                    @if ($drafts !== [])
                        <button type="button" wire:click="applyAndPublish" wire:loading.attr="disabled" class="ui-btn ui-btn-secondary">Aplicar e publicar</button>
                    @endif
                    <button type="button" wire:click="discardPreview" wire:loading.attr="disabled" class="ui-btn ui-btn-ghost">Descartar prévia</button>
                </div>
            @endif
        </div>
    @endif
</section>
