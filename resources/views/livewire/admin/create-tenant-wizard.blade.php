@php
    $steps = [
        1 => ['title' => 'Solução', 'desc' => 'Template ou personalizada'],
        2 => ['title' => 'Empresa', 'desc' => 'Dados, marca e módulos'],
        3 => ['title' => 'Proprietário', 'desc' => 'Conta de acesso'],
        4 => ['title' => 'Automação & Revisão', 'desc' => 'Franquias e confirmar'],
    ];
    $activeModulesCount = count(array_unique(array_merge(['dashboard'], $modulos)));
@endphp

<div class="max-w-5xl mx-auto space-y-6">
    {{-- Header --}}
    <div class="p-4 sm:p-5 rounded-2xl border border-violet-500/30 bg-gradient-to-r from-violet-500/15 via-violet-500/5 to-gray-900 flex flex-wrap items-center justify-between gap-3">
        <div class="min-w-0">
            <p class="text-[11px] font-semibold uppercase tracking-wider text-violet-300">
                Assistente de Criação de Empresa (Superadmin)
            </p>
            <p class="text-sm text-gray-200 mt-0.5">
                Crie empresa, conta do proprietário, agente IA, base de conhecimento e módulos em segundos.
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2 max-w-full">
            @if ($createdSummary === null)
                <div class="inline-flex flex-wrap rounded-lg border border-gray-800 bg-gray-950/70 p-0.5 text-xs" role="group" aria-label="Modo de criação">
                    <button type="button" wire:click="openAiMode"
                            class="px-2.5 py-1.5 rounded-md font-medium transition-colors inline-flex items-center gap-1 {{ $aiMode ? 'bg-violet-600 text-white' : 'text-violet-300 hover:text-white' }}">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11a7 7 0 01-7 7m0 0a7 7 0 01-7-7m7 7v4m0 0H8m4 0h4m-4-8a3 3 0 01-3-3V5a3 3 0 116 0v6a3 3 0 01-3 3z"/></svg>
                        Texto / Áudio (IA)
                    </button>
                    <button type="button" wire:click="setWizardMode(true)"
                            class="px-2.5 py-1.5 rounded-md font-medium transition-colors {{ !$aiMode && $quickMode ? 'bg-violet-600 text-white' : 'text-gray-400 hover:text-white' }}">
                        Rápido (1 tela)
                    </button>
                    <button type="button" wire:click="setWizardMode(false)"
                            class="px-2.5 py-1.5 rounded-md font-medium transition-colors {{ !$aiMode && !$quickMode ? 'bg-violet-600 text-white' : 'text-gray-400 hover:text-white' }}">
                        Guiado (4 etapas)
                    </button>
                </div>
            @endif
            <a href="{{ route('admin.operations.index') }}" class="ui-btn ui-btn-sm ui-btn-secondary">
                ← Operações &amp; Empresas
            </a>
        </div>
    </div>

    @if ($createdSummary !== null)
        {{-- Success & Next Steps Screen --}}
        <section class="ui-card space-y-6 border-emerald-500/30" role="status" aria-live="polite">
            <div class="flex flex-wrap items-start justify-between gap-4 border-b border-gray-800 pb-5">
                <div class="space-y-1">
                    <span class="ui-badge ui-badge-green">{{ !empty($createdSummary['deployment_draft']) ? 'Projeto criado em rascunho' : 'Empresa criada' }}</span>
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
                        Configurar Agente IA →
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
                            <dt class="text-gray-400 shrink-0">Nome:</dt>
                            <dd class="text-white font-medium text-right min-w-0 break-words">{{ $createdSummary['owner_name'] }}</dd>
                        </div>
                        <div class="flex justify-between gap-2">
                            <dt class="text-gray-400 shrink-0">E-mail:</dt>
                            <dd class="text-white font-mono text-xs text-right min-w-0 break-all">{{ $createdSummary['owner_email'] }}</dd>
                        </div>
                        @if ($createdSummary['owner_created'] && !empty($createdSummary['owner_password']))
                            <div class="flex justify-between gap-2">
                                <dt class="text-gray-400 shrink-0">Senha inicial:</dt>
                                <dd class="text-emerald-300 font-mono text-xs font-semibold text-right min-w-0 break-all">{{ $createdSummary['owner_password'] }}</dd>
                            </div>
                        @endif
                        <div class="flex justify-between gap-2">
                            <dt class="text-gray-400 shrink-0">Link de login:</dt>
                            <dd class="text-gray-300 font-mono text-xs text-right min-w-0 break-all">{{ route('login') }}</dd>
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
                                {{ $createdSummary['agent_engine_ativo'] ? 'Ativado' : 'Desativado' }}
                            </span>
                        </li>
                        <li class="flex items-center justify-between gap-2">
                            <span class="text-gray-400">Agentes IA</span>
                            <span class="text-right text-white font-medium">{{ implode(', ', $createdSummary['agent_names'] ?? []) ?: ($createdSummary['agent_nome'] ?? 'Nenhum (criar no estúdio)') }}</span>
                        </li>
                        <li class="flex items-center justify-between gap-2">
                            <span class="text-gray-400">Fluxos</span>
                            <span class="text-right text-white font-medium">{{ implode(', ', $createdSummary['workflow_names'] ?? []) ?: ($createdSummary['workflow_nome'] ?? 'Nenhum') }}</span>
                        </li>
                        <li class="flex items-center justify-between gap-2">
                            <span class="text-gray-400">Base de Conhecimento:</span>
                            <span class="text-white font-medium">
                                {{ $createdSummary['knowledge_base_nome'] ?? 'Não criada' }}
                                @if (!empty($createdSummary['knowledge_docs_count']))
                                    ({{ $createdSummary['knowledge_docs_count'] }} doc(s))
                                @endif
                            </span>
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

            {{-- Inline Custom Domain Registration right on success screen --}}
            <div class="p-4 rounded-xl border border-violet-500/30 bg-violet-500/5 space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h3 class="text-xs font-semibold uppercase tracking-wider text-violet-300">
                            Link / Domínio Próprio desta Empresa
                        </h3>
                        <p class="text-xs text-gray-400 mt-0.5">
                            @if ($registeredDomain)
                                Domínio registrado! Copie os registros DNS abaixo para ativar o link e emitir SSL.
                            @else
                                Quer dar um link próprio agora? Digite o subdomínio ou domínio do cliente sem sair desta tela.
                            @endif
                        </p>
                    </div>
                    <a href="{{ route('admin.domains.index') }}" class="text-xs text-violet-300 hover:underline shrink-0">
                        Gerenciar todos os domínios →
                    </a>
                </div>

                @if ($registeredDomain)
                    <div class="space-y-2 text-xs">
                        <p class="text-sm font-semibold text-white font-mono">
                            {{ $registeredDomain['hostname'] }}
                            <span class="ui-badge ui-badge-amber ml-2">Aguardando DNS</span>
                        </p>
                        <div class="grid grid-cols-1 {{ !empty($registeredDomain['cname_host']) ? 'md:grid-cols-2' : '' }} gap-2">
                            <div class="p-2.5 rounded-lg bg-gray-950 border border-gray-800 flex items-center justify-between gap-2" x-data="{ ok: false }">
                                <div class="min-w-0 font-mono text-[11px]">
                                    <span class="text-violet-300 font-semibold">TXT</span>
                                    <span class="text-gray-300 break-all">{{ $registeredDomain['txt_host'] }}</span>
                                    <span class="block text-gray-400 break-all">{{ $registeredDomain['txt_value'] }}</span>
                                </div>
                                <button type="button"
                                        x-on:click="navigator.clipboard?.writeText(@js($registeredDomain['txt_host'] . ' TXT ' . $registeredDomain['txt_value'])); ok = true; setTimeout(() => ok = false, 2000)"
                                        class="ui-btn ui-btn-sm ui-btn-ghost shrink-0">
                                    <span x-show="!ok">Copiar</span>
                                    <span x-show="ok" x-cloak class="text-emerald-300">OK</span>
                                </button>
                            </div>
                            @if (!empty($registeredDomain['cname_host']))
                                <div class="p-2.5 rounded-lg bg-gray-950 border border-gray-800 flex items-center justify-between gap-2" x-data="{ ok: false }">
                                    <div class="min-w-0 font-mono text-[11px]">
                                        <span class="text-blue-300 font-semibold">CNAME</span>
                                        <span class="text-gray-300 break-all">{{ $registeredDomain['cname_host'] }}</span>
                                        <span class="block text-gray-400 break-all">→ {{ $registeredDomain['cname_target'] }}</span>
                                    </div>
                                    <button type="button"
                                            x-on:click="navigator.clipboard?.writeText(@js($registeredDomain['cname_host'] . ' CNAME ' . $registeredDomain['cname_target'])); ok = true; setTimeout(() => ok = false, 2000)"
                                            class="ui-btn ui-btn-sm ui-btn-ghost shrink-0">
                                        <span x-show="!ok">Copiar</span>
                                        <span x-show="ok" x-cloak class="text-emerald-300">OK</span>
                                    </button>
                                </div>
                            @endif
                        </div>
                    </div>
                @else
                    <form wire:submit="registerCreatedDomain" class="grid grid-cols-1 sm:grid-cols-12 gap-2.5 items-end">
                        <div class="sm:col-span-6">
                            <label for="post-domain-host" class="ui-label text-xs">Hostname (sem https://)</label>
                            <input id="post-domain-host" type="text" wire:model="quickDomainHostname"
                                   placeholder="ex.: {{ $createdSummary['empresa_slug'] }}.suaplataforma.com"
                                   class="ui-control ui-control-sm"
                                   @error('quickDomainHostname') aria-invalid="true" aria-describedby="post-domain-host-err" @enderror>
                        </div>
                        <div class="sm:col-span-3">
                            <label for="post-domain-tipo" class="ui-label text-xs">Tipo</label>
                            <select id="post-domain-tipo" wire:model="quickDomainTipo" class="ui-control ui-control-sm">
                                <option value="tenant_subdomain">Subdomínio</option>
                                <option value="tenant_custom">Domínio próprio</option>
                            </select>
                        </div>
                        <div class="sm:col-span-3">
                            <button type="submit" wire:loading.attr="disabled" class="ui-btn ui-btn-sm ui-btn-accent w-full">
                                Registrar Link
                            </button>
                        </div>
                    </form>
                    @error('quickDomainHostname') <p id="post-domain-host-err" class="ui-error" role="alert">{{ $message }}</p> @enderror
                @endif
            </div>

            {{-- Next steps checklist --}}
            <div class="space-y-3">
                <h3 class="text-xs font-semibold uppercase tracking-wider text-gray-400">
                    {{ !empty($createdSummary['deployment_draft']) ? 'Checklist de homologação' : 'Próximos passos recomendados' }}
                </h3>
                @if (!empty($createdSummary['deployment_draft']))
                    <a href="{{ route('admin.tenants.studio', ['empresa' => $createdSummary['empresa_id'], 'tab' => 'projeto']) }}" class="ui-btn ui-btn-primary">
                        Abrir projeto e homologar
                    </a>
                @endif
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
                    <a href="{{ route('admin.tenants.studio', ['empresa' => $createdSummary['empresa_id'], 'tab' => 'integracoes']) }}"
                       class="p-3.5 rounded-xl border border-gray-800 bg-gray-950/40 hover:border-violet-500/40 hover:bg-violet-500/5 transition-colors space-y-1">
                        <p class="text-sm font-semibold text-white">3. Integrações Externas →</p>
                        <p class="text-xs text-gray-400">Conecte API/ERP do cliente e libere ferramentas.</p>
                    </a>
                    <a href="{{ route('admin.domains.index') }}"
                       class="p-3.5 rounded-xl border border-gray-800 bg-gray-950/40 hover:border-violet-500/40 hover:bg-violet-500/5 transition-colors space-y-1">
                        <p class="text-sm font-semibold text-white">4. Link / Domínio →</p>
                        <p class="text-xs text-gray-400">Configure subdomínio ou domínio próprio do cliente.</p>
                    </a>
                </div>
            </div>
        </section>
    @elseif ($aiMode)
        {{-- =======================================================================
             Briefing, preview and draft provisioning
             ======================================================================= --}}
        @if ($aiFeedback !== '')
            <div class="ui-alert ui-alert-success text-xs" role="status" aria-live="polite">
                {{ $aiFeedback }}
            </div>
        @endif

        @if ($setupError = collect($errors->messages())->except('aiRevisionInstructions')->flatten()->first())
            <div class="ui-alert ui-alert-error text-xs" role="alert">
                {{ $setupError }}
            </div>
        @endif

        <section class="ui-card space-y-5 border-violet-500/35"
                 @if ($aiPreviewRequest !== null) wire:poll.2s="refreshAiPreview" @endif
                 x-data="{
                     listening: false,
                     speechSupported: ('SpeechRecognition' in window || 'webkitSpeechRecognition' in window),
                     speechError: '',
                     recognition: null,
                     toggleDictation() {
                         if (!this.speechSupported) {
                             this.speechError = 'Seu navegador não suporta ditado ao vivo. Envie um arquivo de áudio ou digite abaixo.';
                             return;
                         }
                         if (this.listening && this.recognition) {
                             this.recognition.stop();
                             this.listening = false;
                             return;
                         }
                         this.speechError = '';
                         const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
                         const rec = new SR();
                         rec.lang = 'pt-BR';
                         rec.continuous = true;
                         rec.interimResults = false;
                         rec.onresult = (event) => {
                             let chunk = '';
                             for (let i = event.resultIndex; i < event.results.length; i++) {
                                 if (event.results[i].isFinal) {
                                     chunk += event.results[i][0].transcript + ' ';
                                 }
                             }
                             if (chunk.trim()) {
                                 const current = $wire.get('aiBriefing') || '';
                                 $wire.set('aiBriefing', (current ? current.trim() + ' ' : '') + chunk.trim());
                             }
                         };
                         rec.onerror = (e) => {
                             this.speechError = 'Erro no microfone: ' + (e.error || 'permissão negada');
                             this.listening = false;
                         };
                         rec.onend = () => { this.listening = false; };
                         this.recognition = rec;
                         rec.start();
                         this.listening = true;
                     }
                 }">
            <div class="space-y-1">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="ui-badge ui-badge-violet">Criação Automática por IA</span>
                    <span class="ui-badge ui-badge-neutral">Empresa + Dono + Agente + Base + Fluxo + Link</span>
                </div>
                <h2 class="text-base font-semibold text-white">Descreva ou fale o que você precisa criar</h2>
                <p class="text-xs text-gray-400">
                    Digite, fale pelo microfone ou envie um áudio (ex.: áudio do cliente no WhatsApp). A IA extrai tudo e cria a empresa completa pronta para operar.
                </p>
            </div>

            {{-- Voice + Audio toolbar --}}
            <div class="flex flex-wrap items-center gap-2.5">
                <button type="button"
                        @click="toggleDictation()"
                        @disabled($aiPreviewRequest !== null)
                        class="ui-btn ui-btn-sm"
                        :class="listening ? 'ui-btn-danger' : 'ui-btn-accent'">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11a7 7 0 01-7 7m0 0a7 7 0 01-7-7m7 7v4m0 0H8m4 0h4m-4-8a3 3 0 01-3-3V5a3 3 0 116 0v6a3 3 0 01-3 3z"/>
                    </svg>
                    <span x-text="listening ? 'Parar Microfone (Ouvindo...)' : 'Falar pelo Microfone'"></span>
                </button>

                <label for="ai-audio-upload" class="ui-btn ui-btn-sm ui-btn-secondary cursor-pointer">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/>
                    </svg>
                    <span wire:loading.remove wire:target="audioFile,transcribeAudioFile">Enviar Áudio (.ogg, .mp3, .wav, .m4a)</span>
                    <span wire:loading wire:target="audioFile,transcribeAudioFile">Transcrevendo áudio...</span>
                    <input id="ai-audio-upload" type="file" wire:model="audioFile" accept="audio/*,.ogg,.mp3,.wav,.m4a,.webm" class="sr-only" @disabled($aiPreviewRequest !== null)>
                </label>

                @if (!$transcriptionConfigured)
                    <span class="text-[11px] text-gray-400">Ditado ao vivo funciona grátis no navegador; upload de arquivo usa OpenAI/Groq no .env.</span>
                @endif
            </div>

            <p x-show="speechError" x-cloak x-text="speechError" class="ui-error" role="alert"></p>
            @error('audioFile') <p class="ui-error" role="alert">{{ $message }}</p> @enderror

            {{-- Briefing Textarea --}}
            <div>
                <label for="ai-briefing-text" class="ui-label">
                    Briefing da empresa, da equipe de agentes e dos fluxos <span class="ui-required">*</span>
                </label>
                <textarea id="ai-briefing-text" rows="20" wire:model="aiBriefing" maxlength="{{ \App\Services\Admin\AiAutoSetupService::TENANT_BRIEFING_LIMIT }}"
                          placeholder="Ex.: A Oficina Aurora atende pelo WhatsApp. A recepção identifica o veículo e o serviço. Um especialista coleta dados para orçamento e outro orienta sobre revisões. Pedidos de garantia vão para a equipe humana. Sugira como integrar nossa agenda."
                          class="ui-control" @readonly($aiPreviewRequest !== null) wire:loading.attr="readonly" wire:target="analyzeBriefing"
                          @error('aiBriefing') aria-invalid="true" aria-describedby="ai-briefing-err" @enderror></textarea>
                <p class="mt-1 text-xs text-gray-400">Até 50.000 caracteres. Você pode colar o briefing completo.</p>
                @error('aiBriefing') <p id="ai-briefing-err" class="ui-error" role="alert">{{ $message }}</p> @enderror
            </div>

            {{-- Quick example chips --}}
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <span class="text-gray-400">Exemplos rápidos:</span>
                <button type="button"
                        @disabled($aiPreviewRequest !== null)
                        wire:click="$set('aiBriefing', 'Crie a Clínica Odonto Vida de Joinville - SC, proprietária Dra. Camila (camila@odontovida.example). Agente cordial de atendimento e agendamento. Aceitamos Unimed, Bradesco e particular, horário seg a sex das 8h às 18h. Se o cliente falar emergência transfere para humano. Subdomínio odontovida.minhaplataforma.com, teto 25 dólares/mês.')"
                        class="px-2.5 py-1 rounded-lg border border-gray-800 bg-gray-950/60 text-gray-300 hover:border-violet-500/40 hover:text-white">
                    Clínica Odontológica
                </button>
                <button type="button"
                        @disabled($aiPreviewRequest !== null)
                        wire:click="$set('aiBriefing', 'Crie a Imobiliária Horizonte em Florianópolis, dono Ricardo (ricardo@horizonte.example). Agente consultivo para qualificar interessados em compra ou aluguel de apartamentos, perguntar bairro e faixa de valor, e encaminhar para corretor. Teto 40 dólares/mês.')"
                        class="px-2.5 py-1 rounded-lg border border-gray-800 bg-gray-950/60 text-gray-300 hover:border-violet-500/40 hover:text-white">
                    Imobiliária
                </button>
            </div>

            {{-- Action buttons --}}
            <div class="flex flex-wrap items-center justify-between gap-3 pt-3 border-t border-gray-800">
                <button type="button" wire:click="analyzeBriefing" wire:loading.attr="disabled" wire:target="analyzeBriefing"
                        @disabled($aiPreviewRequest !== null) class="ui-btn ui-btn-primary">
                    @if ($aiPreviewRequest === null)
                        <span wire:loading.remove wire:target="analyzeBriefing">Gerar prévia</span>
                        <span wire:loading wire:target="analyzeBriefing">Enviando briefing...</span>
                    @elseif ($aiPlanPreview === null)
                        Gerando prévia...
                    @else
                        Gerar prévia
                    @endif
                </button>
            </div>

            @if ($aiPreviewRequest !== null && $aiPlanPreview === null)
                <p class="ui-alert text-sm" role="status" aria-live="polite">
                    A IA está montando o projeto. A prévia aparece aqui quando estiver pronta.
                </p>
            @endif

            {{-- AI Structured Plan Preview --}}
            @if ($aiPlanPreview !== null)
                <fieldset @disabled($aiPreviewRequest !== null) class="min-w-0 p-4 rounded-xl border border-emerald-500/30 bg-emerald-500/5 space-y-4">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <span class="ui-badge ui-badge-green">Prévia Pronta</span>
                            <label class="mt-1 block text-xs text-gray-300" for="ai-project-name">Nome da empresa</label>
                            <input id="ai-project-name" type="text" maxlength="120" class="ui-control mt-1" wire:model="aiPlanPreview.empresa_nome">
                            @if (!empty($aiPlanPreview['resumo_executivo']))
                                <p class="text-xs text-gray-300 mt-0.5">{{ $aiPlanPreview['resumo_executivo'] }}</p>
                            @endif
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" wire:click="applyPlanToForm" class="ui-btn ui-btn-sm ui-btn-secondary">
                                Aproveitar dados da empresa no formulário manual
                            </button>
                            <button type="button" wire:click="confirmAiPlan" wire:loading.attr="disabled" class="ui-btn ui-btn-sm ui-btn-primary">
                                Criar projeto em rascunho
                            </button>
                        </div>
                    </div>

                    <div class="rounded-lg border border-violet-500/30 bg-gray-950/70 p-3 space-y-2">
                        <label for="ai-preview-revision" class="block text-sm font-semibold text-gray-200">Editar prévia com IA</label>
                        <textarea id="ai-preview-revision" rows="6" class="ui-control" wire:model="aiRevisionInstructions"
                                  maxlength="{{ \App\Services\Admin\AiAutoSetupService::TENANT_REVISION_LIMIT }}"
                                  placeholder="Ex.: Renomeie o agente principal para Lia e encaminhe pedidos de garantia para revisão humana."
                                  aria-describedby="ai-preview-revision-help @error('aiRevisionInstructions') ai-preview-revision-error @enderror"
                                  @error('aiRevisionInstructions') aria-invalid="true" @enderror></textarea>
                        <p id="ai-preview-revision-help" class="text-xs text-gray-400">Até 8.000 caracteres. Revise os ajustes antes de criar o projeto.</p>
                        @error('aiRevisionInstructions')
                            <p id="ai-preview-revision-error" class="ui-error" role="alert">{{ $message }}</p>
                        @enderror
                        <button type="button" wire:click="reviseAiPreview" wire:loading.attr="disabled" wire:target="reviseAiPreview" class="ui-btn ui-btn-sm ui-btn-accent">
                            Aplicar ajustes com IA
                        </button>
                        @if ($aiPreviewRequest !== null)
                            <p class="text-xs text-violet-300" role="status" aria-live="polite">A IA está aplicando os ajustes. A prévia anterior continua visível.</p>
                        @endif
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3 text-xs">
                        <div class="p-3 rounded-lg bg-gray-950/70 border border-gray-800 space-y-1">
                            <p class="text-gray-400 font-semibold uppercase text-[10px]">Empresa &amp; Acesso</p>
                            <p class="text-gray-200">Proprietário: <strong>{{ $aiPlanPreview['owner_name'] ?? 'Gerado automaticamente' }}</strong> ({{ $aiPlanPreview['owner_email'] ?? 'e-mail gerado' }})</p>
                            <p class="text-gray-200">Modelo: <strong>{{ $aiPlanPreview['template_slug'] }}</strong> · País: {{ $aiPlanPreview['country'] }}</p>
                            @if (!empty($aiPlanPreview['domain_hostname']))
                                <p class="text-violet-300 font-mono">Link: {{ $aiPlanPreview['domain_hostname'] }}</p>
                            @endif
                            @if (!empty($aiPlanPreview['monthly_cost_usd_limit']))
                                <p class="text-gray-200">Teto Anthropic: US$ {{ number_format((float) $aiPlanPreview['monthly_cost_usd_limit'], 2, ',', '.') }}/mês</p>
                            @endif
                        </div>
                        <div class="p-3 rounded-lg bg-gray-950/70 border border-gray-800 space-y-1">
                            <p class="text-gray-400 font-semibold uppercase text-[10px]">Conhecimento e campos</p>
                            <p class="text-gray-200">
                                Documentos Base: <strong>{{ count((array) ($aiPlanPreview['knowledge_documents'] ?? [])) }}</strong> ·
                                Campos extras: <strong>{{ count((array) ($aiPlanPreview['custom_fields'] ?? [])) }}</strong>
                                @if (!empty($aiPlanPreview['workflow_handoff_keyword']))
                                    · Fluxo handoff: <strong>"{{ $aiPlanPreview['workflow_handoff_keyword'] }}"</strong>
                                @endif
                            </p>
                            @foreach ($aiPlanPreview['knowledge_documents'] ?? [] as $document)
                                <details class="text-gray-200">
                                    <summary class="cursor-pointer">{{ $document['titulo'] }}</summary>
                                    <p class="mt-1 whitespace-pre-wrap">{{ $document['conteudo'] }}</p>
                                </details>
                            @endforeach
                            @foreach ($aiPlanPreview['custom_fields'] ?? [] as $field)
                                <p class="text-gray-300">{{ $field['label'] }} <span class="text-gray-400">({{ $field['field_type'] }})</span></p>
                            @endforeach
                        </div>
                    </div>
                    @include('livewire.admin.partials.ai-company-review')
                    @include('livewire.admin.partials.ai-project-review', ['plan' => $aiPlanPreview])
                </fieldset>
            @endif
        </section>
    @elseif ($quickMode)
        {{-- =======================================================================
             QUICK 1-SCREEN MODE (DEFAULT): Template + Company + Owner + 1 Click
             ======================================================================= --}}
        @if ($errors->any())
            <div class="ui-alert ui-alert-error text-xs" role="alert">
                {{ $errors->first() }}
            </div>
        @endif

        <form wire:submit="createTenant" class="space-y-5">
            {{-- Block 1: Model selector (compact 1-click cards) --}}
            <section class="ui-card space-y-3.5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="text-sm font-semibold text-white">1. Modelo inicial</h2>
                        <p class="text-xs text-gray-400">Escolher um modelo já configura módulos, agente IA e base de conhecimento automaticamente.</p>
                    </div>
                    <span class="ui-badge ui-badge-violet">{{ $selectedTemplate?->nome ?? 'Em branco' }}</span>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-2.5">
                    @foreach ($templates as $tpl)
                        @php
                            $cfg = (array) $tpl->config;
                            $selected = $templateSlug === $tpl->slug;
                        @endphp
                        <button type="button"
                                wire:key="quick-tpl-{{ $tpl->slug }}"
                                wire:click="selectTemplate('{{ $tpl->slug }}')"
                                class="text-left p-3 rounded-xl border transition-all space-y-1
                                       {{ $selected ? 'border-violet-500 bg-violet-500/15 ring-1 ring-violet-500/40' : 'border-gray-800 bg-gray-950/40 hover:border-gray-700' }}">
                            <p class="text-xs font-semibold text-white leading-snug">{{ $tpl->nome }}</p>
                            <p class="text-[11px] text-gray-400 line-clamp-2">{{ $tpl->descricao }}</p>
                        </button>
                    @endforeach

                    @php $customSelected = $templateSlug === 'custom'; @endphp
                    <button type="button"
                            wire:click="selectTemplate('custom')"
                            class="text-left p-3 rounded-xl border border-dashed transition-all space-y-1
                                   {{ $customSelected ? 'border-violet-500 bg-violet-500/15 ring-1 ring-violet-500/40' : 'border-gray-700 bg-gray-950/30 hover:border-gray-600' }}">
                        <p class="text-xs font-semibold text-white leading-snug">Em branco</p>
                        <p class="text-[11px] text-gray-400 line-clamp-2">Sem clonar agente nem fluxo inicial.</p>
                    </button>
                </div>
            </section>

            {{-- Block 2: Company + Owner side-by-side --}}
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
                <section class="ui-card space-y-4">
                    <h2 class="text-sm font-semibold text-white">2. Dados da Empresa</h2>

                    <div>
                        <label for="quick-empresa-nome" class="ui-label">
                            Nome da empresa <span class="ui-required">*</span>
                        </label>
                        <input id="quick-empresa-nome" type="text" wire:model="empresaNome"
                               placeholder="Ex.: Clínica Saúde Total"
                               class="ui-control"
                               @error('empresaNome') aria-invalid="true" aria-describedby="quick-empresa-nome-err" @enderror>
                        @error('empresaNome') <p id="quick-empresa-nome-err" class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label for="quick-whatsapp" class="ui-label">WhatsApp (opcional)</label>
                            <input id="quick-whatsapp" type="text" wire:model="whatsapp"
                                   placeholder="+5547999990000"
                                   class="ui-control"
                                   @error('whatsapp') aria-invalid="true" aria-describedby="quick-whatsapp-err" @enderror>
                            @error('whatsapp') <p id="quick-whatsapp-err" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="quick-country" class="ui-label">País / Fuso</label>
                            <select id="quick-country" wire:model="country" class="ui-control">
                                <option value="BR">Brasil (BRL · pt_BR)</option>
                                <option value="AR">Argentina (ARS · es)</option>
                            </select>
                        </div>
                    </div>

                    <div>
                        <label for="quick-brand" class="ui-label">Marca White Label (opcional)</label>
                        <select id="quick-brand" wire:model="brandId" class="ui-control">
                            <option value="">Marca padrão da plataforma</option>
                            @foreach ($brands as $b)
                                <option value="{{ $b->id }}">{{ $b->nome }} ({{ $b->slug }})</option>
                            @endforeach
                        </select>
                    </div>
                </section>

                <section class="ui-card space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="text-sm font-semibold text-white">3. Acesso do Proprietário</h2>
                        <div class="inline-flex rounded-lg border border-gray-800 bg-gray-950/70 p-0.5 text-xs" role="group" aria-label="Tipo de proprietário">
                            <button type="button" wire:click="setOwnerMode('new')"
                                    class="px-2.5 py-1 rounded-md font-medium transition-colors {{ $ownerMode === 'new' ? 'bg-violet-600 text-white' : 'text-gray-400 hover:text-white' }}">
                                Novo usuário
                            </button>
                            <button type="button" wire:click="setOwnerMode('existing')"
                                    class="px-2.5 py-1 rounded-md font-medium transition-colors {{ $ownerMode === 'existing' ? 'bg-violet-600 text-white' : 'text-gray-400 hover:text-white' }}">
                                Existente ({{ $eligibleUsers->count() }})
                            </button>
                        </div>
                    </div>

                    @if ($ownerMode === 'new')
                        <div>
                            <label for="quick-owner-name" class="ui-label">
                                Nome do responsável <span class="ui-required">*</span>
                            </label>
                            <input id="quick-owner-name" type="text" wire:model="ownerName"
                                   placeholder="Ex.: Dra. Marina Silva"
                                   class="ui-control"
                                   @error('ownerName') aria-invalid="true" aria-describedby="quick-owner-name-err" @enderror>
                            @error('ownerName') <p id="quick-owner-name-err" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label for="quick-owner-email" class="ui-label">
                                E-mail de login <span class="ui-required">*</span>
                            </label>
                            <input id="quick-owner-email" type="email" wire:model="ownerEmail"
                                   placeholder="marina@clinica.com.br"
                                   class="ui-control"
                                   @error('ownerEmail') aria-invalid="true" aria-describedby="quick-owner-email-err" @enderror>
                            @error('ownerEmail') <p id="quick-owner-email-err" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label for="quick-owner-password" class="ui-label">
                                Senha inicial <span class="ui-required">*</span>
                            </label>
                            <div class="flex gap-2">
                                <input id="quick-owner-password" type="text" wire:model="ownerPassword"
                                       placeholder="Mínimo 8 caracteres"
                                       autocomplete="new-password"
                                       class="ui-control font-mono"
                                       @error('ownerPassword') aria-invalid="true" aria-describedby="quick-owner-password-err" @enderror>
                                <button type="button" wire:click="generatePassword" class="ui-btn ui-btn-secondary shrink-0">
                                    Gerar
                                </button>
                            </div>
                            @error('ownerPassword') <p id="quick-owner-password-err" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                    @else
                        @if ($eligibleUsers->isNotEmpty())
                            <div>
                                <label for="quick-existing-owner-id" class="ui-label">Selecionar usuário sem empresa</label>
                                <select id="quick-existing-owner-id" wire:model="existingOwnerId" class="ui-control">
                                    <option value="">— Selecione ou informe o e-mail abaixo —</option>
                                    @foreach ($eligibleUsers as $u)
                                        <option value="{{ $u->id }}">{{ $u->name }} ({{ $u->email }})</option>
                                    @endforeach
                                </select>
                            </div>
                        @endif
                        <div>
                            <label for="quick-existing-owner-email" class="ui-label">Ou e-mail do usuário existente</label>
                            <input id="quick-existing-owner-email" type="email" wire:model="existingOwnerEmail"
                                   placeholder="usuario@empresa.com"
                                   class="ui-control"
                                   @error('existingOwnerEmail') aria-invalid="true" aria-describedby="quick-existing-owner-email-err" @enderror>
                            @error('existingOwnerEmail') <p id="quick-existing-owner-email-err" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>
                    @endif
                </section>
            </div>

            <label class="ui-card flex items-start gap-2.5 cursor-pointer">
                <input type="checkbox" wire:model.live="agencyDraft" class="mt-0.5">
                <span>
                    <span class="block text-sm font-semibold text-white">Criar projeto em rascunho</span>
                    <span class="block text-xs text-gray-400">A publicação e a ativação passam pelo checklist do projeto.</span>
                </span>
            </label>

            {{-- Block 3: Collapsible optional refinements (modules, description, quotas) --}}
            <details class="ui-collapsible">
                <summary>
                    <span>Personalizar módulos, descrição e limites (opcional)</span>
                    <span class="flex items-center gap-2 text-xs text-gray-400">
                        <span>{{ $activeModulesCount }} módulos · {{ $agencyDraft ? 'Rascunho' : ($agentEngineAtivo ? 'Motor IA ativo' : 'Bot padrão') }}</span>
                        <svg class="ui-chevron" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                        </svg>
                    </span>
                </summary>
                <div class="px-4 pb-4 pt-2 border-t border-gray-800 space-y-5">
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div>
                            <label for="quick-cidade" class="ui-label">Cidade (opcional)</label>
                            <input id="quick-cidade" type="text" wire:model="cidade" placeholder="Ex.: Joinville - SC" class="ui-control">
                        </div>
                        <div>
                            <label for="quick-desc" class="ui-label">Descrição breve do negócio (opcional)</label>
                            <input id="quick-desc" type="text" wire:model="descricaoEmpresa" placeholder="Ex.: Clínica odontológica especializada em implantes." class="ui-control">
                        </div>
                    </div>

                    <div class="space-y-2">
                        <p class="text-xs font-semibold text-gray-300">Módulos liberados para o cliente</p>
                        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
                            @foreach ($moduleLabels as $modKey => $modInfo)
                                @php
                                    $isDashboard = $modKey === 'dashboard';
                                    $checked = $isDashboard || in_array($modKey, $modulos, true);
                                @endphp
                                <label class="p-2.5 rounded-xl border flex items-start gap-2 cursor-pointer transition-colors
                                              {{ $checked ? 'border-violet-500/40 bg-violet-500/10' : 'border-gray-800 bg-gray-950/40 hover:border-gray-700' }}">
                                    <input type="checkbox" value="{{ $modKey }}" wire:model="modulos" @disabled($isDashboard) @checked($checked) class="mt-0.5">
                                    <span class="min-w-0">
                                        <span class="block text-xs font-semibold text-white">{{ $modInfo['label'] }}</span>
                                        <span class="block text-[11px] text-gray-400">{{ $modInfo['desc'] }}</span>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-3 gap-2.5 pt-2 border-t border-gray-800">
                        <label class="p-3 rounded-xl border border-gray-800 bg-gray-950/40 flex items-start gap-2 cursor-pointer">
                            <input type="checkbox" wire:model="agentEngineAtivo" @disabled($agencyDraft) class="mt-0.5">
                            <span class="text-xs text-gray-200 font-medium">Ativar Motor de Agentes IA</span>
                        </label>
                        <label class="p-3 rounded-xl border border-gray-800 bg-gray-950/40 flex items-start gap-2 cursor-pointer">
                            <input type="checkbox" wire:model="createKnowledgeBase" class="mt-0.5">
                            <span class="text-xs text-gray-200 font-medium">Criar Base de Conhecimento</span>
                        </label>
                        <label class="p-3 rounded-xl border border-gray-800 bg-gray-950/40 flex items-start gap-2 cursor-pointer">
                            <input type="checkbox" wire:model="botAtivo" @disabled($agencyDraft) class="mt-0.5">
                            <span class="text-xs text-gray-200 font-medium">Atendimento automático ativo</span>
                        </label>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 pt-2 border-t border-gray-800">
                        <div>
                            <label for="quick-runs" class="ui-label">Limite execuções/mês</label>
                            <input id="quick-runs" type="number" min="1" wire:model="monthlyAgentRunsLimit" placeholder="Ilimitado" class="ui-control">
                        </div>
                        <div>
                            <label for="quick-cost" class="ui-label">Teto Anthropic/mês (US$)</label>
                            <input id="quick-cost" type="number" min="0" step="0.01" wire:model="monthlyCostUsdLimit" placeholder="Ilimitado" class="ui-control">
                        </div>
                        <div>
                            <label for="quick-impl-fee" class="ui-label">Taxa implantação (R$)</label>
                            <input id="quick-impl-fee" type="text" wire:model="implantationFeeBrl" placeholder="Ex.: 1500,00" class="ui-control">
                        </div>
                    </div>

                    <div class="pt-2 border-t border-gray-800">
                        <label for="quick-anthropic-key" class="ui-label">Chave API Anthropic da empresa (opcional)</label>
                        <input id="quick-anthropic-key" type="password"
                               autocomplete="new-password" data-lpignore="true" data-1p-ignore="true" data-bwignore="true" spellcheck="false"
                               wire:model="anthropicApiKey"
                               placeholder="sk-ant-... (vazio = fallback da plataforma)" class="ui-control">
                        @error('anthropicApiKey') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                    </div>
                </div>
            </details>

            {{-- Primary Submit Footer --}}
            <div class="ui-card flex flex-wrap items-center justify-between gap-3">
                <div class="text-xs text-gray-400">
                    Provisionamento atômico: cria empresa, conta do proprietário,
                    <strong class="text-gray-200">{{ $selectedTemplate?->config['agent']['nome'] ?? 'sem agente inicial' }}</strong>
                    @if ($createKnowledgeBase)
                        + <strong class="text-gray-200">Base Principal</strong>
                    @endif
                    em 1 clique.
                </div>
                <button type="submit" wire:loading.attr="disabled" class="ui-btn ui-btn-primary">
                    <span wire:loading.remove wire:target="createTenant">Criar Empresa Agora</span>
                    <span wire:loading wire:target="createTenant">Provisionando empresa...</span>
                </button>
            </div>
        </form>
    @else
        {{-- =======================================================================
             GUIDED 4-STEP MODE (full step-by-step control)
             ======================================================================= --}}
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
                               @error('whatsapp') aria-invalid="true" aria-describedby="wiz-whatsapp-err" @enderror>
                        @error('whatsapp') <p id="wiz-whatsapp-err" class="ui-error" role="alert">{{ $message }}</p> @enderror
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
                        Crie um usuário com acesso direto ao painel ou vincule um usuário cadastrado que ainda não tenha empresa.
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
                                   @error('ownerName') aria-invalid="true" aria-describedby="wiz-owner-name-err" @enderror>
                            @error('ownerName') <p id="wiz-owner-name-err" class="ui-error" role="alert">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label for="wiz-owner-email" class="ui-label">
                                E-mail de login <span class="ui-required">*</span>
                            </label>
                            <input id="wiz-owner-email" type="email" wire:model="ownerEmail"
                                   placeholder="marina@clinica.com.br"
                                   class="ui-control"
                                   @error('ownerEmail') aria-invalid="true" aria-describedby="wiz-owner-email-err" @enderror>
                            @error('ownerEmail') <p id="wiz-owner-email-err" class="ui-error" role="alert">{{ $message }}</p> @enderror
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
                                       @error('ownerPassword') aria-invalid="true" aria-describedby="wiz-owner-password-err" @enderror>
                                <button type="button" wire:click="generatePassword" class="ui-btn ui-btn-secondary shrink-0">
                                    Gerar senha segura
                                </button>
                            </div>
                            <p class="ui-hint">Ao concluir, exibiremos as credenciais uma única vez com botão para copiar e enviar ao cliente.</p>
                            @error('ownerPassword') <p id="wiz-owner-password-err" class="ui-error" role="alert">{{ $message }}</p> @enderror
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
                                   @error('existingOwnerEmail') aria-invalid="true" aria-describedby="wiz-existing-owner-email-err" @enderror>
                            @error('existingOwnerEmail') <p id="wiz-existing-owner-email-err" class="ui-error" role="alert">{{ $message }}</p> @enderror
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

                    <label class="flex items-start gap-2.5 cursor-pointer">
                        <input type="checkbox" wire:model.live="agencyDraft" class="mt-0.5">
                        <span class="text-sm text-gray-200">Criar projeto em rascunho e homologar antes de ativar</span>
                    </label>

                    <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                        <label class="p-3.5 rounded-xl border border-gray-800 bg-gray-950/40 flex items-start gap-2.5 cursor-pointer">
                            <input type="checkbox" wire:model="agentEngineAtivo" @disabled($agencyDraft) class="mt-0.5">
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
                            <input type="checkbox" wire:model="botAtivo" @disabled($agencyDraft) class="mt-0.5">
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
                                <label for="wiz-cost" class="ui-label">Teto mensal Anthropic (US$)</label>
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

                        <div>
                            <label for="wiz-anthropic-key" class="ui-label">Chave API Anthropic da empresa (opcional)</label>
                            <input id="wiz-anthropic-key" type="password"
                                   autocomplete="new-password" data-lpignore="true" data-1p-ignore="true" data-bwignore="true" spellcheck="false"
                                   wire:model="anthropicApiKey"
                                   placeholder="sk-ant-... (deixe vazio para usar o fallback da plataforma)" class="ui-control">
                            @error('anthropicApiKey') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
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
                                    <span class="text-gray-400">Módulos ({{ $activeModulesCount }}):</span>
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
