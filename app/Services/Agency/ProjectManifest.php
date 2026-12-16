<?php

namespace App\Services\Agency;

use App\Models\AgencyProject;
use App\Models\Agent;
use App\Models\AgentVersion;
use App\Models\CustomFieldDefinition;
use App\Models\Empresa;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowVersion;
use App\Services\Operations\AuditLogger;
use App\Services\Templates\TenantProvisioner;
use App\Services\Tools\LogRedactor;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JsonException;

class ProjectManifest
{
    private const VERSION = 1;
    private const AGENT_KEYS = ['objetivo', 'instrucoes', 'tom', 'idioma', 'tier', 'max_caracteres', 'catalogo', 'handoff'];
    private const FIELD_KEYS = ['entity_type', 'key', 'label', 'field_type', 'options', 'required'];

    public function export(Empresa $empresa, User $actor): array
    {
        abort_unless($actor->isMasterAdmin(), 403);
        AgencyProject::where('empresa_id', $empresa->id)->firstOrFail();

        $agents = $empresa->agents()->where('tipo', Agent::TIPO_ATENDIMENTO)
            ->with(['versions' => fn ($query) => $query->where('empresa_id', $empresa->id)
                ->whereIn('status', [AgentVersion::DRAFT, AgentVersion::PUBLISHED])->latest('versao')])
            ->get()->filter(fn (Agent $agent) => $agent->versions->isNotEmpty())
            ->map(fn (Agent $agent) => ['nome' => $agent->nome, 'config' => Arr::only($agent->versions->first()->config, self::AGENT_KEYS)])
            ->values()->all();

        $workflows = $empresa->workflows()
            ->with(['versions' => fn ($query) => $query->where('empresa_id', $empresa->id)
                ->whereIn('status', [WorkflowVersion::DRAFT, WorkflowVersion::PUBLISHED])->latest('versao')])
            ->get()->filter(fn (Workflow $workflow) => $workflow->versions->isNotEmpty())
            ->map(fn (Workflow $workflow) => [
                ...$workflow->only(['slug', 'trigger_type']),
                'nome' => LogRedactor::redactPii($workflow->nome),
                'definition' => $this->portableWorkflow($workflow->versions->first()->definition, redact: true),
            ])->values()->all();

        $fields = CustomFieldDefinition::where('empresa_id', $empresa->id)->where('ativo', true)->get()
            ->map(fn (CustomFieldDefinition $field) => $field->only(self::FIELD_KEYS))->all();

        return [
            'version' => self::VERSION,
            'agents' => LogRedactor::redactPii($agents, maxLength: null),
            'workflows' => $workflows,
            'custom_fields' => LogRedactor::redactPii($fields, maxLength: null),
        ];
    }

    public function import(Empresa $empresa, User $actor, string $json, TenantProvisioner $provisioner): array
    {
        abort_unless($actor->isMasterAdmin(), 403);
        try {
            $decoded = json_decode($json, true, 24, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ValidationException::withMessages(['manifest' => 'Arquivo JSON inválido.']);
        }

        $manifest = Validator::make(['manifest' => $decoded], [
            'manifest' => 'required|array:version,agents,workflows,custom_fields',
            'manifest.version' => ['required', Rule::in([self::VERSION])],
            'manifest.agents' => 'present|array|max:30',
            'manifest.agents.*' => 'required|array:nome,config',
            'manifest.agents.*.nome' => 'required|string|max:80',
            'manifest.agents.*.config' => 'required|array:' . implode(',', self::AGENT_KEYS),
            'manifest.workflows' => 'present|array|max:30',
            'manifest.workflows.*' => 'required|array:nome,slug,trigger_type,definition',
            'manifest.workflows.*.nome' => 'required|string|max:100',
            'manifest.workflows.*.slug' => 'required|alpha_dash:ascii|max:100',
            'manifest.workflows.*.trigger_type' => ['required', Rule::in(Workflow::TRIGGERS)],
            'manifest.workflows.*.definition' => 'required|array',
            'manifest.workflows.*.definition.steps' => 'required|array|max:30',
            'manifest.workflows.*.definition.steps.*' => 'required|array',
            'manifest.custom_fields' => 'present|array|max:100',
            'manifest.custom_fields.*' => 'required|array:' . implode(',', self::FIELD_KEYS),
            'manifest.custom_fields.*.entity_type' => ['required', Rule::in(CustomFieldDefinition::ENTITIES)],
            'manifest.custom_fields.*.key' => 'required|alpha_dash:ascii|max:64',
            'manifest.custom_fields.*.label' => 'required|string|max:100',
            'manifest.custom_fields.*.field_type' => ['required', Rule::in(CustomFieldDefinition::TYPES)],
            'manifest.custom_fields.*.options' => 'nullable|array|max:50',
            'manifest.custom_fields.*.options.*' => 'string|max:100',
            'manifest.custom_fields.*.required' => 'boolean',
        ])->validate()['manifest'];

        try {
            return DB::transaction(function () use ($empresa, $actor, $manifest, $provisioner) {
                $tenant = Empresa::whereKey($empresa->id)->lockForUpdate()->firstOrFail();
                $project = AgencyProject::where('empresa_id', $tenant->id)->lockForUpdate()->firstOrFail();
                if ($tenant->bot_ativo || $tenant->agent_engine_ativo || $tenant->piloto_ativo
                    || !in_array($project->status, [AgencyProject::DRAFT, AgencyProject::REVIEW], true)) {
                    throw new InvalidArgumentException('Importe em um projeto pausado, em rascunho ou revisão.');
                }

                $totals = ['fields_created' => 0, 'agent_created' => 0, 'workflow_created' => 0];
                $results = [$provisioner->applyConfiguration($tenant, ['custom_fields' => $manifest['custom_fields']])];
                foreach ($manifest['agents'] as $agent) {
                    $results[] = $provisioner->applyConfiguration($tenant, ['agent' => $agent]);
                }
                foreach ($manifest['workflows'] as $workflow) {
                    $workflow['definition'] = $this->portableWorkflow($workflow['definition']);
                    $results[] = $provisioner->applyConfiguration($tenant, ['workflow' => $workflow]);
                }
                foreach ($results as $result) {
                    foreach ($totals as $key => $total) {
                        $totals[$key] += (int) $result[$key];
                    }
                }

                app(AuditLogger::class)->record('agency.manifest_imported', actor: $actor, empresa: $tenant,
                    targetType: 'agency_project', targetId: $project->id, context: $totals);

                return $totals;
            });
        } catch (\TypeError) {
            throw ValidationException::withMessages(['manifest' => 'Os dados do workflow têm tipos inválidos.']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['manifest' => $exception->getMessage()]);
        }
    }

    private function portableWorkflow(array $definition, bool $redact = false): array
    {
        foreach ($definition['steps'] as &$step) {
            if (in_array($step['type'] ?? null, ['tool', 'ai_decision'], true)) {
                unset($step['agent_id']);
            }
            if (($step['type'] ?? null) === 'tool') {
                unset($step['static_input']);
            }
            if ($redact) {
                foreach (['params', 'value', 'motivo', 'mensagem', 'prompt'] as $key) {
                    if (array_key_exists($key, $step)) {
                        $step[$key] = LogRedactor::redactPii($step[$key], maxLength: null);
                    }
                }
            }
        }
        unset($step);

        return $definition;
    }
}
