@php
    $steps = [
        1 => ['title' => 'Solução', 'desc' => 'Template ou personalizada'],
        2 => ['title' => 'Empresa', 'desc' => 'Dados, marca e módulos'],
        3 => ['title' => 'Proprietário', 'desc' => 'Conta de acesso'],
        4 => ['title' => 'Automação & Revisão', 'desc' => 'Franquias e confirmar'],
    ];
@endphp

<div class="max-w-5xl mx-auto space-y-6">
    {{-- Header --}}
    <div class="p-4 rounded-xl border border-violet-500/30 bg-violet-500/10 flex flex-wrap items-center justify-between gap-3">
        <div class="min-w-0">
            <p class="text-xs font-semibold uppercase tracking-wider text-violet-300">
                Assistente de Criação de Empresa (Superadmin)
            </p>
            <p class="text-sm text-gray-200 mt-0.5">
                Crie uma nova empresa completa — conta do proprietário, módulos, agente IA, fluxo, base de conhecimento e franquias em um único fluxo.
            </p>
        </div>
        <a href="{{ route('admin.operations.index') }}" class="ui-btn ui-btn-sm ui-btn-secondary shrink-0">
            ← Operações &amp; Empresas
        </a>
    </div>

    @if ($createdSummary !== null)
        {{-- Success & Next Steps Screen --}}
        <section class="ui-card space-y-6 border-emerald-500/30" role="status" aria-live="polite">
            <div class="flex flex-wrap items-start justify-between gap-4 border-b border-gray-800 pb-5">
                <div class="space-y-1">
                    <span class="ui-badge ui-badge-green">Empresa criada e pronta para operar</span>
                    <h2 class="text-xl font-bold text-white mt-2">
                        {{ $createdSummary['empresa_nome'] }}
                        <span class="text-sm font-normal text-gray-400">(#{{ $createdSummary['empresa_id'] }})</span>
                    </h2>
                    <p class="text-xs text-gray-400">
                        Slug: <code class="text-gray-300">{{ $createdSummary['empresa_slug'] }}</code>
                        · Região: {{ $createdSummary['country'] }} ({{ $createdSummary['currency'] }})
                        · Marca: {{ $createdSummary['brand_nome'] }}
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <a href="{{ route('admin.tenants.studio', ['empresa' => $createdSummary['empresa_id'], 'tab' => 'agentes']) }}"
                       class="ui-btn ui-btn-sm ui-btn-primary">
                        Abrir Estúdio da Empresa →
                    </a>
                    <button type="button" wire:click="startAnother" class="ui-btn ui-btn-sm ui-btn-secondary">
                        + Criar Outra Empresa
                    </button>
                </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                {{-- Owner credentials card --}}
                <div class="p-4 rounded-xl border border-gray-800 bg-gray-950/60 space-y-3"
                     x-data="{ copied: false }">
                    <div class="flex items-center justify-between gap-2">
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-300">
                            Acesso do Proprietário
                        </h3>
                        <span class="ui-badge {{ $createdSummary['owner_created'] ? 'ui-badge-violet' : 'ui-badge-blue' }}">
                            {{ $createdSummary['owner_created'] ? 'Nova conta criada' : 'Usuário existente vinculado' }}
                        </span>
                    </div>

                    <dl class="space-y-1.5 text-sm">
                        <div class="flex justify-between gap-2">
                            <dt class="text-gray-400">Nome:</dt>
                            <dd class="text-white font-medium text-right">{{ $createdSummary['owner_name'] }}</dd>
                        </div>
                        <div class="flex justify-between gap-2">
                            <dt class="text-gray-400">E-mail:</dt>
                            <dd class="text-white font-mono text-xs text-right">{{ $createdSummary['owner_email'] }}</dd>
                        </div>
                        @if ($createdSummary['owner_created'] && !empty($createdSummary['owner_password']))
                            <div class="flex justify-between gap-2">
                                <dt class="text-gray-400">Senha inicial:</dt>
                                <dd class="text-emerald-300 font-mono text-xs font-semibold text-right">{{ $createdSummary['owner_password'] }}</dd>
                            </div>
                        @endif
                        <div class="flex justify-between gap-2">
                            <dt class="text-gray-400">Link de login:</dt>
                            <dd class="text-gray-300 font-mono text-xs text-right">{{ route('login') }}</dd>
                        </div>
                    </dl>

                    @if ($createdSummary['owner_created'] && !empty($createdSummary['owner_password']))
                        <div class="pt-2 border-t border-gray-800 flex flex-wrap items-center justify-between gap-2">
                            <p class="text-[11px] text-amber-300">
                                Copie a senha agora — ela não será exibida novamente.
                            </p>
                            <button type="button"
                                    x-on:click="navigator.clipboard?.writeText(@js("Acesso " . $createdSummary['empresa_nome'] . "\nLogin: " . route('login') . "\nE-mail: " . $createdSummary['owner_email'] . "\nSenha: " . $createdSummary['owner_password'])); copied = true; setTimeout(() => copied = false, 2500)"
                                    class="ui-btn ui-btn-sm ui-btn-secondary">
                                <span x-show="!copied">Copiar credenciais</span>
                                <span x-show="copied" x-cloak class="text-emerald-300">Copiado!</span>
                            </button>
                        </div>
                    @else
                        <p class="text-xs text-gray-400 pt-2 border-t border-gray-800">
                            O proprietário já pode entrar normalmente com o e-mail e a senha atuais, direto no painel da empresa.
                        </p>
                    @endif
                </div>

                {{-- Provisioned resources card --}}
                <div class="p-4 rounded-xl border border-gray-800 bg-gray-950/60 space-y-3">
                    <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-300">
                        Recursos Provisionados
                    </h3>
                    <ul class="space-y-2 text-xs text-gray-300">
                        <li class="flex items-center justify-between gap-2">
                            <span class="text-gray-400">Motor de Agentes IA:</span>
                            <span class="ui-badge {{ $createdSummary['agent_engine_ativo'] ? 'ui-badge-green' : 'ui-badge-neutral' }}">
                                {{ $createdSummary['agent_engine_ativo'] ? 'Ativado' : 'Desativado (bot padrão)' }}
                            </span>
                        </li>
                        <li class="flex items-center justify-between gap-2">
                            <span class="text-gray-400">Agente IA inicial:</span>
                            <span class="text-white font-medium">{{ $createdSummary['agent_nome'] ?? 'Nenhum (criar no estúdio)' }}</span>
                        </li>
                        <li class="flex items-center justify-between gap-2">
                            <span class="text-gray-400">Fluxo (Workflow):</span>
                            <span class="text-white font-medium">{{ $createdSummary['workflow_nome'] ?? 'Nenhum' }}</span>
                        </li>
                        <li class="flex items-center justify-between gap-2">
                            <span class="text-gray-400">Base de Conhecimento:</span>
                            <span class="text-white font-medium">{{ $createdSummary['knowledge_base_nome'] ?? 'Não criada' }}</span>
                        </li>
                        <li class="flex items-center justify-between gap-2">
                            <span class="text-gray-400">Campos personalizados:</span>
                            <span class="text-white font-medium">{{ $createdSummary['custom_fields_count'] }} campo(s)</span>
                        </li>
                        <li class="flex items-center justify-between gap-2">
                            <span class="text-gray-400">Franquias &amp; implantação:</span>
                            <span class="text-white font-medium">{{ $createdSummary['has_quota'] ? 'Configuradas' : 'Sem limites (padrão)' }}</span>
                        </li>
                    </ul>
                    <div class="pt-2 border-t border-gray-800 flex flex-wrap gap-1.5">
                        @foreach ($createdSummary['modulos'] as $mod)
                            <span class="ui-badge ui-badge-neutral">{{ $moduleLabels[$mod]['label'] ?? $mod }}</span>
                        @endforeach
                    </div>
                </div>
            </div>

            {{-- Next steps checklist --}}
            <div class="space-y-3">
                <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">
                    Próximos passos recomendados
                </h3>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                    <a href="{{ route('admin.tenants.studio', ['empresa' => $createdSummary['empresa_id'], 'tab' => 'agentes']) }}"
                       class="p-3.5 rounded-xl border border-gray-800 bg-gray-950/40 hover:border-violet-500/40 hover:bg-violet-500/5 transition-colors space-y-1">
                        <p class="text-sm font-semibold text-white">1. Agentes IA →</p>
                        <p class="text-xs text-gray-400">Ajuste instruções, personalidade e teste no simulador.</p>
                    </a>
                    <a href="{{ route('admin.tenants.studio', ['empresa' => $createdSummary['empresa_id'], 'tab' => 'conhecimento']) }}"
                       class="p-3.5 rounded-xl border border-gray-800 bg-gray-950/40 hover:border-violet-500/40 hover:bg-violet-500/5 transition-colors space-y-1">
                        <p class="text-sm font-semibold text-white">2. Conhecimento →</p>
                        <p class="text-xs text-gray-400">Envie FAQ, políticas e documentos da empresa.</p>
                    </a>
                    <a href="{{ route('admin.tenants.studio', ['empresa' => $createdSummary['empresa_id'], 'tab' => 'workflows']) }}"
                       class="p-3.5 rounded-xl border border-gray-800 bg-gray-950/40 hover:border-violet-500/40 hover:bg-violet-500/5 transition-colors space-y-1">
                        <p class="text-sm font-semibold text-white">3. Fluxos &amp; Integrações →</p>
                        <p class="text-xs text-gray-400">Personalize automações e ferramentas externas.</p>
                    </a>
                    <a href="{{ route('admin.domains.index') }}"
                       class="p-3.5 rounded-xl border border-gray-800 bg-gray-950/40 hover:border-violet-500/40 hover:bg-violet-500/5 transition-colors space-y-1">
                        <p class="text-sm font-semibold text-white">4. Domínio White Label →</p>
                        <p class="text-xs text-gray-400">Configure subdomínio ou domínio próprio do cliente.</p>
                    </a>
                </div>
            </div>
        </section>
    @else
        {{-- Stepper Navigation --}}
        <nav aria-label="Etapas de criação de empresa" class="grid grid-cols-2 lg:grid-cols-4 gap-2.5">
            @foreach ($steps as $num => $meta)
                @php
                    $isCurrent = $step === $num;
                    $isDone = $step > $num;
                @endphp
                <button type="button"
                        wire:click="goToStep({{ $num }})"
                        @if ($isCurrent) aria-current="step" @endif
                        class="text-left p-3 rounded-xl border transition-colors flex items-start gap-3
                               {{ $isCurrent ? 'border-violet-500/60 bg-violet-500/15 text-white' : ($isDone ? 'border-emerald-500/30 bg-emerald-500/5 text-gray-200 hover:border-emerald-500/50' : 'border-gray-800 bg-gray-900/70 text-gray-400 hover:border-gray-700 hover:text-gray-200') }}">
                    <span class="w-6 h-6 rounded-full flex items-center justify-center text-xs font-bold shrink-0
                                 {{ $isCurrent ? 'bg-violet-500 text-white' : ($isDone ? 'bg-emerald-600 text-white' : 'bg-gray-800 text-gray-400') }}">
                        {{ $isDone ? '✓' : $num }}
                    </span>
                    <span class="min-w-0">
                        <span class="block text-xs font-semibold truncate">{{ $meta['title'] }}</span>
                        <span class="block text-[11px] text-gray-400 truncate">{{ $meta['desc'] }}</span>
                    </span>
                </button>
            @endforeach
        </nav>

        @if ($errors->any())
            <div class="ui-alert ui-alert-error text-xs" role="alert">
                {{ $errors->first() }}
            </div>
        @endif

        {{-- STEP 1: Solution / Template --}}
        @if ($step === 1)
            <section class="ui-card space-y-5">
                <div>
                    <h2 class="text-base font-semibold text-white">1. Escolha o modelo inicial da empresa</h2>
                    <p class="text-xs text-gray-400 mt-1">
                        Templates clonam módulos, agente IA, fluxo e campos iniciais sem vínculo futuro — toda edição posterior pertence apenas a esta empresa.
                    </p>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-3.5">
                    @foreach ($templates as $tpl)
                        @php
                            $cfg = (array) $tpl->config;
                            $tplModules = (array) ($cfg['modulos'] ?? []);
                            $agentName = $cfg['agent']['nome'] ?? null;
                            $wfName = $cfg['workflow']['nome'] ?? null;
                            $fieldsCount = count((array) ($cfg['custom_fields'] ?? []));
                            $selected = $templateSlug === $tpl->slug;
                        @endphp
                        <button type="button"
                                wire:key="wizard-tpl-{{ $tpl->slug }}"
                                wire:click="selectTemplate('{{ $tpl->slug }}')"
                                class="text-left p-4 rounded-xl border transition-all space-y-3
                                       {{ $selected ? 'border-violet-500 bg-violet-500/10 ring-1 ring-violet-500/40' : 'border-gray-800 bg-gray-950/40 hover:border-gray-700' }}">
                            <div class="flex items-start justify-between gap-2">
                                <div>
                                    <p class="text-sm font-semibold text-white">{{ $tpl->nome }}</p>
                                    <p class="text-xs text-gray-400 mt-0.5">{{ $tpl->descricao }}</p>
                                </div>
                                <span class="ui-badge {{ $selected ? 'ui-badge-violet' : 'ui-badge-neutral' }} shrink-0">
                                    {{ $selected ? 'Selecionado' : 'Template' }}
                                </span>
                            </div>

                            <div class="pt-2 border-t border-gray-800/80 space-y-1.5 text-xs">
                                <p class="text-gray-300">
                                    <span class="text-gray-400">Agente IA:</span>
                                    <strong>{{ $agentName ?? 'Sem agente inicial' }}</strong>
                                </p>
                                <p class="text-gray-300">
                                    <span class="text-gray-400">Fluxo:</span>
                                    <strong>{{ $wfName ?? 'Nenhum' }}</strong>
                                    @if ($fieldsCount > 0)
                                        · <span class="text-gray-400">{{ $fieldsCount }} campo(s) personalizado(s)</span>
                                    @endif
                                </p>
                                <div class="flex flex-wrap gap-1 pt-1">
                                    @foreach ($tplModules as $mod)
                                        <span class="px-2 py-0.5 rounded-md bg-gray-800/90 text-[11px] text-gray-300">
                                            {{ $moduleLabels[$mod]['label'] ?? $mod }}
                                        </span>
                                    @endforeach
                                </div>
                            </div>
                        </button>
                    @endforeach

                    {{-- Custom blank option --}}
                    @php $customSelected = $templateSlug === 'custom'; @endphp
                    <button type="button"
                            wire:click="selectTemplate('custom')"
                            class="text-left p-4 rounded-xl border border-dashed transition-all space-y-3 md:col-span-2
                                   {{ $customSelected ? 'border-violet-500 bg-violet-500/10 ring-1 ring-violet-500/40' : 'border-gray-700 bg-gray-950/30 hover:border-gray-600' }}">
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <p class="text-sm font-semibold text-white">Configuração Personalizada (em branco)</p>
                                <p class="text-xs text-gray-400 mt-0.5">
                                    Cria apenas a estrutura da empresa com os módulos escolhidos no próximo passo, sem clonar agente ou fluxo pré-prontos.
                                </p>
                            </div>
                            <span class="ui-badge {{ $customSelected ? 'ui-badge-violet' : 'ui-badge-neutral' }} shrink-0">
                                {{ $customSelected ? 'Selecionado' : 'Personalizada' }}
                            </span>
                        </div>
                    </button>
                </div>

                <div class="flex items-center justify-end pt-3 border-t border-gray-800">
                    <button type="button" wire:click="nextStep" class="ui-btn ui-btn-primary">
                        Continuar para Dados da Empresa →
                    </button>
                </div>
            </section>
        @endif

        {{-- STEP 2: Company profile, brand & modules --}}
        @if ($step === 2)
            <section class="ui-card space-y-5">
                <div>
                    <h2 class="text-base font-semibold text-white">2. Dados da Empresa, Marca e Módulos</h2>
                    <p class="text-xs text-gray-400 mt-1">
                        Defina a identidade operacional da empresa, a marca White Label (opcional) e quais módulos ficarão disponíveis no menu do cliente.
                    </p>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div class="md:col-span-2">
                        <label for="wiz-empresa-nome" class="ui-label">
                            Nome da empresa <span class="ui-required">*</span>
                        </label>
                        <input id="wiz-empresa-nome" type="text" wire:model="empresaNome"
                               placeholder="Ex.: Clínica Saúde Total"
                               class="ui-control"
                               @error('empresaNome') aria-invalid="true" aria-describedby="wiz-empresa-nome-err" @enderror>
                        @error('empresaNome') <p id="wiz-empresa-nome-err" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label for="wiz-whatsapp" class="ui-label">WhatsApp principal (opcional)</label>
                        <input id="wiz-whatsapp" type="text" wire:model="whatsapp"
                               placeholder="Ex.: +5547999990000"
                               class="ui-control"
                               @error('whatsapp') aria-invalid="true" @enderror>
                        @error('whatsapp') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label for="wiz-country" class="ui-label">País / Região</label>
                        <select id="wiz-country" wire:model="country" class="ui-control">
                            <option value="BR">Brasil (BRL · pt_BR · America/Sao_Paulo)</option>
                            <option value="AR">Argentina (ARS · es · America/Argentina/Buenos_Aires)</option>
                        </select>
                    </div>

                    <div>
                        <label for="wiz-cidade" class="ui-label">Cidade (opcional)</label>
                        <input id="wiz-cidade" type="text" wire:model="cidade"
                               placeholder="Ex.: Joinville - SC"
                               class="ui-control">
                    </div>

                    <div>
                        <label for="wiz-brand" class="ui-label">Marca White Label (opcional)</label>
                        <select id="wiz-brand" wire:model="brandId" class="ui-control">
                            <option value="">Marca padrão da plataforma</option>
                            @foreach ($brands as $b)
                                <option value="{{ $b->id }}">{{ $b->nome }} ({{ $b->slug }})</option>
                            @endforeach
                        </select>
                        <p class="ui-hint">Você pode vincular domínios personalizados depois em Marcas e Domínios.</p>
                    </div>

                    <div class="md:col-span-2">
                        <label for="wiz-desc" class="ui-label">Descrição breve do negócio (opcional)</label>
                        <textarea id="wiz-desc" wire:model="descricaoEmpresa" rows="2"
                                  placeholder="Ex.: Clínica odontológica especializada em implantes e estética dental."
                                  class="ui-control"></textarea>
                    </div>
                </div>

                <div class="pt-4 border-t border-gray-800 space-y-3">
                    <div>
                        <h3 class="text-sm font-semibold text-white">Módulos habilitados para esta empresa</h3>
                        <p class="text-xs text-gray-400 mt-0.5">
                            Pré-selecionados conforme o modelo escolhido. O Dashboard permanece sempre ativo como tela inicial.
                        </p>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2.5">
                        @foreach ($moduleLabels as $modKey => $modInfo)
                            @php
                                $isDashboard = $modKey === 'dashboard';
                                $checked = $isDashboard || in_array($modKey, $modulos, true);
                            @endphp
                            <label class="p-3 rounded-xl border flex items-start gap-2.5 cursor-pointer transition-colors
                                          {{ $checked ? 'border-violet-500/40 bg-violet-500/10' : 'border-gray-800 bg-gray-950/40 hover:border-gray-700' }}">
                                <input type="checkbox"
                                       value="{{ $modKey }}"
                                       wire:model="modulos"
                                       @disabled($isDashboard)
                                       @checked($checked)
                                       class="mt-0.5">
                                <span class="min-w-0">
                                    <span class="block text-xs font-semibold text-white">{{ $modInfo['label'] }}</span>
                                    <span class="block text-[11px] text-gray-400">{{ $modInfo['desc'] }}</span>
                                </span>
                            </label>
                        @endforeach
                    </div>
                    @error('modulos') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                </div>

                <div class="flex items-center justify-between pt-3 border-t border-gray-800">
                    <button type="button" wire:click="previousStep" class="ui-btn ui-btn-secondary">
                        ← Voltar
                    </button>
                    <button type="button" wire:click="nextStep" class="ui-btn ui-btn-primary">
                        Continuar para Proprietário →
                    </button>
                </div>
            </section>
        @endif

        {{-- STEP 3: Owner Account --}}
        @if ($step === 3)
            <section class="ui-card space-y-5">
                <div>
                    <h2 class="text-base font-semibold text-white">3. Conta do Proprietário da Empresa</h2>
                    <p class="text-xs text-gray-400 mt-1">
                        Crie um novo usuário agora (pronto para logar direto no painel, sem passar por cobrança/onboarding) ou vincule um usuário já cadastrado que ainda não possua empresa.
                    </p>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <button type="button"
                            wire:click="setOwnerMode('new')"
                            class="text-left p-3.5 rounded-xl border transition-colors
                                   {{ $ownerMode === 'new' ? 'border-violet-500 bg-violet-500/10 text-white' : 'border-gray-800 bg-gray-950/40 text-gray-300 hover:border-gray-700' }}">
                        <p class="text-sm font-semibold">Criar novo usuário proprietário</p>
                        <p class="text-xs text-gray-400 mt-0.5">Recomendado para clientes novos. Gera acesso imediato ao painel.</p>
                    </button>
                    <button type="button"
                            wire:click="setOwnerMode('existing')"
                            class="text-left p-3.5 rounded-xl border transition-colors
                                   {{ $ownerMode === 'existing' ? 'border-violet-500 bg-violet-500/10 text-white' : 'border-gray-800 bg-gray-950/40 text-gray-300 hover:border-gray-700' }}">
                        <p class="text-sm font-semibold">Vincular usuário existente</p>
                        <p class="text-xs text-gray-400 mt-0.5">Escolha uma conta já cadastrada sem empresa principal ({{ $eligibleUsers->count() }} disponível(is)).</p>
                    </button>
                </div>

                @if ($ownerMode === 'new')
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 pt-2">
                        <div>
                            <label for="wiz-owner-name" class="ui-label">
                                Nome completo <span class="ui-required">*</span>
                            </label>
                            <input id="wiz-owner-name" type="text" wire:model="ownerName"
                                   placeholder="Ex.: Dra. Marina Silva"
                                   class="ui-control"
                                   @error('ownerName') aria-invalid="true" @enderror>
                            @error('ownerName') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label for="wiz-owner-email" class="ui-label">
                                E-mail de login <span class="ui-required">*</span>
                            </label>
                            <input id="wiz-owner-email" type="email" wire:model="ownerEmail"
                                   placeholder="marina@clinica.com.br"
                                   class="ui-control"
                                   @error('ownerEmail') aria-invalid="true" @enderror>
                            @error('ownerEmail') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>

                        <div class="md:col-span-2">
                            <label for="wiz-owner-password" class="ui-label">
                                Senha inicial <span class="ui-required">*</span>
                            </label>
                            <div class="flex flex-col sm:flex-row gap-2">
                                <input id="wiz-owner-password" type="text" wire:model="ownerPassword"
                                       placeholder="Mínimo 8 caracteres"
                                       autocomplete="new-password"
                                       class="ui-control font-mono"
                                       @error('ownerPassword') aria-invalid="true" @enderror>
                                <button type="button" wire:click="generatePassword" class="ui-btn ui-btn-secondary shrink-0">
                                    Gerar senha segura
                                </button>
                            </div>
                            <p class="ui-hint">Ao concluir, exibiremos as credenciais uma única vez com botão para copiar e enviar ao cliente.</p>
                            @error('ownerPassword') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                    </div>
                @else
                    <div class="space-y-4 pt-2">
                        @if ($eligibleUsers->isNotEmpty())
                            <div>
                                <label for="wiz-existing-owner-id" class="ui-label">Selecionar usuário disponível</label>
                                <select id="wiz-existing-owner-id" wire:model="existingOwnerId" class="ui-control">
                                    <option value="">— Selecione um usuário ou digite o e-mail abaixo —</option>
                                    @foreach ($eligibleUsers as $u)
                                        <option value="{{ $u->id }}">
                                            {{ $u->name }} ({{ $u->email }}){{ $u->is_master_admin ? ' — Superadmin' : '' }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                        @else
                            <div class="ui-alert ui-alert-info text-xs">
                                Nenhum usuário existente sem empresa disponível no momento. Você pode voltar para <strong>Criar novo usuário proprietário</strong>.
                            </div>
                        @endif

                        <div>
                            <label for="wiz-existing-owner-email" class="ui-label">Ou informe o e-mail do usuário existente</label>
                            <input id="wiz-existing-owner-email" type="email" wire:model="existingOwnerEmail"
                                   placeholder="usuario@empresa.com"
                                   class="ui-control"
                                   @error('existingOwnerEmail') aria-invalid="true" @enderror>
                            @error('existingOwnerEmail') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                            <p class="ui-hint">Cada usuário pode ser proprietário principal de uma empresa (mas pode participar de várias como membro da equipe).</p>
                        </div>
                    </div>
                @endif

                <div class="flex items-center justify-between pt-3 border-t border-gray-800">
                    <button type="button" wire:click="previousStep" class="ui-btn ui-btn-secondary">
                        ← Voltar
                    </button>
                    <button type="button" wire:click="nextStep" class="ui-btn ui-btn-primary">
                        Continuar para Automação &amp; Revisão →
                    </button>
                </div>
            </section>
        @endif

        {{-- STEP 4: Automation, Quotas & Review --}}
        @if ($step === 4)
            <form wire:submit="createTenant" class="space-y-6">
                <section class="ui-card space-y-5">
                    <div>
                        <h2 class="text-base font-semibold text-white">4. Automação, Franquias e Revisão Final</h2>
                        <p class="text-xs text-gray-400 mt-1">
                            Ajuste as opções iniciais de IA e limites operacionais (opcionais), revise o resumo e confirme a criação.
                        </p>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                        <label class="p-3.5 rounded-xl border border-gray-800 bg-gray-950/40 flex items-start gap-2.5 cursor-pointer">
                            <input type="checkbox" wire:model="agentEngineAtivo" class="mt-0.5">
                            <span>
                                <span class="block text-xs font-semibold text-white">Ativar Motor de Agentes IA</span>
                                <span class="block text-[11px] text-gray-400 mt-0.5">Liga o motor configurável de agentes imediatamente para esta empresa.</span>
                            </span>
                        </label>
                        <label class="p-3.5 rounded-xl border border-gray-800 bg-gray-950/40 flex items-start gap-2.5 cursor-pointer">
                            <input type="checkbox" wire:model="createKnowledgeBase" class="mt-0.5">
                            <span>
                                <span class="block text-xs font-semibold text-white">Criar Base de Conhecimento</span>
                                <span class="block text-[11px] text-gray-400 mt-0.5">Cria a "Base Principal" e vincula automaticamente ao agente inicial.</span>
                            </span>
                        </label>
                        <label class="p-3.5 rounded-xl border border-gray-800 bg-gray-950/40 flex items-start gap-2.5 cursor-pointer">
                            <input type="checkbox" wire:model="botAtivo" class="mt-0.5">
                            <span>
                                <span class="block text-xs font-semibold text-white">Atendimento automático ativo</span>
                                <span class="block text-[11px] text-gray-400 mt-0.5">Mantém o bot pronto para responder assim que o WhatsApp for conectado.</span>
                            </span>
                        </label>
                    </div>

                    <div class="pt-4 border-t border-gray-800 space-y-3">
                        <div>
                            <h3 class="text-sm font-semibold text-white">Franquias Mensais &amp; Implantação (opcional)</h3>
                            <p class="text-xs text-gray-400 mt-0.5">Deixe em branco para operação sem limites ou configure o controle comercial agora.</p>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <div>
                                <label for="wiz-runs" class="ui-label">Execuções de agente/mês</label>
                                <input id="wiz-runs" type="number" min="1" wire:model="monthlyAgentRunsLimit" placeholder="Ilimitado" class="ui-control">
                                @error('monthlyAgentRunsLimit') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="wiz-delegations" class="ui-label">Delegações/mês</label>
                                <input id="wiz-delegations" type="number" min="1" wire:model="monthlyDelegationsLimit" placeholder="Ilimitado" class="ui-control">
                                @error('monthlyDelegationsLimit') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="wiz-cost" class="ui-label">Teto mensal IA (US$)</label>
                                <input id="wiz-cost" type="number" min="0" step="0.01" wire:model="monthlyCostUsdLimit" placeholder="Ilimitado" class="ui-control">
                                @error('monthlyCostUsdLimit') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                            </div>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <div>
                                <label for="wiz-impl-fee" class="ui-label">Taxa de implantação (R$)</label>
                                <input id="wiz-impl-fee" type="text" wire:model="implantationFeeBrl" placeholder="Ex.: 1500,00" class="ui-control">
                            </div>
                            <div>
                                <label for="wiz-impl-status" class="ui-label">Status implantação</label>
                                <select id="wiz-impl-status" wire:model="implantationStatus" class="ui-control">
                                    @foreach ($implantationLabels as $stKey => $stLabel)
                                        <option value="{{ $stKey }}">{{ $stLabel }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label for="wiz-impl-notes" class="ui-label">Observações comerciais</label>
                                <input id="wiz-impl-notes" type="text" maxlength="255" wire:model="implantationNotes" placeholder="Ex.: Setup + 1 agente" class="ui-control">
                            </div>
                        </div>
                    </div>

                    {{-- Review summary --}}
                    <div class="pt-4 border-t border-gray-800 space-y-3">
                        <h3 class="text-sm font-semibold text-white">Resumo antes de criar</h3>
                        <div class="p-4 rounded-xl border border-gray-800 bg-gray-950/60 grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
                            <div class="space-y-1.5">
                                <p class="text-gray-400 uppercase font-semibold tracking-wider text-[10px]">Empresa &amp; Solução</p>
                                <p class="text-gray-200"><span class="text-gray-400">Empresa:</span> <strong>{{ $empresaNome }}</strong></p>
                                <p class="text-gray-200"><span class="text-gray-400">Modelo:</span> <strong>{{ $selectedTemplate?->nome ?? 'Configuração Personalizada (em branco)' }}</strong></p>
                                <p class="text-gray-200"><span class="text-gray-400">Região:</span> {{ $country }} · <span class="text-gray-400">Marca:</span> {{ $selectedBrand?->nome ?? 'Padrão' }}</p>
                                @if ($whatsapp !== '')
                                    <p class="text-gray-200"><span class="text-gray-400">WhatsApp:</span> {{ $whatsapp }}</p>
                                @endif
                            </div>
                            <div class="space-y-1.5">
                                <p class="text-gray-400 uppercase font-semibold tracking-wider text-[10px]">Proprietário &amp; Recursos</p>
                                @if ($ownerMode === 'new')
                                    <p class="text-gray-200"><span class="text-gray-400">Novo proprietário:</span> <strong>{{ $ownerName }}</strong> ({{ $ownerEmail }})</p>
                                @else
                                    <p class="text-gray-200">
                                        <span class="text-gray-400">Proprietário existente:</span>
                                        <strong>{{ $selectedExistingOwner?->name ?? $existingOwnerEmail }}</strong>
                                        @if ($selectedExistingOwner) ({{ $selectedExistingOwner->email }}) @endif
                                    </p>
                                @endif
                                <p class="text-gray-200">
                                    <span class="text-gray-400">Provisionamento:</span>
                                    {{ $selectedTemplate?->config['agent']['nome'] ?? 'Sem agente inicial' }}
                                    @if (!empty($selectedTemplate?->config['workflow']['nome']))
                                        + Fluxo {{ $selectedTemplate->config['workflow']['nome'] }}
                                    @endif
                                    @if ($createKnowledgeBase)
                                        + Base Principal
                                    @endif
                                </p>
                                <p class="text-gray-200">
                                    <span class="text-gray-400">Módulos ({{ count(array_unique(array_merge(['dashboard'], $modulos))) }}):</span>
                                    {{ collect(array_unique(array_merge(['dashboard'], $modulos)))->map(fn ($m) => $moduleLabels[$m]['label'] ?? $m)->implode(', ') }}
                                </p>
                            </div>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-3 pt-3 border-t border-gray-800">
                        <button type="button" wire:click="previousStep" class="ui-btn ui-btn-secondary">
                            ← Voltar
                        </button>
                        <button type="submit" wire:loading.attr="disabled" class="ui-btn ui-btn-primary">
                            <span wire:loading.remove wire:target="createTenant">Criar Empresa Agora</span>
                            <span wire:loading wire:target="createTenant">Provisionando empresa...</span>
                        </button>
                    </div>
                </section>
            </form>
        @endif
    @endif
</div>
