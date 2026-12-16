<?php

namespace App\Services\Templates;

use App\Models\Agent;
use App\Models\Brand;
use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\KnowledgeBase;
use App\Models\SolutionTemplate;
use App\Models\TenantQuota;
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
     *   whatsapp?: ?string,
     *   cidade?: ?string,
     *   country?: ?string,
     *   descricao_empresa?: ?string,
     *   brand_id?: ?int,
     *   brand?: array<string, mixed>,
     *   modulos?: list<string>|null,
     *   bot_ativo?: bool,
     *   agent_engine_ativo?: bool,
     *   publish_template?: bool,
     *   create_knowledge_base?: bool,
     *   quota?: array<string, mixed>|null
     * } $options
     * @return array{
     *   empresa: Empresa,
     *   brand: ?Brand,
     *   agent: ?Agent,
     *   workflow: ?Workflow,
     *   knowledge_base: ?KnowledgeBase,
     *   quota: ?TenantQuota,
     *   custom_fields_count: int
     * }
     */
    public function provisionFromTemplate(User $owner, string $templateSlug, array $options): array
    {
        $this->catalog->syncDefaults();

        $template = SolutionTemplate::where('slug', $templateSlug)->where('ativo', true)->first();
        if (!$template) {
            throw new InvalidArgumentException("Template não encontrado ou inativo: {$templateSlug}");
        }

        return $this->provision($owner, $template, $options);
    }

    /**
     * Atomically creates (or resolves) the owner User and provisions an independent Empresa,
     * either cloned from a SolutionTemplate or configured from scratch ($templateSlug = null).
     *
     * @param array{
     *   mode: 'new'|'existing',
     *   name?: string,
     *   email?: string,
     *   password?: string,
     *   user_id?: int|null
     * } $ownerData
     * @param array<string, mixed> $options
     * @return array{
     *   owner: User,
     *   owner_created: bool,
     *   empresa: Empresa,
     *   brand: ?Brand,
     *   agent: ?Agent,
     *   workflow: ?Workflow,
     *   knowledge_base: ?KnowledgeBase,
     *   quota: ?TenantQuota,
     *   custom_fields_count: int
     * }
     */
    public function provisionWithOwner(array $ownerData, ?string $templateSlug, array $options): array
    {
        $template = null;
        if ($templateSlug !== null && trim($templateSlug) !== '') {
            $this->catalog->syncDefaults();
            $template = SolutionTemplate::where('slug', trim($templateSlug))->where('ativo', true)->first();
            if (!$template) {
                throw new InvalidArgumentException("Template não encontrado ou inativo: {$templateSlug}");
            }
        }

        $mode = (string) ($ownerData['mode'] ?? 'existing');
        if (!in_array($mode, ['new', 'existing'], true)) {
            throw new InvalidArgumentException('Modo de proprietário inválido.');
        }

        return DB::transaction(function () use ($mode, $ownerData, $template, $options) {
            $ownerCreated = false;

            if ($mode === 'new') {
                $name = trim((string) ($ownerData['name'] ?? ''));
                $email = strtolower(trim((string) ($ownerData['email'] ?? '')));
                $password = (string) ($ownerData['password'] ?? '');

                if ($name === '' || mb_strlen($name) < 2) {
                    throw new InvalidArgumentException('Nome do proprietário é obrigatório.');
                }
                if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new InvalidArgumentException('Informe um e-mail válido para o proprietário.');
                }
                if (mb_strlen($password) < 8) {
                    throw new InvalidArgumentException('A senha inicial deve ter no mínimo 8 caracteres.');
                }
                if (User::where('email', $email)->exists()) {
                    throw new InvalidArgumentException('Já existe um usuário cadastrado com este e-mail. Use a opção "Vincular usuário existente" ou informe outro e-mail.');
                }

                $owner = User::create([
                    'name' => $name,
                    'email' => $email,
                    'password' => $password,
                    'onboarding_completed_at' => now(),
                ]);
                $owner->forceFill(['email_verified_at' => now()])->save();
                $ownerCreated = true;
            } else {
                $owner = null;
                if (!empty($ownerData['user_id'])) {
                    $owner = User::find((int) $ownerData['user_id']);
                } elseif (!empty($ownerData['email'])) {
                    $owner = User::where('email', strtolower(trim((string) $ownerData['email'])))->first();
                }

                if (!$owner) {
                    throw new InvalidArgumentException('Usuário proprietário não encontrado.');
                }
            }

            $result = $this->provision($owner, $template, $options);

            return array_merge($result, [
                'owner' => $owner->fresh(),
                'owner_created' => $ownerCreated,
            ]);
        });
    }

    /**
     * Core tenant provisioning routine supporting both SolutionTemplate cloning and blank custom setup.
     *
     * @param array<string, mixed> $options
     * @return array{
     *   empresa: Empresa,
     *   brand: ?Brand,
     *   agent: ?Agent,
     *   workflow: ?Workflow,
     *   knowledge_base: ?KnowledgeBase,
     *   quota: ?TenantQuota,
     *   custom_fields_count: int
     * }
     */
    public function provision(User $owner, ?SolutionTemplate $template, array $options): array
    {
        $empresaNome = trim((string) ($options['empresa_nome'] ?? ''));
        if ($empresaNome === '') {
            throw new InvalidArgumentException('empresa_nome é obrigatório.');
        }

        if ($owner->empresa()->exists()) {
            throw new InvalidArgumentException('Este usuário já é proprietário principal de outra empresa; informe outro usuário proprietário.');
        }

        $cfg = $template ? (array) $template->config : [];
        $rawModules = array_key_exists('modulos', $options) ? $options['modulos'] : ($cfg['modulos'] ?? null);
        $modulos = ModuleRegistry::normalize($rawModules);

        $country = strtoupper(trim((string) ($options['country'] ?? 'BR')));
        if (!array_key_exists($country, Empresa::$countryDefaults)) {
            $country = 'BR';
        }
        $countryDefaults = Empresa::$countryDefaults[$country];

        return DB::transaction(function () use ($owner, $empresaNome, $cfg, $modulos, $options, $country, $countryDefaults) {
            $brand = null;
            if (!empty($options['brand']) && is_array($options['brand'])) {
                $brandInput = array_merge($cfg['brand'] ?? [], $options['brand'], [
                    'modulos' => $options['brand']['modulos'] ?? $modulos,
                ]);
                $brand = $this->domains->createBrand($brandInput);
            } elseif (!empty($options['brand_id'])) {
                $brand = Brand::find((int) $options['brand_id']);
                if (!$brand) {
                    throw new InvalidArgumentException('Marca selecionada não encontrada.');
                }
            }

            $whatsapp = isset($options['whatsapp']) && trim((string) $options['whatsapp']) !== ''
                ? mb_substr(trim((string) $options['whatsapp']), 0, 20)
                : null;
            $cidade = isset($options['cidade']) && trim((string) $options['cidade']) !== ''
                ? mb_substr(trim((string) $options['cidade']), 0, 100)
                : null;
            $descricao = isset($options['descricao_empresa']) && trim((string) $options['descricao_empresa']) !== ''
                ? trim((string) $options['descricao_empresa'])
                : null;
            $anthropicApiKey = isset($options['anthropic_api_key']) && trim((string) $options['anthropic_api_key']) !== ''
                ? trim((string) $options['anthropic_api_key'])
                : null;

            $empresa = Empresa::create([
                'user_id' => $owner->id,
                'nome' => $empresaNome,
                'whatsapp' => $whatsapp,
                'cidade' => $cidade,
                'country' => $country,
                'timezone' => $countryDefaults['timezone'],
                'currency' => $countryDefaults['currency'],
                'locale' => $countryDefaults['locale'],
                'descricao_empresa' => $descricao,
                'anthropic_api_key' => $anthropicApiKey,
                'slug' => $this->uniqueSlug($empresaNome),
                'brand_id' => $brand?->id,
                'modulos_habilitados' => $modulos,
                'ativo' => true,
                'bot_ativo' => array_key_exists('bot_ativo', $options) ? (bool) $options['bot_ativo'] : true,
                'agent_engine_ativo' => (bool) ($options['agent_engine_ativo'] ?? false),
            ]);

            EmpresaUser::firstOrCreate(
                ['empresa_id' => $empresa->id, 'user_id' => $owner->id],
                ['role' => EmpresaUser::ROLE_OWNER],
            );

            // Ensure the provisioned owner can sign in directly to their dashboard without onboarding loops.
            if ($owner->onboarding_completed_at === null) {
                $owner->forceFill(['onboarding_completed_at' => now()])->save();
            }

            $knowledgeBase = null;
            if (($options['create_knowledge_base'] ?? false) === true) {
                $knowledgeBase = $this->knowledge->createBase($empresa, 'Base Principal');
            }

            $customFieldsCount = 0;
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
                $customFieldsCount++;
            }

            $agent = null;
            if (!empty($cfg['agent']) && is_array($cfg['agent'])) {
                $agentCfg = (array) ($cfg['agent']['config'] ?? []);
                if ($knowledgeBase !== null) {
                    $agentCfg['base_conhecimento_ids'] = [$knowledgeBase->id];
                }
                $agent = $this->agents->create($empresa, (string) ($cfg['agent']['nome'] ?? 'Atendimento'), $agentCfg);
                if ($options['publish_template'] ?? true) {
                    $this->agents->publish($agent);
                }
            }

            $workflow = null;
            if (($options['create_template_workflow'] ?? true) && !empty($cfg['workflow']) && is_array($cfg['workflow'])) {
                $wf = $cfg['workflow'];
                $workflow = $this->workflows->create(
                    $empresa,
                    (string) $wf['nome'],
                    (array) $wf['definition'],
                    (string) ($wf['trigger_type'] ?? 'message.received'),
                    isset($wf['slug']) ? (string) $wf['slug'] : null,
                );
                if ($options['publish_template'] ?? true) {
                    $this->workflows->publish($workflow);
                }
            }

            $quota = null;
            if (!empty($options['quota']) && is_array($options['quota'])) {
                $q = $options['quota'];
                $runsLimit = isset($q['monthly_agent_runs_limit']) && $q['monthly_agent_runs_limit'] !== ''
                    ? (int) $q['monthly_agent_runs_limit']
                    : null;
                $delegationsLimit = isset($q['monthly_delegations_limit']) && $q['monthly_delegations_limit'] !== ''
                    ? (int) $q['monthly_delegations_limit']
                    : null;
                $costLimit = isset($q['monthly_cost_usd_limit']) && $q['monthly_cost_usd_limit'] !== ''
                    ? (float) $q['monthly_cost_usd_limit']
                    : null;
                $feeCents = isset($q['implantation_fee_cents']) ? max(0, (int) $q['implantation_fee_cents']) : 0;
                $status = (string) ($q['implantation_status'] ?? 'none');
                if (!in_array($status, TenantQuota::IMPLANTATION_STATUSES, true)) {
                    $status = 'none';
                }
                $notes = isset($q['implantation_notes']) && trim((string) $q['implantation_notes']) !== ''
                    ? mb_substr(trim((string) $q['implantation_notes']), 0, 255)
                    : null;

                if ($runsLimit !== null || $delegationsLimit !== null || $costLimit !== null || $feeCents > 0 || $status !== 'none' || $notes !== null) {
                    $quota = TenantQuota::create([
                        'empresa_id' => $empresa->id,
                        'monthly_agent_runs_limit' => $runsLimit,
                        'monthly_delegations_limit' => $delegationsLimit,
                        'monthly_cost_usd_limit' => $costLimit,
                        'implantation_fee_cents' => $feeCents,
                        'implantation_status' => $status,
                        'implantation_notes' => $notes,
                    ]);
                }
            }

            return [
                'empresa' => $empresa,
                'brand' => $brand,
                'agent' => $agent,
                'workflow' => $workflow,
                'knowledge_base' => $knowledgeBase,
                'quota' => $quota,
                'custom_fields_count' => $customFieldsCount,
            ];
        });
    }

    private function uniqueSlug(string $empresaNome): string
    {
        $base = Str::slug($empresaNome) ?: 'empresa';
        do {
            $candidate = mb_substr($base, 0, 80) . '-' . Str::lower(Str::random(4));
        } while (Empresa::where('slug', $candidate)->exists());

        return $candidate;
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

        return $this->applyConfiguration($empresa, (array) $template->config);
    }

    public function applyConfiguration(Empresa $empresa, array $cfg): array
    {
        return DB::transaction(function () use ($empresa, $cfg) {
            Empresa::whereKey($empresa->id)->lockForUpdate()->firstOrFail();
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
