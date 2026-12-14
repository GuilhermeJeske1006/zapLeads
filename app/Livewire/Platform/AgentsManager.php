<?php

namespace App\Livewire\Platform;

use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\AgentVersion;
use App\Models\Empresa;
use App\Models\KnowledgeBase;
use App\Models\Tool;
use App\Services\Agents\AgentEngine;
use App\Services\Agents\AgentService;
use App\Services\Operations\AuditLogger;
use App\Services\Operations\RoleAccessService;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Superadmin Livewire CRUD for configurable agents per tenant: create, edit drafts, publish immutable versions,
 * rollback to archived versions, edit legacy AI persona, and toggle per-tenant engine flags.
 */
class AgentsManager extends Component
{
    #[Locked]
    public Empresa $empresa;

    public ?int $selectedAgentId = null;

    // Legacy AI persona (fallback bot)
    public string $aiPersona = '';

    // Create form
    public string $novoNome = '';
    public string $novoTipo = Agent::TIPO_ATENDIMENTO;
    public string $novasInstrucoes = '';

    // Draft editor form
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

    public function mount(Empresa $empresa): void
    {
        $this->authorizeAdmin();
        $this->empresa = $empresa;
        $this->aiPersona = (string) ($empresa->ai_persona ?? '');
        $first = $this->empresa->agents()->orderBy('id')->first();
        if ($first) {
            $this->selectAgent($first->id);
        }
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
        $latest = $agent->versions()->orderByDesc('versao')->first();
        $cfg = $latest?->config ?? [];

        $this->objetivo = (string) ($cfg['objetivo'] ?? '');
        $this->instrucoes = (string) ($cfg['instrucoes'] ?? '');
        $this->tom = (string) ($cfg['tom'] ?? '');
        $this->idioma = (string) ($cfg['idioma'] ?? 'pt_BR');
        $this->tier = (string) ($cfg['tier'] ?? 'quality');
        $this->maxCaracteres = (int) ($cfg['max_caracteres'] ?? 300);
        $this->catalogo = (bool) ($cfg['catalogo'] ?? true);
        $this->handoff = (bool) ($cfg['handoff'] ?? true);
        $this->ferramentas = array_values(array_map('strval', (array) ($cfg['ferramentas'] ?? [])));
        $this->baseConhecimentoIds = array_values(array_map('intval', (array) ($cfg['base_conhecimento_ids'] ?? [])));
        $this->delegadosPermitidos = array_values(array_map('intval', (array) ($cfg['delegados_permitidos'] ?? [])));
        $this->maxSteps = (int) ($cfg['limites']['max_steps'] ?? 2);
        $this->maxToolCalls = (int) ($cfg['limites']['max_tool_calls'] ?? 0);
        $this->maxDelegations = (int) ($cfg['limites']['max_delegations'] ?? 0);
        $this->maxDelegationDepth = (int) ($cfg['limites']['max_delegation_depth'] ?? 1);
        $this->timeoutSeconds = (int) ($cfg['limites']['timeout_seconds'] ?? 60);
        $this->simVersionId = $agent->published_version_id ?: $latest?->id;
        $this->simResultado = null;
    }

    public function toggleEngine(): void
    {
        $this->authorizeAdmin();
        $next = !(bool) $this->empresa->agent_engine_ativo;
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
        $this->authorizeAdmin();
        $this->validate([
            'novoNome' => 'required|string|max:80',
            'novoTipo' => 'required|in:' . Agent::TIPO_ATENDIMENTO . ',' . Agent::TIPO_PROSPECCAO . ',' . Agent::TIPO_ESPECIALISTA,
            'novasInstrucoes' => 'required|string|max:4000',
        ]);

        try {
            $agent = app(AgentService::class)->create($this->empresa, $this->novoNome, [
                'instrucoes' => $this->novasInstrucoes,
            ], $this->novoTipo);
        } catch (InvalidArgumentException $e) {
            $this->addError('novoNome', $e->getMessage());

            return;
        }

        $this->reset('novoNome', 'novasInstrucoes');
        $this->novoTipo = Agent::TIPO_ATENDIMENTO;
        $this->selectAgent($agent->id);
        $this->feedback = "Agente '{$agent->nome}' criado em rascunho.";
    }

    public function saveDraft(): void
    {
        $this->authorizeAdmin();
        $agent = $this->selectedAgent();
        if (!$agent) {
            return;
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
                'ferramentas' => array_values(array_filter(array_map('strval', $this->ferramentas))),
                'base_conhecimento_ids' => array_values(array_map('intval', $this->baseConhecimentoIds)),
                'delegados_permitidos' => array_values(array_map('intval', $this->delegadosPermitidos)),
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

            return;
        }

        $this->feedback = "Rascunho v{$version->versao} salvo.";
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
        $selected = $this->selectedAgent();
        $versions = $selected
            ? $selected->versions()->orderByDesc('versao')->get()
            : collect();

        return view('livewire.platform.agents-manager', [
            'canAdmin' => true,
            'globalEnabled' => (bool) config('agents.engine_enabled'),
            'prospectingGlobalEnabled' => (bool) config('agents.prospecting_enabled'),
            'agents' => $agents,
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
