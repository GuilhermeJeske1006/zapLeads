<section id="editar-com-ia" class="ui-card scroll-mt-6 space-y-4" aria-labelledby="company-ai-heading">
    <h2 id="company-ai-heading" class="text-lg font-semibold text-white">Editar empresa com IA</h2>
    <p class="ui-hint">Altere dados cadastrais, contato, área de atendimento, aparência do painel e perfil comercial.</p>

    <x-studio-ai-briefing id="company-ai-briefing"
        label="O que deseja alterar nesta empresa?"
        placeholder="Mude a cidade para Curitiba e atualize a oferta principal para consultoria de vendas."
        model="aiEditBriefing"
        audio-model="aiEditAudio"
        :actions="['generatePreview' => 'Gerar prévia']" />

    @if ($feedback !== '')
        <p class="ui-hint" role="status">{{ $feedback }}</p>
    @endif

    @if ($changes !== [])
        <div class="space-y-3" aria-live="polite">
            <h3 class="text-base font-semibold text-white">Revise as alterações propostas</h3>
            <dl class="divide-y divide-gray-800">
                @foreach ($changes as $field => $value)
                    <div class="grid gap-2 py-3 sm:grid-cols-3">
                        <dt class="text-sm font-semibold text-white">{{ $labels[$field] }}</dt>
                        <dd class="whitespace-pre-wrap break-words text-sm"><span class="block text-xs text-gray-400">Atual</span>{{ $original[$field] ?? 'Sem valor' }}</dd>
                        <dd class="whitespace-pre-wrap break-words text-sm"><span class="block text-xs text-gray-400">Proposto</span>{{ $value ?? 'Sem valor' }}</dd>
                    </div>
                @endforeach
            </dl>
            <div class="flex flex-wrap gap-2">
                <button type="button" wire:click="applyPreview" wire:loading.attr="disabled" class="ui-btn ui-btn-primary">Aplicar alterações</button>
                <button type="button" wire:click="discardPreview" wire:loading.attr="disabled" class="ui-btn ui-btn-secondary">Descartar prévia</button>
            </div>
        </div>
    @endif
</section>
