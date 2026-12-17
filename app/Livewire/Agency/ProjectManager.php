<?php

namespace App\Livewire\Agency;

use App\Models\AgencyProject;
use App\Models\Agent;
use App\Models\AgentVersion;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Agency\ProjectDeployment;
use App\Services\Agency\ProjectManifest;
use App\Services\Agency\ProjectMetrics;
use App\Services\Agents\AgentEngine;
use App\Services\Autopilot\OperationHealth;
use App\Services\Costs\UsageMeter;
use App\Services\Templates\TemplateCatalog;
use App\Services\Templates\TenantProvisioner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProjectManager extends Component
{
    #[Locked]
    public Empresa $empresa;

    #[Locked]
    public ?array $simulation = null;

    public ?int $agentVersionId = null;
    public string $question = '';
    public string $expectedText = '';
    public bool $expectedHandoff = false;
    public ?int $channelId = null;
    public string $pilotPhone = '';
    public bool $operationalChecks = false;
    public string $manifest = '';
    public ?string $manifestFeedback = null;

    public function mount(Empresa $empresa): void
    {
        $this->actor();
        $this->empresa = $empresa;
    }

    public function openProject(ProjectDeployment $deployment): void
    {
        $deployment->start($this->empresa, $this->actor());
        $this->resetErrorBag();
    }

    public function loadTemplateCase(int $index): void
    {
        $this->actor();
        $project = $this->project();
        abort_unless($project?->status === AgencyProject::REVIEW, 409);
        $case = TemplateCatalog::testCases($project->template_slug)[$index] ?? null;
        abort_unless($case, 404);

        $this->question = $case['question'];
        $this->expectedText = $case['text'];
        $this->expectedHandoff = $case['handoff'];
        $this->simulation = null;
        $this->resetErrorBag();
    }

    public function simulateCase(ProjectDeployment $deployment, AgentEngine $engine, UsageMeter $usage): void
    {
        $this->actor();
        abort_unless($this->project()?->status === AgencyProject::REVIEW, 409);
        $this->simulation = null;
        $this->question = trim($this->question);
        $this->expectedText = trim($this->expectedText);
        $this->validate([
            'agentVersionId' => 'required|integer',
            'question' => 'required|string|max:2000',
            'expectedText' => 'string|max:200',
        ], attributes: ['agentVersionId' => 'versão', 'question' => 'pergunta', 'expectedText' => 'trecho esperado']);

        if ($this->expectedText === '' && !$this->expectedHandoff) {
            $this->addError('expectedText', 'Informe um trecho esperado ou marque o encaminhamento humano.');

            return;
        }

        $version = $this->versions()->find($this->agentVersionId);
        if (!$version) {
            $this->addError('agentVersionId', 'Selecione uma versão de atendimento desta empresa.');

            return;
        }

        $fingerprint = $deployment->fingerprint($version);
        $attempt = $usage->trackCost(fn () => $engine->simulate($this->empresa, $version->agent, $this->question, versionId: $version->id));
        $result = $attempt['result'];
        $passed = $result['ok'] && $result['handoff'] === $this->expectedHandoff
            && ($this->expectedText === '' || mb_stripos($result['mensagem'], $this->expectedText) !== false);

        $this->simulation = [
            'passed' => $passed,
            'version_id' => $version->id,
            'fingerprint' => $fingerprint,
            'cost_usd' => $attempt['total_usd'],
            'result' => $result,
        ];
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['agentVersionId', 'question', 'expectedText', 'expectedHandoff'], true)) {
            $this->simulation = null;
        }
    }

    public function advance(ProjectDeployment $deployment, string $status): void
    {
        $actor = $this->actor();
        $this->validate(['pilotPhone' => 'string|max:32'], attributes: ['pilotPhone' => 'telefone']);
        $approved = ($this->simulation['passed'] ?? false) ? $this->simulation : null;
        $deployment->advance($this->empresa, $actor, $status, $approved['version_id'] ?? null,
            $approved['fingerprint'] ?? null, $this->channelId, $this->pilotPhone, $this->operationalChecks);
        $this->reset('simulation', 'operationalChecks', 'pilotPhone');
        $this->resetErrorBag();
    }

    public function resetToReview(ProjectDeployment $deployment): void
    {
        $deployment->resetToReview($this->empresa, $this->actor());
        $this->reset('simulation', 'operationalChecks', 'pilotPhone');
        $this->resetErrorBag();
    }

    public function exportManifest(ProjectManifest $manifests): StreamedResponse
    {
        $data = $manifests->export($this->empresa, $this->actor());
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return response()->streamDownload(static function () use ($json): void {
            echo $json;
        }, "projeto-{$this->empresa->id}.json", ['Content-Type' => 'application/json']);
    }

    public function importManifest(ProjectManifest $manifests, TenantProvisioner $provisioner): void
    {
        $actor = $this->actor();
        $this->manifestFeedback = null;
        $this->validate(['manifest' => 'required|string|max:500000']);
        $totals = $manifests->import($this->empresa, $actor, $this->manifest, $provisioner);
        $this->reset('manifest', 'simulation');
        $this->resetErrorBag();
        $this->manifestFeedback = "{$totals['agent_created']} agentes, {$totals['workflow_created']} fluxos e {$totals['fields_created']} campos criados.";
    }

    public function render(ProjectDeployment $deployment, OperationHealth $health, ProjectMetrics $metrics): View
    {
        $this->actor();
        $project = $this->project();

        return view('livewire.agency.project-manager', [
            'project' => $project,
            'brand' => $project ? $this->empresa->brand : null,
            'domains' => $project ? $this->empresa->domains()->with('brand:id,nome,ativo')->orderBy('hostname')->get() : collect(),
            'metrics' => $project?->pilot_started_at ? $metrics->report($project) : null,
            'templateCases' => $project?->status === AgencyProject::REVIEW ? TemplateCatalog::testCases($project->template_slug) : [],
            'versions' => $project?->status === AgencyProject::REVIEW
                ? $this->versions()->with('agent')->latest('id')->get()
                : collect(),
            'channels' => $project?->status === AgencyProject::READY
                ? $this->empresa->whatsappChannels()->sendable()->get(['id', 'nome', 'status'])
                : collect(),
            'checklist' => $project?->tested_version_id ? $deployment->checklist($project) : [],
            'health' => in_array($project?->status, [AgencyProject::READY, AgencyProject::PILOT, AgencyProject::ACTIVE], true)
                ? $health->report()['checks'] : [],
        ]);
    }

    private function project(): ?AgencyProject
    {
        return AgencyProject::where('empresa_id', $this->empresa->id)->first();
    }

    private function versions(): Builder
    {
        return AgentVersion::where('empresa_id', $this->empresa->id)
            ->whereIn('status', [AgentVersion::DRAFT, AgentVersion::PUBLISHED])
            ->whereHas('agent', fn ($query) => $query->where('empresa_id', $this->empresa->id)->where('tipo', Agent::TIPO_ATENDIMENTO));
    }

    private function actor(): User
    {
        $actor = auth()->user();
        abort_unless($actor?->isMasterAdmin(), 403);

        return $actor;
    }
}
