<?php

namespace App\Livewire\Platform;

use App\Models\Empresa;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Services\Operations\AuditLogger;
use App\Services\Operations\RoleAccessService;
use App\Services\Workflows\WorkflowEngine;
use App\Services\Workflows\WorkflowService;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Tenant Livewire CRUD for versioned workflows: create, edit JSON draft, publish immutable version,
 * rollback, and cancel pending/waiting workflow runs.
 */
class WorkflowsManager extends Component
{
    #[Locked]
    public Empresa $empresa;

    public ?int $selectedWorkflowId = null;

    // Create form
    public string $novoNome = '';
    public string $novoTrigger = 'message.received';
    public string $novaDefinicaoJson = '{"entry_step":"inicio","steps":{"inicio":{"type":"end"}}}';

    // Draft editor
    public string $definicaoJson = '';
    public string $feedback = '';

    public function mount(Empresa $empresa): void
    {
        $this->empresa = $empresa;
        $first = Workflow::where('empresa_id', $this->empresa->id)->orderBy('id')->first();
        if ($first) {
            $this->selectWorkflow($first->id);
        }
    }

    public function selectWorkflow(int $workflowId): void
    {
        $workflow = Workflow::where('empresa_id', $this->empresa->id)->findOrFail($workflowId);
        $this->selectedWorkflowId = $workflow->id;
        $latest = $workflow->versions()->orderByDesc('versao')->first();
        $this->definicaoJson = (string) json_encode($latest?->definition ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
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
        } catch (InvalidArgumentException $e) {
            $this->addError('novoNome', $e->getMessage());

            return;
        }

        $this->reset('novoNome');
        $this->selectWorkflow($workflow->id);
        $this->feedback = "Workflow '{$workflow->nome}' criado em rascunho.";
    }

    public function saveDraft(): void
    {
        $this->authorizeAdmin();
        $workflow = $this->selectedWorkflow();
        if (!$workflow) {
            return;
        }

        $definition = json_decode($this->definicaoJson, true);
        if (!is_array($definition)) {
            $this->addError('definicaoJson', 'Definição JSON inválida.');

            return;
        }

        try {
            $version = app(WorkflowService::class)->saveDraft($workflow, $definition);
        } catch (InvalidArgumentException $e) {
            $this->addError('definicaoJson', $e->getMessage());

            return;
        }

        $this->feedback = "Rascunho v{$version->versao} salvo.";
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
        abort_unless(app(RoleAccessService::class)->canAdminTenant(auth()->user(), $this->empresa), 403);
    }

    public function render()
    {
        $workflows = Workflow::where('empresa_id', $this->empresa->id)->orderBy('id')->get();
        $selected = $this->selectedWorkflow();

        return view('livewire.platform.workflows-manager', [
            'canAdmin' => app(RoleAccessService::class)->canAdminTenant(auth()->user(), $this->empresa),
            'workflows' => $workflows,
            'selected' => $selected,
            'versions' => $selected ? $selected->versions()->orderByDesc('versao')->get() : collect(),
            'runs' => WorkflowRun::where('empresa_id', $this->empresa->id)->latest('id')->limit(15)->get(),
        ]);
    }
}
