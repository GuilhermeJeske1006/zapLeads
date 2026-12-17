<section class="ui-card space-y-5">
    <h2 class="text-lg font-semibold text-white">Projeto do cliente</h2>
    @error('deployment') <p class="ui-error" role="alert">{{ $message }}</p> @enderror

    @if (!$project)
        <p class="text-sm text-gray-300">Abra um projeto para homologar o atendimento desta empresa. Pause a automação antes de iniciar.</p>
        <button type="button" wire:click="openProject" wire:loading.attr="disabled" class="ui-btn ui-btn-primary">Abrir projeto</button>
    @else
        @php($stages = ['draft' => 'Rascunho', 'review' => 'Revisão', 'tested' => 'Testado', 'ready' => 'Pronto', 'pilot' => 'Piloto', 'active' => 'Ativo'])
        <ol class="flex flex-wrap gap-2 text-sm" aria-label="Etapas do projeto">
            @foreach ($stages as $key => $label)
                <li @if ($project->status === $key) aria-current="step" @endif
                    class="rounded-lg border px-3 py-1.5 {{ $project->status === $key ? 'border-violet-500 text-violet-200' : 'border-gray-700 text-gray-300' }}">
                    {{ $label }}
                </li>
            @endforeach
        </ol>

        @include('livewire.agency.partials.briefing-notes', ['notes' => $project->briefing_notes])

        <details class="space-y-3 border-b border-gray-800 pb-3">
            <summary class="cursor-pointer font-medium text-white">Prévia da marca e domínios</summary>
            @if ($brand)
                <div class="flex items-center gap-3 rounded-lg border border-gray-700 p-3">
                    <img src="{{ $brand->logoUrl() }}" alt="" class="h-10 w-10 object-contain">
                    <span class="text-sm font-semibold text-white">{{ $brand->nome }}</span>
                    <span class="h-5 w-5 rounded-full ring-1 ring-gray-500" style="background-color: {{ preg_match('/^#[0-9a-f]{6}$/i', $brand->cor_primaria) ? $brand->cor_primaria : '#16a34a' }}" aria-label="Cor principal"></span>
                </div>
            @endif
            <ul class="space-y-1 text-sm text-gray-300">
                @forelse ($domains as $domain)
                    @php($openUrl = $domain->openUrl(request()))
                    <li class="flex flex-wrap items-center gap-2">
                        <span>{{ $domain->hostname }} · {{ $domain->isActive() ? 'Ativo' : 'Pendente' }}
                        · DNS {{ $domain->dns_verified_at ? 'verificado' : 'pendente' }}
                        · TLS {{ $domain->tls_status === \App\Models\Domain::TLS_ACTIVE ? 'ativo' : 'pendente' }}</span>
                        @if ($openUrl)
                            <a href="{{ $openUrl }}" target="_blank" rel="noopener noreferrer" class="text-blue-300 underline">
                                {{ $domain->isActive() ? __('Abrir sistema') : __('Abrir prévia local') }}
                            </a>
                        @endif
                    </li>
                @empty
                    <li>{{ $project->domain_required ? 'Domínio obrigatório pendente' : 'Sem domínio configurado' }}</li>
                @endforelse
            </ul>
            <a href="{{ route('admin.domains.index') }}" class="text-sm text-violet-300 underline">Gerenciar domínios</a>
        </details>

        @if ($project->status === 'draft')
            <p class="text-sm text-gray-300">Revise agente, base de conhecimento e integrações antes de simular.</p>
        @elseif ($project->status === 'review')
            <form wire:submit="simulateCase" class="max-w-xl space-y-3">
                <h3 class="font-semibold text-white">Testar como cliente</h3>
                <div class="flex flex-wrap gap-2" aria-label="Cenários de teste">
                    @foreach ($templateCases as $index => $case)
                        <button type="button" wire:click="loadTemplateCase({{ $index }})" wire:loading.attr="disabled" class="ui-btn ui-btn-sm ui-btn-secondary">{{ $case['label'] }}</button>
                    @endforeach
                </div>
                <label class="block text-sm text-gray-200" for="project-version">Versão do agente de atendimento</label>
                <select id="project-version" wire:model.live="agentVersionId" class="ui-control w-full" required>
                    <option value="">Selecione uma versão</option>
                    @foreach ($versions as $version)
                        <option value="{{ $version->id }}">{{ $version->agent->nome }} · v{{ $version->versao }} · {{ $version->status === 'draft' ? 'rascunho' : 'publicada' }}</option>
                    @endforeach
                </select>
                @error('agentVersionId') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                <label class="block text-sm text-gray-200" for="project-question">Mensagem de teste</label>
                <textarea id="project-question" wire:model.blur="question" class="ui-control w-full" maxlength="2000" required rows="3"></textarea>
                @error('question') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                <label class="block text-sm text-gray-200" for="project-expected">Trecho esperado na resposta</label>
                <input id="project-expected" wire:model.blur="expectedText" class="ui-control w-full" maxlength="200">
                @error('expectedText') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                <label class="flex items-center gap-2 text-sm text-gray-200">
                    <input type="checkbox" wire:model.live="expectedHandoff">
                    Espero encaminhamento humano
                </label>
                <p class="text-sm text-gray-400">A simulação usa o provedor de IA. Ferramentas aparecem como propostas.</p>
                <button type="submit" wire:loading.attr="disabled" class="ui-btn ui-btn-secondary">Simular</button>
            </form>
            @if ($simulation)
                @php($result = $simulation['result'])
                <div class="space-y-2 rounded-xl border border-gray-700 p-4 text-sm text-gray-200" role="status">
                    <p class="font-semibold">{{ $simulation['passed'] ? 'Resultado esperado confirmado' : 'Resultado esperado pendente' }}</p>
                    <p class="whitespace-pre-wrap break-words">{{ $result['ok'] ? $result['mensagem'] : 'O provedor não retornou uma resposta utilizável.' }}</p>
                    <p>Versão {{ $result['versao'] }} · {{ $result['latencia_ms'] }} ms · US$ {{ number_format($simulation['cost_usd'], 6, ',', '.') }}</p>
                    @if ($result['handoff']) <p>Encaminhamento humano solicitado.</p> @endif
                    @if ($result['knowledge_hits'])
                        <p class="font-medium">Fontes consultadas</p>
                        <ul class="list-inside list-disc">
                            @foreach ($result['knowledge_hits'] as $source)
                                <li>{{ $source['titulo'] }} · {{ $source['source_ref'] }}</li>
                            @endforeach
                        </ul>
                    @endif
                    @if ($result['tool_requested']) <p>Ferramenta proposta · {{ $result['tool_requested']['name'] }}</p> @endif
                    @if ($result['delegate_requested']) <p>Delegação proposta · Agente {{ $result['delegate_requested']['agent_id'] }}</p> @endif
                </div>
            @endif
        @endif

        @if ($checklist)
            <h3 class="font-semibold text-white">Checklist de homologação</h3>
            <ul class="space-y-1 text-sm">
                @foreach ($checklist as $label => $ready)
                    <li class="{{ $ready ? 'text-emerald-300' : 'text-amber-300' }}">{{ $ready ? 'Confirmado' : 'Pendente' }} · {{ $label }}</li>
                @endforeach
            </ul>
        @endif

        @if ($health)
            <h3 class="font-semibold text-white">Saúde da operação</h3>
            <ul class="flex flex-wrap gap-3 text-sm">
                @foreach ($health as $name => $check)
                    <li class="{{ $check['healthy'] ? 'text-emerald-300' : 'text-amber-300' }}">{{ $name }} · {{ $check['healthy'] ? 'OK' : 'pendente' }}</li>
                @endforeach
            </ul>
        @endif

        @if ($project->status === 'ready')
            <div class="max-w-xl space-y-3">
                <label class="block text-sm text-gray-200" for="project-channel">Canal do piloto</label>
                <select id="project-channel" wire:model="channelId" class="ui-control w-full">
                    <option value="">Selecione um canal</option>
                    @foreach ($channels as $channel)
                        <option value="{{ $channel->id }}">{{ $channel->nome }} · {{ $channel->status }}</option>
                    @endforeach
                </select>
                <label class="block text-sm text-gray-200" for="project-phone">Número autorizado para o piloto</label>
                <input type="tel" id="project-phone" wire:model="pilotPhone" class="ui-control w-full" maxlength="32" placeholder="+55">
                @error('pilotPhone') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
            </div>
        @elseif ($project->status === 'pilot')
            <p class="text-sm text-gray-300">Para concluir o piloto, confira a entrega de uma resposta do agente aprovado ao contato autorizado.</p>
        @endif
        @if (in_array($project->status, ['ready', 'pilot'], true))
            <label class="flex items-start gap-2 text-sm text-gray-200">
                <input type="checkbox" wire:model="operationalChecks" class="mt-1">
                Confirmei autorização para mensagens, opt-out, encaminhamento humano, logs e plano de rollback.
            </label>
        @endif

        <div class="flex flex-wrap gap-3">
            @if ($project->status === 'draft')
                <button type="button" wire:click="advance('draft')" wire:loading.attr="disabled" class="ui-btn ui-btn-primary">Iniciar revisão</button>
            @elseif ($project->status === 'review' && ($simulation['passed'] ?? false))
                <button type="button" wire:click="advance('review')" wire:loading.attr="disabled" class="ui-btn ui-btn-primary">Aprovar simulação</button>
            @elseif ($project->status === 'tested')
                <button type="button" wire:click="advance('tested')" wire:loading.attr="disabled" class="ui-btn ui-btn-primary">Aprovar homologação</button>
            @elseif ($project->status === 'ready')
                <button type="button" wire:click="advance('ready')" wire:confirm="Habilitar respostas automáticas para o número e canal selecionados?" wire:loading.attr="disabled" class="ui-btn ui-btn-primary">Iniciar piloto</button>
            @elseif ($project->status === 'pilot')
                <button type="button" wire:click="advance('pilot')" wire:confirm="Liberar respostas automáticas aos demais contatos da empresa?" wire:loading.attr="disabled" class="ui-btn ui-btn-primary">Ativar atendimento</button>
            @endif
            @if (in_array($project->status, ['tested', 'ready', 'pilot', 'active'], true))
                <button type="button" wire:click="resetToReview" wire:confirm="Pausar o atendimento automático e voltar à revisão?" wire:loading.attr="disabled" class="ui-btn ui-btn-secondary">Voltar à revisão</button>
            @endif
        </div>
        @if ($metrics)
            <section class="space-y-2 border-t border-gray-800 pt-3">
                <h3 class="font-semibold text-white">Resultados desde {{ $metrics['since']->format('d/m/Y H:i') }}</h3>
                <dl class="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ([
                        'Leads qualificados' => $metrics['qualified'],
                        'Reuniões marcadas' => $metrics['meetings'],
                        'Fluxos concluídos' => $metrics['successful_workflows'],
                        'Falhas de fluxos' => $metrics['failed_workflows'],
                        'Falhas de ferramentas' => $metrics['failed_tools'],
                        'Falhas de agentes' => $metrics['failed_agents'],
                        'Taxa de encaminhamento do agente' => isset($metrics['handoff_rate']) ? number_format($metrics['handoff_rate'], 1, ',', '.') . '%' : 'Sem dados',
                        'Tempo médio até registrar resposta entregue' => isset($metrics['mean_response_seconds']) ? number_format($metrics['mean_response_seconds'], 1, ',', '.') . ' s' : 'Sem dados',
                        'Custo de API da empresa' => 'US$ ' . number_format($metrics['cost'], 4, ',', '.'),
                        'Custo de API por lead qualificado' => isset($metrics['cost_per_qualified']) ? 'US$ ' . number_format($metrics['cost_per_qualified'], 4, ',', '.') : 'Sem dados',
                        'Custo de API por reunião' => isset($metrics['cost_per_meeting']) ? 'US$ ' . number_format($metrics['cost_per_meeting'], 4, ',', '.') : 'Sem dados',
                    ] as $label => $value)
                        <div class="rounded-lg border border-gray-800 p-3">
                            <dt class="text-gray-400">{{ $label }}</dt>
                            <dd class="font-semibold text-white">{{ $value }}</dd>
                        </div>
                    @endforeach
                </dl>
            </section>
        @endif

        <details class="space-y-3 border-t border-gray-800 pt-3" @if ($errors->has('manifest') || $errors->has('manifest.*') || $manifestFeedback) open @endif>
            <summary class="cursor-pointer font-medium text-white">Pacote do projeto</summary>
            <p class="text-sm text-gray-300">O JSON inclui agentes, fluxos e definições de campos. Revise os textos antes de compartilhar.</p>
            <button type="button" wire:click="exportManifest" wire:loading.attr="disabled" class="ui-btn ui-btn-secondary">Baixar pacote JSON</button>
            @if (in_array($project->status, ['draft', 'review'], true))
                <form wire:submit="importManifest" class="max-w-xl space-y-3">
                    <label class="block text-sm text-gray-200" for="project-manifest">Cole o pacote JSON para importar</label>
                    <textarea id="project-manifest" wire:model="manifest" class="ui-control w-full font-mono" rows="4" maxlength="500000" required></textarea>
                    @error('manifest') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                    @error('manifest.*') <p class="ui-error" role="alert">{{ $message }}</p> @enderror
                    <button type="submit" wire:loading.attr="disabled" class="ui-btn ui-btn-secondary">Importar como rascunho</button>
                    @if ($manifestFeedback) <p class="text-sm text-emerald-300" role="status">{{ $manifestFeedback }}</p> @endif
                </form>
            @endif
        </details>
    @endif
</section>
