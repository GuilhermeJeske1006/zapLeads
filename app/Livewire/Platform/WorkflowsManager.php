<?php

namespace App\Livewire\Platform;

use App\Livewire\Concerns\UsesAiBriefing;
use App\Models\Agent;
use App\Models\Empresa;
use App\Models\ToolRun;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Services\Operations\AuditLogger;
use App\Services\Operations\RoleAccessService;
use App\Services\Tools\LogRedactor;
use App\Services\Workflows\WorkflowEngine;
use App\Services\Workflows\WorkflowService;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Superadmin Livewire CRUD for versioned workflows per tenant: create, edit draft, publish immutable version,
 * rollback, and cancel pending/waiting workflow runs.
 */
class WorkflowsManager extends Component
{
    use UsesAiBriefing;

    #[Locked]
    public Empresa $empresa;

    public ?int $selectedWorkflowId = null;

    #[Locked]
    public ?int $inspectedRunId = null;
    public string $workflowNome = '';
    public string $workflowDescricao = '';
    public string $workflowTrigger = '';

    // Create form
    public string $novoNome = '';
    public string $novoTrigger = 'message.received';
    public string $novaDefinicaoJson = '{"entry_step":"inicio","steps":{"inicio":{"type":"end"}}}';

    // Draft editor
    public string $definicaoJson = '';
    #[Locked]
    public int $editorRevision = 0;

    #[Locked]
    public bool $editorFromPreset = false;

    public string $manualStateJson = '{}';
    public string $feedback = '';

    public function mount(Empresa $empresa): void
    {
        $this->authorizeAdmin();
        $this->empresa = $empresa;
        $first = Workflow::where('empresa_id', $this->empresa->id)->orderBy('id')->first();
        if ($first) {
            $this->selectWorkflow($first->id);
        }
    }

    public function selectWorkflow(int $workflowId): void
    {
        $this->authorizeAdmin();
        $workflow = Workflow::where('empresa_id', $this->empresa->id)->findOrFail($workflowId);
        $this->selectedWorkflowId = $workflow->id;
        $this->workflowNome = $workflow->nome;
        $this->workflowDescricao = (string) $workflow->descricao;
        $this->workflowTrigger = $workflow->trigger_type;
        $latest = $workflow->versions()->where('status', 'draft')->latest('versao')->first()
            ?? $workflow->publishedVersion()
            ?? $workflow->versions()->latest('versao')->first();
        $this->definicaoJson = (string) json_encode($latest?->definition ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        $this->editorFromPreset = false;
        $this->resetErrorBag(['definicaoJson', 'workflowNome', 'workflowDescricao', 'workflowTrigger']);
        $this->editorRevision++;
    }

    public function saveWorkflowDetails(): void
    {
        $this->authorizeAdmin();
        $workflow = $this->selectedWorkflow();
        abort_unless($workflow, 404);

        $this->workflowNome = trim($this->workflowNome);
        $data = $this->validate([
            'workflowNome' => ['required', 'string', 'max:100'],
            'workflowDescricao' => ['nullable', 'string', 'max:1000'],
            'workflowTrigger' => ['required', Rule::in(Workflow::TRIGGERS)],
        ]);

        $descricao = trim($data['workflowDescricao']);
        $workflow->update([
            'nome' => $data['workflowNome'],
            'descricao' => $descricao === '' ? null : $descricao,
            'trigger_type' => $data['workflowTrigger'],
        ]);
        $this->feedback = 'Dados do fluxo atualizados.';
    }

    public function generateWorkflowDraft(): void
    {
        $draft = $this->draftFromBriefing('workflow');
        if ($draft === null) {
            return;
        }

        $this->novoNome = $draft['name'];
        $this->novoTrigger = $draft['trigger'];
        $this->novaDefinicaoJson = $draft['definition_json'];
        $this->feedback = 'Prévia preenchida. Revise os passos e crie o rascunho para abrir o editor visual.';
    }

    /** Fills the editor with the AI's version of the selected workflow. Nothing is saved until the person saves. */
    public function reviseWorkflowWithAi(): void
    {
        $this->authorizeAdmin();
        $workflow = $this->selectedWorkflow();
        if (!$workflow) {
            return;
        }

        $definition = json_decode($this->definicaoJson, true);
        $draft = $this->revisionFromBriefing('workflow', [
            'name' => $this->workflowNome,
            'trigger' => $this->workflowTrigger,
            'definition_json' => is_array($definition) ? json_encode($definition, JSON_UNESCAPED_UNICODE) : $this->definicaoJson,
        ]);
        if ($draft === null) {
            return;
        }

        $this->workflowNome = $draft['name'];
        $this->workflowTrigger = $draft['trigger'];
        $this->definicaoJson = $draft['definition_json'];
        $this->editorFromPreset = true;
        $this->resetErrorBag('definicaoJson');
        $this->editorRevision++;
        $this->feedback = 'A IA ajustou o fluxo no editor. Revise os passos, salve o rascunho e, se mudou nome ou gatilho, salve os dados do fluxo.';
    }

    public function deleteWorkflow(int $workflowId): void
    {
        $this->authorizeAdmin();
        $this->resetErrorBag('acao');
        $workflow = Workflow::where('empresa_id', $this->empresa->id)->findOrFail($workflowId);
        $nome = $workflow->nome;

        try {
            app(WorkflowService::class)->delete($workflow);
        } catch (InvalidArgumentException $e) {
            $this->addError('acao', $e->getMessage());

            return;
        }

        app(AuditLogger::class)->record(
            action: 'workflow.deleted',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'workflow',
            targetId: $workflowId,
            context: ['nome' => $nome],
        );

        $this->inspectedRunId = null;
        $next = Workflow::where('empresa_id', $this->empresa->id)->orderBy('id')->first();
        if ($next) {
            $this->selectWorkflow($next->id);
        } else {
            $this->selectedWorkflowId = null;
            $this->definicaoJson = '';
            $this->editorRevision++;
        }
        $this->feedback = "Workflow '{$nome}' excluído.";
    }

    public function createWorkflow(): void
    {
        $this->authorizeAdmin();
        $definition = json_decode($this->novaDefinicaoJson, true);
        if (!is_array($definition)) {
            $this->addError('novaDefinicaoJson', 'Definição JSON inválida.');

            return;
        }

        try {
            $workflow = app(WorkflowService::class)->create($this->empresa, $this->novoNome, $definition, $this->novoTrigger);
        } catch (\TypeError) {
            $this->addError('novaDefinicaoJson', 'Revise os tipos dos campos na definição do fluxo.');

            return;
        } catch (InvalidArgumentException $e) {
            $this->addError('novoNome', $e->getMessage());

            return;
        }

        $this->reset('novoNome', 'novoTrigger', 'novaDefinicaoJson', 'aiBriefing');
        $this->selectWorkflow($workflow->id);
        $this->feedback = "Workflow '{$workflow->nome}' criado em rascunho.";
    }

    public function saveDraft(): bool
    {
        $this->authorizeAdmin();
        $workflow = $this->selectedWorkflow();
        if (!$workflow) {
            return false;
        }

        $this->resetErrorBag('definicaoJson');
        $definition = json_decode($this->definicaoJson, true);
        if (!is_array($definition)) {
            $this->addError('definicaoJson', 'Definição JSON inválida.');

            return false;
        }

        try {
            $version = app(WorkflowService::class)->saveDraft($workflow, $definition);
        } catch (InvalidArgumentException $e) {
            $this->addError('definicaoJson', $e->getMessage());

            return false;
        }

        $this->feedback = "Rascunho v{$version->versao} salvo.";
        $this->editorFromPreset = false;

        return true;
    }

    public function publish(): void
    {
        $this->authorizeAdmin();
        $workflow = $this->selectedWorkflow();
        if (!$workflow) {
            return;
        }

        try {
            $version = app(WorkflowService::class)->publish($workflow);
        } catch (InvalidArgumentException $e) {
            $this->addError('definicaoJson', $e->getMessage());

            return;
        }

        app(AuditLogger::class)->record(
            action: 'workflow.version_published',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'workflow',
            targetId: $workflow->id,
            context: ['versao' => $version->versao],
        );

        $this->feedback = "Workflow v{$version->versao} publicado.";
    }

    public function rollback(int $versao): void
    {
        $this->authorizeAdmin();
        $workflow = $this->selectedWorkflow();
        if (!$workflow) {
            return;
        }

        try {
            $version = app(WorkflowService::class)->rollback($workflow, $versao);
        } catch (InvalidArgumentException $e) {
            $this->addError('definicaoJson', $e->getMessage());

            return;
        }

        $this->selectWorkflow($workflow->id);
        $this->feedback = "Rollback de workflow aplicado para v{$version->versao}.";
    }

    public function toggleWorkflow(int $workflowId): void
    {
        $this->authorizeAdmin();
        $workflow = Workflow::where('empresa_id', $this->empresa->id)->findOrFail($workflowId);
        $workflow->update(['ativo' => !$workflow->ativo]);
        $this->feedback = $workflow->ativo ? "Workflow '{$workflow->nome}' ativado." : "Workflow '{$workflow->nome}' pausado.";
    }

    public function applyPreset(string $preset): void
    {
        $this->authorizeAdmin();
        $templates = [
            'handoff' => [
                'entry_step' => 'verificar_urgencia',
                'steps' => [
                    'verificar_urgencia' => [
                        'type' => 'condition',
                        'field' => 'message',
                        'op' => 'contains',
                        'value' => 'cancelar',
                        'then' => 'transferir',
                        'else' => 'fim',
                    ],
                    'transferir' => ['type' => 'handoff', 'motivo' => 'Solicitação urgente do cliente'],
                    'fim' => ['type' => 'end'],
                ],
            ],
            'espera' => [
                'entry_step' => 'registrar',
                'steps' => [
                    'registrar' => ['type' => 'action', 'action' => 'log_note', 'params' => ['note' => 'Fluxo iniciado'], 'next' => 'aguardar'],
                    'aguardar' => ['type' => 'wait', 'minutes' => 1440, 'next' => 'fim'],
                    'fim' => ['type' => 'end'],
                ],
            ],
            'aprovacao' => [
                'entry_step' => 'pedir_aprovacao',
                'steps' => [
                    'pedir_aprovacao' => ['type' => 'approval', 'prompt' => 'Confirmar liberação comercial?', 'next' => 'concluir'],
                    'concluir' => ['type' => 'action', 'action' => 'log_note', 'params' => ['note' => 'Aprovado pela equipe'], 'next' => 'fim'],
                    'fim' => ['type' => 'end'],
                ],
            ],
            'tool_externa' => [
                'entry_step' => 'consultar_api',
                'steps' => [
                    'consultar_api' => [
                        'type' => 'tool',
                        'tool' => 'consultar_estoque',
                        'input_map' => ['codigo' => 'state.codigo'],
                        'save_to' => 'api_retorno',
                        'next' => 'checar_retorno',
                        'on_error' => 'transferir_erro',
                    ],
                    'checar_retorno' => [
                        'type' => 'condition',
                        'field' => 'api_retorno.ok',
                        'op' => 'eq',
                        'value' => true,
                        'then' => 'fim',
                        'else' => 'transferir_erro',
                    ],
                    'transferir_erro' => ['type' => 'handoff', 'motivo' => 'Falha ao consultar integração externa'],
                    'fim' => ['type' => 'end'],
                ],
            ],
        ];

        if (!isset($templates[$preset])) {
            return;
        }

        $json = (string) json_encode($templates[$preset], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        if ($this->selectedWorkflowId) {
            $this->definicaoJson = $json;
            $this->editorFromPreset = true;
            $this->resetErrorBag('definicaoJson');
            $this->editorRevision++;
        } else {
            $this->novaDefinicaoJson = $json;
        }
        $this->feedback = "Modelo '{$preset}' preenchido no editor (salve o rascunho para persistir).";
    }

    public function startManualRun(): void
    {
        $this->authorizeAdmin();
        $workflow = $this->selectedWorkflow();
        if (!$workflow) {
            return;
        }

        $state = json_decode($this->manualStateJson, true);
        if (!is_array($state)) {
            $this->addError('manualStateJson', 'Estado inicial JSON inválido.');

            return;
        }

        try {
            $run = app(WorkflowEngine::class)->start($this->empresa, $workflow, $state);
        } catch (InvalidArgumentException $e) {
            $this->addError('manualStateJson', $e->getMessage());

            return;
        }

        app(AuditLogger::class)->record(
            action: 'workflow.manual_run_started',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'workflow_run',
            targetId: $run->id,
            context: ['workflow_id' => $workflow->id, 'status' => $run->status],
        );

        $this->feedback = "Execução manual #{$run->id} iniciada (status: {$run->status}).";
    }

    public function approveRun(int $runId): void
    {
        $this->authorizeAdmin();
        $run = WorkflowRun::where('empresa_id', $this->empresa->id)->findOrFail($runId);
        if ($run->status !== WorkflowRun::STATUS_WAITING_APPROVAL) {
            $this->addError('feedback', "Execução #{$run->id} não está aguardando aprovação.");

            return;
        }

        $resumed = app(WorkflowEngine::class)->resume($run, [
            'approved_by_user_id' => auth()->id(),
            'approved_at' => now()->toIso8601String(),
        ]);

        app(AuditLogger::class)->record(
            action: 'workflow.run_approved',
            actor: auth()->user(),
            empresa: $this->empresa,
            targetType: 'workflow_run',
            targetId: $resumed->id,
            context: ['status' => $resumed->status],
        );

        $this->feedback = "Execução #{$resumed->id} aprovada e retomada (status: {$resumed->status}).";
    }

    public function cancelRun(int $runId): void
    {
        $this->authorizeAdmin();
        $run = WorkflowRun::where('empresa_id', $this->empresa->id)->findOrFail($runId);
        app(WorkflowEngine::class)->cancel($run, 'Cancelado no painel');
        $this->feedback = "Execução #{$run->id} cancelada.";
    }

    private function selectedWorkflow(): ?Workflow
    {
        return $this->selectedWorkflowId
            ? Workflow::where('empresa_id', $this->empresa->id)->find($this->selectedWorkflowId)
            : null;
    }

    private function authorizeAdmin(): void
    {
        abort_unless(app(RoleAccessService::class)->isSuperAdmin(auth()->user()), 403);
    }

    public function inspectRun(int $runId): void
    {
        $this->authorizeAdmin();
        $run = WorkflowRun::where('empresa_id', $this->empresa->id)->find($runId);
        abort_unless($run, 404);
        $this->inspectedRunId = $this->inspectedRunId === $run->id ? null : $run->id;
    }

    public function render()
    {
        $this->authorizeAdmin();
        $workflows = Workflow::where('empresa_id', $this->empresa->id)->orderBy('id')->get();
        $selected = $this->selectedWorkflow();

        $run = $this->inspectedRunId
            ? WorkflowRun::where('empresa_id', $this->empresa->id)->find($this->inspectedRunId)
            : null;
        $toolIds = collect($run?->checkpoints ?? [])->pluck('tool_run_id')->filter();
        $tools = $toolIds->isEmpty() ? collect() : ToolRun::where('empresa_id', $this->empresa->id)
            ->whereIn('id', $toolIds)->get()->keyBy('id')->map(fn (ToolRun $tool) => [
                'name' => $tool->tool_name,
                'error' => LogRedactor::redactPii($tool->erro),
                'input' => LogRedactor::redactPii($tool->input_redacted),
                'output' => LogRedactor::redactPii($tool->output_redacted),
            ]);

        return view('livewire.platform.workflows-manager', [
            'inspectedRun' => $run,
            'inspectedError' => LogRedactor::redactPii($run?->erro),
            'inspectedTools' => $tools,
            'canAdmin' => true,
            'workflowsEnabled' => (bool) config('agents.workflows_enabled'),
            'workflows' => $workflows,
            'selected' => $selected,
            'agents' => $selected ? Agent::where('empresa_id', $this->empresa->id)->orderBy('nome')
                ->get(['id', 'nome', 'ativo', 'published_version_id']) : collect(),
            'versions' => $selected ? $selected->versions()->orderByDesc('versao')->get() : collect(),
            'runs' => WorkflowRun::where('empresa_id', $this->empresa->id)->latest('id')->limit(15)->get(),
        ]);
    }
}
