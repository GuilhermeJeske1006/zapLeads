<?php

namespace App\Livewire\Platform;

use App\Livewire\Concerns\UsesAiBriefing;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\Empresa;
use App\Models\KnowledgeBase;
use App\Models\Tool;
use App\Services\Agents\AgentEngine;
use App\Services\Agents\AgentService;
use App\Services\Operations\AuditLogger;
use App\Services\Operations\RoleAccessService;
use App\Services\Tools\IntegrationHub;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Superadmin Livewire studio for configurable agents per tenant:
 * streamlined 1-click create/publish, AI text/audio agent generation, rename, draft/publish/rollback,
 * auto-syncing agent_tools, shadow-mode simulation, and legacy fallback persona management.
 */
class AgentsManager extends Component
{
    use UsesAiBriefing;

    #[Locked]
    public Empresa $empresa;

    public ?int $selectedAgentId = null;

    public bool $showCreatePanel = false;

    // AI Text/Audio quick agent generator
    #[Locked]
    public bool $aiAgentDraft = false;
    public string $novoTier = 'quality';
    public int $novoMaxCaracteres = 300;
    public bool $novoCatalogo = true;
    public bool $novoHandoff = true;
    public array $novasFerramentas = [];

    public string $aiPersona = '';

    // Create form
    public string $novoNome = '';
    public string $novoTipo = Agent::TIPO_ATENDIMENTO;
    public string $novasInstrucoes = '';
    public string $novoObjetivo = '';
    public string $novoTom = '';

    // Draft editor form
    public string $agentNome = '';
    public string $objetivo = '';
    public string $instrucoes = '';
    public string $tom = '';
    public string $idioma = 'pt_BR';
    public string $tier = 'quality';
    public int $maxCaracteres = 300;
    public bool $catalogo = true;
    public bool $handoff = true;
    /** @var list<string> */
    public array $ferramentas = [];
    /** @var list<int> */
    public array $baseConhecimentoIds = [];
    /** @var list<int> */
    public array $delegadosPermitidos = [];
    public int $maxSteps = 2;
    public int $maxToolCalls = 0;
    public int $maxDelegations = 0;
    public int $maxDelegationDepth = 1;
    public int $timeoutSeconds = 60;

    public string $feedback = '';

    // Shadow-mode sandbox simulator (zero external side effects)
    public string $simMensagem = '';
    public ?int $simVersionId = null;
    /** @var array<string, mixed>|null */
    public ?array $simResultado = null;

    /** Quick starter presets for creating a new agent in seconds. */
    public const PRESETS = [
        'atendimento' => [
            'label' => 'Atendimento Geral',
            'nome' => 'Atendente Digital',
            'tipo' => Agent::TIPO_ATENDIMENTO,
            'objetivo' => 'Responder dúvidas de clientes e encaminhar casos complexos para a equipe.',
            'tom' => 'cordial, claro e objetivo',
            'instrucoes' => 'Atenda com educação e objetividade. Use apenas informações confirmadas pela empresa ou base de conhecimento. Se não souber, transfira para um atendente humano.',
        ],
        'vendas' => [
            'label' => 'Consultor Comercial',
            'nome' => 'Consultor Comercial',
            'tipo' => Agent::TIPO_ATENDIMENTO,
            'objetivo' => 'Entender a necessidade do cliente, apresentar produtos/serviços e conduzir para orçamento ou agendamento.',
            'tom' => 'consultivo, confiante e amigável',
            'instrucoes' => 'Faça perguntas curtas para entender a necessidade do cliente antes de sugerir produtos. Nunca invente preços, estoque ou prazos fora do catálogo.',
        ],
        'qualificacao' => [
            'label' => 'Qualificação / Triagem',
            'nome' => 'Triagem de Leads',
            'tipo' => Agent::TIPO_ATENDIMENTO,
            'objetivo' => 'Coletar perfil, urgência e orçamento do contato antes de transferir para o vendedor.',
            'tom' => 'direto e acolhedor',
            'instrucoes' => 'Faça uma pergunta por vez para qualificar interesse, prazo e região. Assim que tiver as informações essenciais, faça handoff para a equipe comercial.',
        ],
        'especialista' => [
            'label' => 'Especialista Interno',
            'nome' => 'Especialista Técnico',
            'tipo' => Agent::TIPO_ESPECIALISTA,
            'objetivo' => 'Apoiar o agente supervisor consultando sistemas externos e dados técnicos.',
            'tom' => 'preciso e técnico',
            'instrucoes' => 'Consulte as ferramentas autorizadas e devolva um resumo estruturado e factual ao supervisor. Nunca invente dados.',
        ],
    ];

    public function mount(Empresa $empresa): void
    {
        $this->authorizeAdmin();
        $this->empresa = $empresa;
        $this->aiPersona = (string) ($empresa->ai_persona ?? '');
        $first = $this->empresa->agents()->orderBy('id')->first();
        if ($first) {
            $this->selectAgent($first->id);
        } else {
            $this->showCreatePanel = true;
        }
    }

    public function openCreatePanel(): void
    {
        $this->authorizeAdmin();
        $this->showCreatePanel = true;
        $this->resetValidation();
    }

    public function closeCreatePanel(): void
    {
        $this->authorizeAdmin();
        $this->showCreatePanel = false;
        $this->resetValidation();
    }

    public function generateDraftFromBriefing(): void
    {
        $spec = $this->draftFromBriefing('agent');
        if ($spec === null) {
            return;
        }

        $this->showCreatePanel = true;
        $this->aiAgentDraft = true;
        $this->novoNome = $spec['nome'];
        $this->novoTipo = $spec['tipo'];
        $this->novoObjetivo = $spec['objetivo'];
        $this->novoTom = $spec['tom'];
        $this->novasInstrucoes = $spec['instrucoes'];
        $this->novoTier = $spec['tier'];
        $this->novoMaxCaracteres = $spec['max_caracteres'];
        $this->novoCatalogo = $spec['catalogo'];
        $this->novoHandoff = $spec['handoff'];
        $this->novasFerramentas = $spec['ferramentas'];
        $this->feedback = 'Prévia preenchida. Revise os campos e crie o rascunho.';
    }

    public function applyCreatePreset(string $presetKey): void
    {
        $this->authorizeAdmin();
        $preset = self::PRESETS[$presetKey] ?? null;
        if (!$preset) {
            return;
        }

        $this->showCreatePanel = true;
        $this->novoNome = $preset['nome'];
        $this->novoTipo = $preset['tipo'];
        $this->novoObjetivo = $preset['objetivo'];
        $this->novoTom = $preset['tom'];
        $this->novasInstrucoes = $preset['instrucoes'];
        $this->resetValidation();
    }

    public function saveAiPersona(): void
    {
        $this->authorizeAdmin();
        $this->validate([
            'aiPersona' => 'nullable|string|max:2000',
        ]);

        $value = trim($this->aiPersona);
        $this->empresa->update(['ai_persona' => $value !== '' ? $value : null]);
        $this->empresa->refresh();
        $this->aiPersona = (string) ($this->empresa->ai_persona ?? '');

        app(AuditLogger::class)->record(
            action: 'empresa.ai_persona_updated',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'empresa',
            targetId: $this->empresa->id,
        );

        $this->feedback = 'Personalidade da IA (bot legado) salva.';
    }

    public function selectAgent(int $agentId): void
    {
        $agent = $this->empresa->agents()->findOrFail($agentId);
        $this->selectedAgentId = $agent->id;
        $this->showCreatePanel = false;
        $latest = $agent->versions()->orderByDesc('versao')->first();
        $cfg = $latest?->config ?? [];

        $this->agentNome = (string) $agent->nome;
        $this->objetivo = (string) ($cfg['objetivo'] ?? '');
        $this->instrucoes = (string) ($cfg['instrucoes'] ?? '');
        $this->tom = (string) ($cfg['tom'] ?? '');
        $this->idioma = (string) ($cfg['idioma'] ?? 'pt_BR');
        $this->tier = (string) ($cfg['tier'] ?? 'quality');
        $this->maxCaracteres = (int) ($cfg['max_caracteres'] ?? 300);
        $this->catalogo = (bool) ($cfg['catalogo'] ?? true);
        $this->handoff = (bool) ($cfg['handoff'] ?? true);
        // Only what can still be referenced: a paused or deleted tool, base or delegate would make the draft unsaveable.
        $allowed = app(AgentService::class)->allowedReferences($agent);
        $this->ferramentas = array_values(array_intersect(array_map('strval', (array) ($cfg['ferramentas'] ?? [])), $allowed['tools']));
        $this->baseConhecimentoIds = array_values(array_intersect(array_map('intval', (array) ($cfg['base_conhecimento_ids'] ?? [])), $allowed['bases']));
        $this->delegadosPermitidos = array_values(array_intersect(array_map('intval', (array) ($cfg['delegados_permitidos'] ?? [])), $allowed['delegates']));
        $this->maxSteps = (int) ($cfg['limites']['max_steps'] ?? 2);
        $this->maxToolCalls = (int) ($cfg['limites']['max_tool_calls'] ?? 0);
        $this->maxDelegations = (int) ($cfg['limites']['max_delegations'] ?? 0);
        $this->maxDelegationDepth = (int) ($cfg['limites']['max_delegation_depth'] ?? 1);
        $this->timeoutSeconds = (int) ($cfg['limites']['timeout_seconds'] ?? 60);
        $this->simVersionId = $agent->published_version_id ?: $latest?->id;
        $this->simResultado = null;
        $this->resetValidation();
    }

    public function toggleEngine(): void
    {
        $this->authorizeAdmin();
        $next = !(bool) $this->empresa->agent_engine_ativo;
        if ($next && !config('agents.engine_enabled')) {
            $this->feedback = 'Motor indisponível na plataforma. A empresa permanece no bot legado.';

            return;
        }
        $this->empresa->update(['agent_engine_ativo' => $next]);
        $this->empresa->refresh();

        app(AuditLogger::class)->record(
            action: $next ? 'agent_engine.tenant_enabled' : 'agent_engine.tenant_disabled',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'empresa',
            targetId: $this->empresa->id,
        );

        $this->feedback = $next ? 'Motor de agentes ativado para esta empresa.' : 'Motor de agentes desativado (bot legado ativo).';
    }

    public function toggleProspectingAdapter(): void
    {
        $this->authorizeAdmin();
        $next = !(bool) $this->empresa->agent_prospecting_ativo;
        $this->empresa->update(['agent_prospecting_ativo' => $next]);
        $this->empresa->refresh();

        app(AuditLogger::class)->record(
            action: $next ? 'agent_prospecting.tenant_enabled' : 'agent_prospecting.tenant_disabled',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'empresa',
            targetId: $this->empresa->id,
        );

        $this->feedback = $next
            ? 'Adaptador de prospecção ativado para esta empresa (requer AGENT_PROSPECTING_ENABLED=true).'
            : 'Adaptador de prospecção desativado (fluxo legado ativo).';
    }

    public function createFromLegacy(): void
    {
        $this->authorizeAdmin();
        $agent = app(AgentService::class)->createFromLegacy($this->empresa);
        $this->selectAgent($agent->id);
        $this->feedback = "Agente '{$agent->nome}' criado a partir da persona legada.";
    }

    public function createAgent(): void
    {
        $this->createAgentInternal(publishNow: false);
    }

    /** 1-click flow: creates the agent, links default knowledge base if available, and publishes immediately. */
    public function createAndPublishAgent(): void
    {
        $this->createAgentInternal(publishNow: true);
    }

    public function saveDraft(): void
    {
        $this->authorizeAdmin();
        $agent = $this->selectedAgent();
        if (!$agent) {
            return;
        }

        $version = $this->persistDraft($agent);
        if (!$version) {
            return;
        }

        $this->simVersionId = $version->id;
        $this->feedback = "Rascunho v{$version->versao} salvo.";
    }

    /** 1-click flow: saves current edits as a draft and publishes immediately without extra clicks. */
    public function saveAndPublish(): void
    {
        $this->authorizeAdmin();
        $agent = $this->selectedAgent();
        if (!$agent) {
            return;
        }

        $draft = $this->persistDraft($agent);
        if (!$draft) {
            return;
        }

        try {
            $version = app(AgentService::class)->publish($agent->fresh());
        } catch (InvalidArgumentException $e) {
            $this->addError('instrucoes', $e->getMessage());

            return;
        }

        app(AuditLogger::class)->record(
            action: 'agent.version_published',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'agent',
            targetId: $agent->id,
            context: ['versao' => $version->versao],
        );

        $this->simVersionId = $version->id;
        $this->feedback = "Alterações salvas e versão v{$version->versao} publicada!";
    }

    public function publish(): void
    {
        $this->authorizeAdmin();
        $agent = $this->selectedAgent();
        if (!$agent) {
            return;
        }

        try {
            $version = app(AgentService::class)->publish($agent);
        } catch (InvalidArgumentException $e) {
            $this->addError('instrucoes', $e->getMessage());

            return;
        }

        app(AuditLogger::class)->record(
            action: 'agent.version_published',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'agent',
            targetId: $agent->id,
            context: ['versao' => $version->versao],
        );

        $this->simVersionId = $version->id;
        $this->feedback = "Versão v{$version->versao} publicada.";
    }

    public function rollback(int $versao): void
    {
        $this->authorizeAdmin();
        $agent = $this->selectedAgent();
        if (!$agent) {
            return;
        }

        try {
            $version = app(AgentService::class)->rollback($agent, $versao);
        } catch (InvalidArgumentException $e) {
            $this->addError('instrucoes', $e->getMessage());

            return;
        }

        app(AuditLogger::class)->record(
            action: 'agent.version_rolled_back',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'agent',
            targetId: $agent->id,
            context: ['versao' => $version->versao],
        );

        $this->selectAgent($agent->id);
        $this->feedback = "Rollback aplicado para v{$version->versao}.";
    }

    public function toggleActive(int $agentId): void
    {
        $this->authorizeAdmin();
        $agent = $this->empresa->agents()->findOrFail($agentId);
        $agent->update(['ativo' => !$agent->ativo]);
        $this->feedback = $agent->ativo ? "Agente '{$agent->nome}' ativado." : "Agente '{$agent->nome}' desativado.";
    }

    /** Fills the editor with the AI's version of the selected agent. Nothing is saved until "Salvar". */
    public function reviseAgentWithAi(): void
    {
        $this->authorizeAdmin();
        $agent = $this->selectedAgent();
        if (!$agent) {
            return;
        }

        $spec = $this->revisionFromBriefing('agent', [
            'nome' => $this->agentNome,
            'tipo' => $agent->tipo,
            'objetivo' => $this->objetivo,
            'tom' => $this->tom,
            'instrucoes' => $this->instrucoes,
            'tier' => $this->tier,
            'catalogo' => $this->catalogo,
            'handoff' => $this->handoff,
            'max_caracteres' => $this->maxCaracteres,
        ]);
        if ($spec === null) {
            return;
        }

        $this->agentNome = $spec['nome'];
        $this->objetivo = $spec['objetivo'];
        $this->tom = $spec['tom'];
        $this->instrucoes = $spec['instrucoes'];
        $this->tier = $spec['tier'];
        $this->maxCaracteres = $spec['max_caracteres'];
        $this->catalogo = $spec['catalogo'];
        $this->handoff = $spec['handoff'];
        $this->feedback = 'A IA ajustou o editor. Revise os campos e clique em Salvar Rascunho ou Salvar e Publicar.';
    }

    public function deleteAgent(int $agentId): void
    {
        $this->authorizeAdmin();
        $this->resetErrorBag('acao');
        $agent = $this->empresa->agents()->findOrFail($agentId);
        $nome = $agent->nome;

        try {
            app(AgentService::class)->delete($agent);
        } catch (InvalidArgumentException $e) {
            $this->addError('acao', $e->getMessage());

            return;
        }

        app(AuditLogger::class)->record(
            action: 'agent.deleted',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'agent',
            targetId: $agentId,
            context: ['nome' => $nome],
        );

        $next = $this->empresa->agents()->orderBy('id')->first();
        if ($next) {
            $this->selectAgent($next->id);
        } else {
            $this->selectedAgentId = null;
            $this->showCreatePanel = true;
        }
        $this->feedback = "Agente '{$nome}' excluído.";
    }

    public function simulateSelected(): void
    {
        $this->authorizeAdmin();
        $agent = $this->selectedAgent();
        if (!$agent) {
            return;
        }

        try {
            $this->simResultado = app(AgentEngine::class)->simulate(
                empresa: $this->empresa,
                agent: $agent,
                incomingText: $this->simMensagem,
                versionId: $this->simVersionId ?: null,
            );
        } catch (InvalidArgumentException $e) {
            $this->addError('simMensagem', $e->getMessage());
            $this->simResultado = null;
        }
    }

    private function createAgentInternal(bool $publishNow): void
    {
        $this->authorizeAdmin();
        $publishNow = $publishNow && !$this->aiAgentDraft;
        $this->validate([
            'novoNome' => 'required|string|max:80',
            'novoTipo' => 'required|in:' . Agent::TIPO_ATENDIMENTO . ',' . Agent::TIPO_PROSPECCAO . ',' . Agent::TIPO_ESPECIALISTA,
            'novasInstrucoes' => 'required|string|max:4000',
            'novoObjetivo' => 'nullable|string|max:300',
            'novoTom' => 'nullable|string|max:120',
        ]);

        $defaultBases = KnowledgeBase::where('empresa_id', $this->empresa->id)
            ->where('ativo', true)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $config = array_filter([
            'objetivo' => trim($this->novoObjetivo),
            'tom' => trim($this->novoTom),
            'instrucoes' => trim($this->novasInstrucoes),
            'base_conhecimento_ids' => $defaultBases,
        ], fn ($v) => $v !== '' && $v !== null);

        if ($this->aiAgentDraft) {
            $this->validate([
                'novoTier' => 'required|in:quality,fast',
                'novoMaxCaracteres' => 'required|integer|min:80|max:1000',
                'novasFerramentas' => 'array|list',
                'novasFerramentas.*' => 'string|distinct',
            ]);
            $config += [
                'tier' => $this->novoTier,
                'max_caracteres' => $this->novoMaxCaracteres,
                'catalogo' => $this->novoCatalogo,
                'handoff' => $this->novoHandoff,
                'ferramentas' => $this->novasFerramentas,
            ];
            if ($this->novasFerramentas !== []) {
                $config['limites'] = ['max_steps' => 2, 'max_tool_calls' => 2];
            }
        }

        try {
            $service = app(AgentService::class);
            $agent = DB::transaction(function () use ($service, $config) {
                $agent = $service->create($this->empresa, $this->novoNome, $config, $this->novoTipo);
                if (!empty($config['ferramentas'])) {
                    $this->syncAgentTools($agent, $config['ferramentas']);
                }

                return $agent;
            });

            if ($publishNow) {
                $version = $service->publish($agent);
                app(AuditLogger::class)->record(
                    action: 'agent.version_published',
                    actor: auth()->user(),
                    empresa: $this->empresa,
                    targetType: 'agent',
                    targetId: $agent->id,
                    context: ['versao' => $version->versao],
                );
            }
        } catch (InvalidArgumentException $e) {
            $this->addError('novoNome', $e->getMessage());

            return;
        }

        $this->reset('novoNome', 'novasInstrucoes', 'novoObjetivo', 'novoTom', 'novoTier', 'novoMaxCaracteres',
            'novoCatalogo', 'novoHandoff', 'novasFerramentas', 'aiAgentDraft', 'aiBriefing');
        $this->novoTipo = Agent::TIPO_ATENDIMENTO;
        $this->selectAgent($agent->id);
        $this->feedback = $publishNow
            ? "Agente '{$agent->nome}' criado e publicado!"
            : "Agente '{$agent->nome}' criado em rascunho.";
    }

    private function persistDraft(Agent $agent): ?\App\Models\AgentVersion
    {
        $cleanName = trim($this->agentNome);
        if ($cleanName !== '' && $cleanName !== $agent->nome) {
            try {
                $agent = app(AgentService::class)->rename($agent, $cleanName);
                $this->agentNome = $agent->nome;
            } catch (InvalidArgumentException $e) {
                $this->addError('agentNome', $e->getMessage());

                return null;
            }
        }

        $selectedTools = array_values(array_filter(array_map('strval', $this->ferramentas)));
        $selectedDelegates = array_values(array_map('intval', $this->delegadosPermitidos));

        // Guard against silent misconfiguration: checking tools/delegates with 0 limit would never run them.
        if ($selectedTools !== [] && $this->maxToolCalls === 0) {
            $this->maxToolCalls = 2;
        }
        if ($selectedDelegates !== [] && $this->maxDelegations === 0) {
            $this->maxDelegations = 1;
        }
        if (($this->maxToolCalls > 0 || $this->maxDelegations > 0) && $this->maxSteps < 2) {
            $this->maxSteps = 2;
        }

        try {
            $version = app(AgentService::class)->saveDraft($agent, [
                'objetivo' => $this->objetivo,
                'instrucoes' => $this->instrucoes,
                'tom' => $this->tom,
                'idioma' => $this->idioma ?: null,
                'tier' => $this->tier,
                'max_caracteres' => $this->maxCaracteres,
                'catalogo' => $this->catalogo,
                'handoff' => $this->handoff,
                'ferramentas' => $selectedTools,
                'base_conhecimento_ids' => array_values(array_map('intval', $this->baseConhecimentoIds)),
                'delegados_permitidos' => $selectedDelegates,
                'limites' => [
                    'max_steps' => $this->maxSteps,
                    'max_tool_calls' => $this->maxToolCalls,
                    'timeout_seconds' => $this->timeoutSeconds,
                    'max_delegations' => $this->maxDelegations,
                    'max_delegation_depth' => $this->maxDelegationDepth,
                ],
            ]);
        } catch (InvalidArgumentException $e) {
            $this->addError('instrucoes', $e->getMessage());

            return null;
        }

        $this->syncAgentTools($agent, $selectedTools);

        return $version;
    }

    /**
     * Synchronizes checked tools in the agent editor with the tenant-isolated agent_tools pivot table,
     * so checking a tool in AgentsManager immediately authorizes it for ToolExecutor and AgentEngine.
     *
     * @param list<string> $selectedToolNames
     */
    private function syncAgentTools(Agent $agent, array $selectedToolNames): void
    {
        $hub = app(IntegrationHub::class);
        $tenantTools = Tool::where('empresa_id', $this->empresa->id)->where('ativo', true)->get();

        foreach ($tenantTools as $tool) {
            if (in_array($tool->name, $selectedToolNames, true)) {
                $hub->attachToAgent($agent, $tool);
            } else {
                $hub->detachFromAgent($agent, $tool);
            }
        }
    }

    private function selectedAgent(): ?Agent
    {
        return $this->selectedAgentId
            ? $this->empresa->agents()->find($this->selectedAgentId)
            : null;
    }

    private function authorizeAdmin(): void
    {
        abort_unless(app(RoleAccessService::class)->isSuperAdmin(auth()->user()), 403);
    }

    public function render()
    {
        $this->authorizeAdmin();
        $agents = $this->empresa->agents()->orderBy('id')->get();
        // Conversations each bot holds right now (active in the last 7 days), so a bot paused with chats open is noticed.
        $openChats = \App\Models\Conversation::where('empresa_id', $this->empresa->id)
            ->whereNotNull('agent_id')->where('last_message_at', '>=', now()->subDays(7))->where('status', '!=', 'blocked')
            ->selectRaw('agent_id, count(*) as total')->groupBy('agent_id')->pluck('total', 'agent_id');
        $selected = $this->selectedAgent();
        $versions = $selected
            ? $selected->versions()->orderByDesc('versao')->get()
            : collect();

        return view('livewire.platform.agents-manager', [
            'canAdmin' => true,
            'globalEnabled' => (bool) config('agents.engine_enabled'),
            'prospectingGlobalEnabled' => (bool) config('agents.prospecting_enabled'),
            'presets' => self::PRESETS,
            'agents' => $agents,
            'openChats' => $openChats,
            'selected' => $selected,
            'versions' => $versions,
            'availableTools' => Tool::where('empresa_id', $this->empresa->id)->where('ativo', true)->orderBy('name')->get(),
            'availableBases' => KnowledgeBase::where('empresa_id', $this->empresa->id)->where('ativo', true)->orderBy('nome')->get(),
            'availableDelegates' => $agents->when($selected, fn ($c) => $c->where('id', '!=', $selected->id))->where('ativo', true),
            'recentRuns' => $selected
                ? AgentRun::where('empresa_id', $this->empresa->id)
                    ->where('agent_id', $selected->id)
                    ->latest('id')
                    ->limit(10)
                    ->get()
                : collect(),
        ]);
    }
}
