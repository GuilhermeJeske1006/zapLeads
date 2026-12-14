<?php

namespace App\Services\Templates;

use App\Models\Agent;
use App\Models\Brand;
use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\KnowledgeBase;
use App\Models\SolutionTemplate;
use App\Models\User;
use App\Models\Workflow;
use App\Services\Agents\AgentService;
use App\Services\Knowledge\KnowledgeService;
use App\Services\WhiteLabel\DomainService;
use App\Services\WhiteLabel\ModuleRegistry;
use App\Services\Workflows\WorkflowService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Clones a SolutionTemplate into a brand-new, independent tenant (Empresa + membership + optional Brand
 * + Agent + Workflow + CustomFieldDefinitions + KnowledgeBase). Later updates to the template never
 * overwrite live tenant customizations.
 */
class TenantProvisioner
{
    public function __construct(
        private readonly TemplateCatalog $catalog,
        private readonly DomainService $domains,
        private readonly AgentService $agents,
        private readonly WorkflowService $workflows,
        private readonly CustomFieldService $customFields,
        private readonly KnowledgeService $knowledge,
    ) {}

    /**
     * @param array{
     *   empresa_nome: string,
     *   brand?: array<string, mixed>,
     *   modulos?: list<string>,
     *   agent_engine_ativo?: bool,
     *   create_knowledge_base?: bool
     * } $options
     * @return array{empresa: Empresa, brand: ?Brand, agent: ?Agent, workflow: ?Workflow, knowledge_base: ?KnowledgeBase}
     */
    public function provisionFromTemplate(User $owner, string $templateSlug, array $options): array
    {
        $this->catalog->syncDefaults();

        $template = SolutionTemplate::where('slug', $templateSlug)->where('ativo', true)->first();
        if (!$template) {
            throw new InvalidArgumentException("Template não encontrado ou inativo: {$templateSlug}");
        }

        $empresaNome = trim((string) ($options['empresa_nome'] ?? ''));
        if ($empresaNome === '') {
            throw new InvalidArgumentException('empresa_nome é obrigatório.');
        }

        if ($owner->empresa()->exists()) {
            throw new InvalidArgumentException('Este usuário já é proprietário principal de outra empresa; informe outro usuário proprietário.');
        }

        $cfg = $template->config;
        $modulos = ModuleRegistry::normalize($options['modulos'] ?? ($cfg['modulos'] ?? null));

        return DB::transaction(function () use ($owner, $empresaNome, $cfg, $modulos, $options) {
            $brand = null;
            if (!empty($options['brand']) && is_array($options['brand'])) {
                $brandInput = array_merge($cfg['brand'] ?? [], $options['brand'], [
                    'modulos' => $options['brand']['modulos'] ?? $modulos,
                ]);
                $brand = $this->domains->createBrand($brandInput);
            }

            $empresa = Empresa::create([
                'user_id' => $owner->id,
                'nome' => $empresaNome,
                'slug' => Str::slug($empresaNome) . '-' . Str::lower(Str::random(4)),
                'brand_id' => $brand?->id,
                'modulos_habilitados' => $modulos,
                'bot_ativo' => true,
                'agent_engine_ativo' => (bool) ($options['agent_engine_ativo'] ?? false),
            ]);

            EmpresaUser::firstOrCreate(
                ['empresa_id' => $empresa->id, 'user_id' => $owner->id],
                ['role' => EmpresaUser::ROLE_OWNER],
            );

            $knowledgeBase = null;
            if (($options['create_knowledge_base'] ?? false) === true) {
                $knowledgeBase = $this->knowledge->createBase($empresa, 'Base Principal');
            }

            foreach ((array) ($cfg['custom_fields'] ?? []) as $field) {
                $this->customFields->define(
                    $empresa,
                    (string) $field['entity_type'],
                    (string) $field['key'],
                    (string) $field['label'],
                    (string) $field['field_type'],
                    $field['options'] ?? null,
                    (bool) ($field['required'] ?? false),
                );
            }

            $agent = null;
            if (!empty($cfg['agent']) && is_array($cfg['agent'])) {
                $agentCfg = (array) ($cfg['agent']['config'] ?? []);
                if ($knowledgeBase !== null) {
                    $agentCfg['base_conhecimento_ids'] = [$knowledgeBase->id];
                }
                $agent = $this->agents->create($empresa, (string) ($cfg['agent']['nome'] ?? 'Atendimento'), $agentCfg);
                $this->agents->publish($agent);
            }

            $workflow = null;
            if (!empty($cfg['workflow']) && is_array($cfg['workflow'])) {
                $wf = $cfg['workflow'];
                $workflow = $this->workflows->create(
                    $empresa,
                    (string) $wf['nome'],
                    (array) $wf['definition'],
                    (string) ($wf['trigger_type'] ?? 'message.received'),
                    isset($wf['slug']) ? (string) $wf['slug'] : null,
                );
                $this->workflows->publish($workflow);
            }

            return [
                'empresa' => $empresa,
                'brand' => $brand,
                'agent' => $agent,
                'workflow' => $workflow,
                'knowledge_base' => $knowledgeBase,
            ];
        });
    }

    /**
     * Non-destructively clones missing template components (custom fields, draft agent, draft workflow)
     * into an existing tenant. Never overwrites existing customized fields, agents or workflows.
     *
     * @return array{fields_created: int, agent_created: bool, workflow_created: bool}
     */
    public function applyToExistingTenant(Empresa $empresa, string $templateSlug): array
    {
        $this->catalog->syncDefaults();

        $template = SolutionTemplate::where('slug', $templateSlug)->where('ativo', true)->first();
        if (!$template) {
            throw new InvalidArgumentException("Template não encontrado ou inativo: {$templateSlug}");
        }

        $cfg = (array) $template->config;

        return DB::transaction(function () use ($empresa, $cfg) {
            $fieldsCreated = 0;
            foreach ((array) ($cfg['custom_fields'] ?? []) as $field) {
                $entityType = (string) $field['entity_type'];
                $key = (string) $field['key'];
                $exists = \App\Models\CustomFieldDefinition::where('empresa_id', $empresa->id)
                    ->where('entity_type', $entityType)
                    ->where('key', $key)
                    ->exists();

                if (!$exists) {
                    $this->customFields->define(
                        $empresa,
                        $entityType,
                        $key,
                        (string) $field['label'],
                        (string) $field['field_type'],
                        $field['options'] ?? null,
                        (bool) ($field['required'] ?? false),
                    );
                    $fieldsCreated++;
                }
            }

            $agentCreated = false;
            if (!empty($cfg['agent']) && is_array($cfg['agent'])) {
                $agentName = (string) ($cfg['agent']['nome'] ?? 'Atendimento');
                $agentExists = Agent::where('empresa_id', $empresa->id)
                    ->where('nome', $agentName)
                    ->exists();

                if (!$agentExists) {
                    $this->agents->create($empresa, $agentName, (array) ($cfg['agent']['config'] ?? []));
                    $agentCreated = true;
                }
            }

            $workflowCreated = false;
            if (!empty($cfg['workflow']) && is_array($cfg['workflow'])) {
                $wf = $cfg['workflow'];
                $wfSlug = isset($wf['slug']) ? (string) $wf['slug'] : Str::slug((string) $wf['nome']);
                $wfExists = Workflow::where('empresa_id', $empresa->id)
                    ->where('slug', $wfSlug)
                    ->exists();

                if (!$wfExists) {
                    $this->workflows->create(
                        $empresa,
                        (string) $wf['nome'],
                        (array) $wf['definition'],
                        (string) ($wf['trigger_type'] ?? 'message.received'),
                        $wfSlug,
                    );
                    $workflowCreated = true;
                }
            }

            return [
                'fields_created' => $fieldsCreated,
                'agent_created' => $agentCreated,
                'workflow_created' => $workflowCreated,
            ];
        });
    }
}
