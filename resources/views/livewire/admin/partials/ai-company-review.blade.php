@php
    $profileLabels = [
        'endereco' => 'Endereço',
        'nome_vendedor' => 'Nome do vendedor',
        'tipo_cliente_alvo' => 'Cliente-alvo',
        'oferta_principal' => 'Oferta principal',
        'problema_que_resolve' => 'Problema que resolve',
        'diferencial' => 'Diferenciais',
        'oferta_de_entrada' => 'Oferta de entrada',
        'segmentos_excluidos' => 'Segmentos excluídos',
        'ai_persona' => 'Persona do atendimento',
    ];
    $contextLabels = [
        'modulos' => 'Capacidades da oferta',
        'decisor_alvo' => 'Decisor-alvo',
        'regiao_atendimento' => 'Região de atendimento',
        'condicoes_comerciais' => 'Condições comerciais',
        'perguntas_frequentes' => 'Perguntas frequentes',
        'limites_oferta' => 'Limites da oferta',
        'abordagem_preferida' => 'Abordagem preferida',
    ];
@endphp

<details open class="rounded-lg border border-gray-800 p-3 space-y-3">
    <summary class="cursor-pointer text-sm font-semibold text-white">Empresa e prospecção</summary>
    <label class="block space-y-1">
        <span class="ui-label">Descrição da empresa</span>
        <textarea class="ui-control" rows="3" maxlength="1000" wire:model="aiPlanPreview.descricao_empresa"></textarea>
    </label>
    <div class="grid gap-3 md:grid-cols-2">
        @foreach ($profileLabels as $field => $label)
            <label class="block space-y-1">
                <span class="ui-label">{{ $label }}</span>
                <textarea class="ui-control" rows="2" maxlength="{{ \App\Services\Admin\BriefingCompanyProfile::TEXT_LIMITS[$field] }}"
                    wire:model="aiPlanPreview.company_profile.{{ $field }}"></textarea>
            </label>
        @endforeach
    </div>
    <label class="block space-y-1">
        <span class="ui-label">Provas sociais e referências</span>
        <textarea class="ui-control" rows="3" maxlength="3000" wire:model="aiPlanPreview.company_profile.provas_sociais"
            placeholder="Uma referência confirmada por linha"></textarea>
    </label>
    <details class="space-y-3">
        <summary class="cursor-pointer text-sm font-semibold text-gray-200">Contexto comercial e abordagens por segmento</summary>
        <div class="grid gap-3 md:grid-cols-2">
            @foreach ($contextLabels as $field => $label)
                <label class="block space-y-1">
                    <span class="ui-label">{{ $label }}</span>
                    <textarea class="ui-control" rows="2" maxlength="{{ \App\Services\Prospecting\CommercialContext::FIELDS[$field] }}"
                        wire:model="aiPlanPreview.company_profile.contexto_comercial.{{ $field }}"></textarea>
                </label>
            @endforeach
        </div>
        @foreach ($aiPlanPreview['company_profile']['abordagens_segmento'] ?? [] as $index => $row)
            <div wire:key="company-approach-{{ $index }}" class="grid gap-2 rounded-lg border border-gray-800 p-2 md:grid-cols-3">
                @foreach (['segmentos' => ['Segmentos', 200], 'foco' => ['Foco', 500], 'exemplos' => ['Exemplos', 800]] as $field => [$label, $limit])
                    <label class="block space-y-1">
                        <span class="ui-label">{{ $label }}</span>
                        <textarea class="ui-control" rows="2" maxlength="{{ $limit }}"
                            wire:model="aiPlanPreview.company_profile.abordagens_segmento.{{ $index }}.{{ $field }}"></textarea>
                    </label>
                @endforeach
                <button type="button" wire:click="removeCompanyApproach({{ $index }})" class="ui-btn ui-btn-sm ui-btn-secondary justify-self-start">Remover abordagem</button>
            </div>
        @endforeach
        @if (count($aiPlanPreview['company_profile']['abordagens_segmento'] ?? []) < \App\Services\Prospecting\ApproachProfile::MAX_OVERRIDES)
            <button type="button" wire:click="addCompanyApproach" class="ui-btn ui-btn-sm ui-btn-secondary">Adicionar abordagem</button>
        @endif
    </details>
    <details class="space-y-3">
        <summary class="cursor-pointer text-sm font-semibold text-gray-200">Regras da agenda</summary>
        <div class="grid gap-3 sm:grid-cols-3">
            @foreach (['agenda_inicio' => 'Início', 'agenda_fim' => 'Fim'] as $field => $label)
                <label class="ui-label">{{ $label }}
                    <input type="time" class="ui-control" wire:model="aiPlanPreview.company_profile.agenda.{{ $field }}">
                </label>
            @endforeach
            @foreach ([
                'agenda_duracao' => ['Duração (minutos)', 10, 240],
                'agenda_antecedencia_horas' => ['Antecedência (horas)', 0, 168],
                'agenda_horizonte_dias' => ['Horizonte (dias)', 1, 60],
            ] as $field => [$label, $min, $max])
                <label class="ui-label">{{ $label }}
                    <input type="number" class="ui-control" min="{{ $min }}" max="{{ $max }}" wire:model="aiPlanPreview.company_profile.agenda.{{ $field }}">
                </label>
            @endforeach
        </div>
        <fieldset class="flex flex-wrap gap-3">
            <legend class="ui-label mb-2">Dias de atendimento</legend>
            @foreach (['Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom'] as $index => $day)
                <label class="flex items-center gap-1 text-sm text-gray-200">
                    <input type="checkbox" value="{{ $index + 1 }}" wire:model="aiPlanPreview.company_profile.agenda.agenda_dias">
                    {{ $day }}
                </label>
            @endforeach
        </fieldset>
    </details>
    <fieldset class="flex flex-wrap gap-3">
        <legend class="ui-label mb-2">Módulos do painel</legend>
        @foreach (\App\Livewire\Admin\CreateTenantWizard::MODULE_LABELS as $key => $module)
            <label class="flex items-center gap-1 text-sm text-gray-200">
                <input type="checkbox" value="{{ $key }}" @if ($key === 'dashboard') checked disabled @else wire:model="aiPlanPreview.modulos" @endif>
                {{ $module['label'] }}
            </label>
        @endforeach
    </fieldset>
</details>

<details @if ($errors->has('companyLogo') || $errors->has('salesMaterials.*')) open @endif class="rounded-lg border border-gray-800 p-3 space-y-3">
    <summary class="cursor-pointer text-sm font-semibold text-white">Logo e imagens para o bot</summary>
    <label class="block space-y-1">
        <span class="ui-label">Logo da empresa (opcional)</span>
        <input type="file" class="ui-control" accept="image/jpeg,image/png,image/webp" wire:model="companyLogo">
    </label>
    @error('companyLogo') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
    @error('salesMaterials') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
    @foreach ($salesMaterials as $index => $material)
        <div wire:key="company-preview-material-{{ $index }}" class="grid gap-2 rounded-lg border border-gray-800 p-2 md:grid-cols-2">
            <label class="block space-y-1">
                <span class="ui-label">Título da imagem</span>
                <input type="text" class="ui-control" maxlength="80" wire:model="salesMaterials.{{ $index }}.title">
                @error("salesMaterials.$index.title") <span class="ui-error" role="alert">{{ $message }}</span> @enderror
            </label>
            <label class="block space-y-1">
                <span class="ui-label">O que a imagem demonstra</span>
                <input type="text" class="ui-control" maxlength="300" wire:model="salesMaterials.{{ $index }}.description">
                @error("salesMaterials.$index.description") <span class="ui-error" role="alert">{{ $message }}</span> @enderror
            </label>
            <label class="block space-y-1">
                <span class="ui-label">Imagem (PNG ou JPEG, até 2 MB)</span>
                <input type="file" class="ui-control" accept="image/jpeg,image/png" wire:model="salesMaterials.{{ $index }}.file">
                @error("salesMaterials.$index.file") <span class="ui-error" role="alert">{{ $message }}</span> @enderror
            </label>
            <button type="button" wire:click="removeSalesMaterial({{ $index }})" class="ui-btn ui-btn-sm ui-btn-secondary self-end justify-self-start">Remover imagem</button>
        </div>
    @endforeach
    @if (count($salesMaterials) < 8)
        <button type="button" wire:click="addSalesMaterial" class="ui-btn ui-btn-sm ui-btn-secondary">Adicionar imagem</button>
    @endif
</details>
