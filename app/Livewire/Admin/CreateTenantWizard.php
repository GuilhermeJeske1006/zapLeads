<?php

namespace App\Livewire\Admin;

use App\Jobs\GenerateTenantBriefingPreview;
use App\Models\Brand;
use App\Models\Domain;
use App\Models\Empresa;
use App\Models\SolutionTemplate;
use App\Models\TenantQuota;
use App\Models\User;
use App\Services\Admin\AiAutoSetupService;
use App\Services\Anthropic\AnthropicKeyResolver;
use App\Services\Admin\BriefingCompanyProfile;
use App\Services\Agency\ProjectDeployment;
use App\Services\Operations\AuditLogger;
use App\Services\Operations\RoleAccessService;
use App\Services\Templates\TemplateCatalog;
use App\Services\Templates\TenantProvisioner;
use App\Services\WhiteLabel\DomainService;
use App\Services\WhiteLabel\ModuleRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;
use Throwable;

/**
 * Superadmin tenant creation studio:
 * - AI Auto-Setup by free-form Text or Audio (live mic dictation or audio upload)
 * - Quick 1-screen creation mode (default)
 * - Guided 4-step wizard mode
 * - Post-creation inline custom domain registration (with immediate TXT + CNAME instructions).
 */
class CreateTenantWizard extends Component
{
    use WithFileUploads;

    public int $step = 1;

    /** Simplified 1-screen creation mode by default; guided 4-step mode & AI mode stay available. */
    public bool $quickMode = true;

    public bool $aiMode = false;

    public string $aiBriefing = '';

    public string $aiRevisionInstructions = '';

    /** @var mixed */
    public $audioFile = null;

    /** @var array<string, mixed>|null */
    public ?array $aiPlanPreview = null;

    public $companyLogo = null;

    public array $salesMaterials = [];

    #[Locked]
    public ?string $aiPreviewRequest = null;

    public string $aiFeedback = '';

    // Inline post-creation domain registration
    public string $quickDomainHostname = '';

    public string $quickDomainTipo = Domain::TYPE_TENANT_SUBDOMAIN;

    /** @var array<string, mixed>|null */
    public ?array $registeredDomain = null;

    // Step 1: Solution / template
    public string $templateSlug = 'atendimento';

    // Step 2: Company & modules
    public string $empresaNome = '';
    public string $whatsapp = '';
    public string $country = 'BR';
    public string $cidade = '';
    public string $descricaoEmpresa = '';
    public string $brandId = '';
    /** @var list<string> */
    public array $modulos = ['dashboard', 'leads', 'chat', 'agenda', 'empresa'];

    // Step 3: Owner
    public string $ownerMode = 'new'; // 'new' | 'existing'
    public string $ownerName = '';
    public string $ownerEmail = '';
    public string $ownerPassword = '';
    public string $existingOwnerId = '';
    public string $existingOwnerEmail = '';

    // Step 4: Automation & quotas
    public bool $createKnowledgeBase = true;
    public bool $agentEngineAtivo = true;
    public bool $botAtivo = true;
    public bool $agencyDraft = true;
    public string $monthlyAgentRunsLimit = '';
    public string $monthlyDelegationsLimit = '';
    public string $monthlyCostUsdLimit = '';
    public string $implantationFeeBrl = '';
    public string $implantationStatus = 'none';
    public string $implantationNotes = '';
    public string $anthropicApiKey = '';

    // Post-creation summary state
    /** @var array<string, mixed>|null */
    public ?array $createdSummary = null;

    public const MODULE_LABELS = [
        'dashboard' => ['label' => 'Dashboard', 'desc' => 'Painel inicial e métricas (obrigatório)'],
        'leads' => ['label' => 'Leads', 'desc' => 'Gestão de contatos, funil e dossiê'],
        'chat' => ['label' => 'Chat WhatsApp', 'desc' => 'Atendimento e histórico de conversas'],
        'agenda' => ['label' => 'Agenda', 'desc' => 'Reuniões, horários e calendário'],
        'prospeccao' => ['label' => 'Prospecção', 'desc' => 'Busca e abordagem de empresas'],
        'piloto' => ['label' => 'Piloto Automático', 'desc' => 'Execução autônoma de prospecção'],
        'produtos' => ['label' => 'Produtos / Catálogo', 'desc' => 'Catálogo público e itens comerciais'],
        'empresa' => ['label' => 'Empresa & Equipe', 'desc' => 'Configurações, conhecimento e membros'],
        'simulador' => ['label' => 'Simulador', 'desc' => 'Ambiente de testes internos'],
    ];

    public const IMPLANTATION_LABELS = [
        'none' => 'Não aplicável',
        'pending' => 'Pendente',
        'invoiced' => 'Faturada',
        'paid' => 'Paga',
        'waived' => 'Isenta',
    ];

    public function mount(): void
    {
        $this->authorizeSuperAdmin();
        app(TemplateCatalog::class)->syncDefaults();
        $this->applyTemplateDefaults($this->templateSlug);

        if (request()->query('modo') === 'ia') {
            $this->aiMode = true;
            $this->quickMode = false;
        }
    }

    public function openAiMode(): void
    {
        $this->authorizeSuperAdmin();
        $this->aiMode = true;
        $this->quickMode = false;
        $this->resetValidation();
    }

    public function transcribeAudioFile(): void
    {
        $this->authorizeSuperAdmin();
        if ($this->aiPreviewRequest !== null) {
            return;
        }
        $this->aiFeedback = '';

        if (!$this->audioFile) {
            $this->addError('audioFile', 'Selecione ou grave um áudio primeiro.');

            return;
        }

        try {
            $transcript = app(AiAutoSetupService::class)->transcribeAudio($this->audioFile);
        } catch (InvalidArgumentException $e) {
            $this->addError('audioFile', $e->getMessage());

            return;
        } finally {
            $this->audioFile = null;
        }

        $this->aiBriefing = trim($this->aiBriefing) !== ''
            ? trim($this->aiBriefing) . "\n" . $transcript
            : $transcript;
        $this->updatedAiBriefing();
        $this->aiFeedback = 'Áudio transcrito. Revise o briefing e gere a prévia.';
    }

    public function updatedAudioFile(): void
    {
        if ($this->audioFile) {
            $this->transcribeAudioFile();
        }
    }

    public function analyzeBriefing(): void
    {
        $this->authorizeSuperAdmin();
        if ($this->aiPreviewRequest !== null) {
            return;
        }
        $this->aiFeedback = '';
        $this->aiPlanPreview = null;
        $this->aiRevisionInstructions = '';
        $this->resetErrorBag('aiRevisionInstructions');
        $this->resetErrorBag('aiBriefing');

        if ($this->audioFile && trim($this->aiBriefing) === '') {
            $this->transcribeAudioFile();
            if ($this->getErrorBag()->has('audioFile')) {
                return;
            }
        }

        try {
            $briefing = AiAutoSetupService::validateTenantBriefing($this->aiBriefing);
        } catch (InvalidArgumentException $e) {
            $this->addError('aiBriefing', $e->getMessage());

            return;
        }

        $this->queueAiPreview(['briefing' => $briefing], 'aiBriefing', GenerateTenantBriefingPreview::ERROR);
    }

    public function reviseAiPreview(): void
    {
        $this->authorizeSuperAdmin();
        if ($this->aiPreviewRequest !== null || $this->aiPlanPreview === null) {
            return;
        }

        $this->aiFeedback = '';
        $this->resetErrorBag('aiRevisionInstructions');
        $this->aiRevisionInstructions = trim($this->aiRevisionInstructions);
        $this->validate(
            ['aiRevisionInstructions' => 'required|string|max:' . AiAutoSetupService::TENANT_REVISION_LIMIT],
            [
                'aiRevisionInstructions.required' => 'Descreva o que você quer mudar na prévia.',
                'aiRevisionInstructions.max' => 'O pedido de ajustes aceita até 8.000 caracteres.',
            ],
        );

        $this->queueAiPreview(
            ['plan' => $this->aiPlanPreview, 'instructions' => $this->aiRevisionInstructions],
            'aiRevisionInstructions',
            GenerateTenantBriefingPreview::REVISION_ERROR,
        );
    }

    private function queueAiPreview(array $input, string $field, string $error): void
    {
        $this->aiPreviewRequest = (string) Str::uuid();
        $key = $this->previewCacheKey();
        try {
            if (! Cache::put($key, ['status' => 'queued', 'input' => Crypt::encrypt($input)], now()->addMinutes(3))) {
                throw new \RuntimeException('Could not cache tenant preview input.');
            }
            GenerateTenantBriefingPreview::dispatch($key);
        } catch (Throwable $e) {
            report($e);
            $this->aiPreviewRequest = null;
            $this->addError($field, $error);
        }
    }

    public function refreshAiPreview(): void
    {
        $this->authorizeSuperAdmin();
        if ($this->aiPreviewRequest === null) {
            return;
        }

        $key = $this->previewCacheKey();
        $result = Cache::get($key);
        $status = $result['status'] ?? null;
        if (in_array($status, ['queued', 'processing'], true)) {
            return;
        }

        $revising = $this->aiPlanPreview !== null;
        $this->aiPreviewRequest = null;
        if ($status === 'ready') {
            $this->aiPlanPreview = Crypt::decrypt($result['plan']);
            $this->aiRevisionInstructions = '';
            $this->aiFeedback = $revising
                ? 'Prévia atualizada pela IA. Revise as alterações antes de criar o projeto.'
                : 'Revise o plano antes de criar o projeto em rascunho.';
        } else {
            $error = $revising ? GenerateTenantBriefingPreview::REVISION_ERROR : GenerateTenantBriefingPreview::ERROR;
            if ($status === null) {
                $error = $revising
                    ? 'A solicitação expirou. A prévia anterior foi mantida. Tente aplicar os ajustes novamente.'
                    : 'A solicitação expirou. Seu briefing foi mantido. Clique em Gerar prévia para tentar novamente.';
            }
            $this->addError($revising ? 'aiRevisionInstructions' : 'aiBriefing', $result['message'] ?? $error);
        }
        Cache::forget($key);
    }

    private function previewCacheKey(): string
    {
        return 'tenant-briefing-preview:' . auth()->id() . ':' . $this->aiPreviewRequest;
    }

    public function confirmAiPlan(): void
    {
        $this->authorizeSuperAdmin();
        if ($this->aiPreviewRequest !== null) {
            return;
        }
        $this->resetErrorBag('aiBriefing');
        if (!is_array($this->aiPlanPreview)) {
            $this->addError('aiBriefing', 'Gere e revise a prévia antes de confirmar.');

            return;
        }

        $images = $this->validate([
            'companyLogo' => 'nullable|image|mimes:jpeg,png,webp|max:2048',
            'salesMaterials' => 'array|max:8',
            'salesMaterials.*' => 'array:title,description,file',
            'salesMaterials.*.title' => 'required|string|max:80',
            'salesMaterials.*.description' => 'required|string|max:300',
            'salesMaterials.*.file' => 'required|image|mimes:jpeg,png|max:2048',
        ]);

        try {
            $summary = app(AiAutoSetupService::class)->executeTenantPlan(
                $this->aiPlanPreview,
                auth()->user(),
                $images['companyLogo'] ?? null,
                $images['salesMaterials'] ?? [],
            );
        } catch (InvalidArgumentException $e) {
            $this->addError('aiBriefing', $e->getMessage());

            return;
        }

        $this->registeredDomain = $summary['registered_domain'] ?? null;
        $this->createdSummary = $summary;
        $this->aiPlanPreview = null;
        $this->aiBriefing = '';
        $this->aiRevisionInstructions = '';
        $this->reset('companyLogo', 'salesMaterials');
    }

    public function addSalesMaterial(): void
    {
        $this->authorizeSuperAdmin();
        if (count($this->salesMaterials) < 8) {
            $this->salesMaterials[] = ['title' => '', 'description' => '', 'file' => null];
        }
    }

    public function removeSalesMaterial(int $index): void
    {
        $this->authorizeSuperAdmin();
        unset($this->salesMaterials[$index]);
        $this->resetValidation();
    }

    public function addCompanyApproach(): void
    {
        $this->authorizeSuperAdmin();
        if ($this->aiPlanPreview !== null && $this->aiPreviewRequest === null
            && count($this->aiPlanPreview['company_profile']['abordagens_segmento'] ?? []) < \App\Services\Prospecting\ApproachProfile::MAX_OVERRIDES) {
            $this->aiPlanPreview['company_profile']['abordagens_segmento'][] = ['segmentos' => '', 'foco' => '', 'exemplos' => ''];
        }
    }

    public function removeCompanyApproach(int $index): void
    {
        $this->authorizeSuperAdmin();
        if ($this->aiPreviewRequest === null) {
            unset($this->aiPlanPreview['company_profile']['abordagens_segmento'][$index]);
        }
    }

    public function updatedAiBriefing(): void
    {
        if ($this->aiPreviewRequest !== null) {
            Cache::forget($this->previewCacheKey());
            $this->aiPreviewRequest = null;
        }
        $this->aiPlanPreview = null;
        $this->aiRevisionInstructions = '';
        $this->aiFeedback = '';
        $this->reset('companyLogo', 'salesMaterials');
        $this->resetErrorBag('aiRevisionInstructions');
    }

    public function applyPlanToForm(): void
    {
        $this->authorizeSuperAdmin();
        if ($this->aiPreviewRequest !== null || !is_array($this->aiPlanPreview)) {
            return;
        }

        $p = $this->aiPlanPreview;
        $this->templateSlug = (string) ($p['template_slug'] ?? 'atendimento');
        $this->empresaNome = (string) ($p['empresa_nome'] ?? '');
        $this->whatsapp = (string) ($p['whatsapp'] ?? '');
        $this->country = (string) ($p['country'] ?? 'BR');
        $this->cidade = (string) ($p['cidade'] ?? '');
        $this->descricaoEmpresa = (string) ($p['descricao_empresa'] ?? '');
        $this->modulos = (array) ($p['modulos'] ?? ['dashboard', 'leads', 'chat', 'agenda', 'empresa']);
        $this->ownerName = (string) ($p['owner_name'] ?? '');
        $this->ownerEmail = (string) ($p['owner_email'] ?? '');
        if ($this->ownerPassword === '') {
            $this->ownerPassword = Str::password(12, true, true, false, false);
        }
        $this->monthlyCostUsdLimit = isset($p['monthly_cost_usd_limit']) && is_numeric($p['monthly_cost_usd_limit'])
            ? (string) $p['monthly_cost_usd_limit']
            : '';
        $this->implantationFeeBrl = isset($p['implantation_fee_brl']) && is_numeric($p['implantation_fee_brl'])
            ? number_format((float) $p['implantation_fee_brl'], 2, ',', '')
            : '';
        $this->aiMode = false;
        $this->quickMode = true;
    }

    /** Registers a custom subdomain/domain right on the post-creation success screen. */
    public function registerCreatedDomain(): void
    {
        $this->authorizeSuperAdmin();
        if (!$this->createdSummary || empty($this->createdSummary['empresa_id'])) {
            return;
        }

        $hostname = trim($this->quickDomainHostname);
        if ($hostname === '') {
            $this->addError('quickDomainHostname', 'Informe o domínio ou subdomínio (ex.: cliente.suaplataforma.com).');

            return;
        }

        $empresa = Empresa::findOrFail((int) $this->createdSummary['empresa_id']);
        $domainService = app(DomainService::class);

        try {
            $brand = $empresa->brand;
            if (!$brand) {
                $brandSlug = Str::slug($empresa->nome) . '-' . Str::lower(Str::random(4));
                $brand = $domainService->createBrand([
                    'slug' => $brandSlug,
                    'nome' => $empresa->nome,
                    'modulos' => $empresa->modulos_habilitados,
                ]);
                $empresa->update(['brand_id' => $brand->id]);
            }

            $tipo = in_array($this->quickDomainTipo, [Domain::TYPE_TENANT_SUBDOMAIN, Domain::TYPE_TENANT_CUSTOM], true)
                ? $this->quickDomainTipo
                : Domain::TYPE_TENANT_SUBDOMAIN;

            $domain = $domainService->register($brand, $hostname, $tipo, $empresa, $empresa->modulos_habilitados);
        } catch (InvalidArgumentException $e) {
            $this->addError('quickDomainHostname', $e->getMessage());

            return;
        }

        app(AuditLogger::class)->record(
            action: 'domain.registered',
            actor: auth()->user(),
            empresa: $empresa,
            brand: $brand,
            targetType: 'domain',
            targetId: $domain->id,
            context: ['hostname' => $domain->hostname, 'tipo' => $domain->tipo, 'origin' => 'post_create_inline'],
        );

        $dns = $domain->dnsInstructions();
        $this->registeredDomain = [
            'hostname' => $domain->hostname,
            'tipo' => $domain->tipo,
            'txt_host' => $dns['txt']['host'],
            'txt_value' => $dns['txt']['value'],
            'cname_host' => $dns['cname']['host'] ?? null,
            'cname_target' => $dns['cname']['target'] ?? null,
        ];
        $this->quickDomainHostname = '';
    }

    public function selectTemplate(string $slug): void
    {
        $this->authorizeSuperAdmin();
        $this->templateSlug = $slug;
        $this->applyTemplateDefaults($slug);
    }

    public function updatedTemplateSlug(string $value): void
    {
        $this->authorizeSuperAdmin();
        $this->applyTemplateDefaults($value);
    }

    public function setOwnerMode(string $mode): void
    {
        $this->authorizeSuperAdmin();
        if (in_array($mode, ['new', 'existing'], true)) {
            $this->ownerMode = $mode;
            $this->resetValidation();
        }
    }

    public function generatePassword(): void
    {
        $this->authorizeSuperAdmin();
        $this->ownerPassword = Str::password(12, true, true, false, false);
        $this->resetErrorBag('ownerPassword');
    }

    public function setWizardMode(bool $quick): void
    {
        $this->authorizeSuperAdmin();
        $this->aiMode = false;
        $this->quickMode = $quick;
        $this->resetValidation();
    }

    public function goToStep(int $targetStep): void
    {
        $this->authorizeSuperAdmin();
        if ($this->createdSummary !== null) {
            return;
        }
        $this->aiMode = false;
        $this->quickMode = false;
        $targetStep = max(1, min(4, $targetStep));
        if ($targetStep <= $this->step) {
            $this->step = $targetStep;
            $this->resetValidation();

            return;
        }

        // Validate every intermediate step when jumping forward.
        for ($s = $this->step; $s < $targetStep; $s++) {
            $this->validateStep($s);
        }

        $this->step = $targetStep;
    }

    public function nextStep(): void
    {
        $this->authorizeSuperAdmin();
        $this->aiMode = false;
        $this->quickMode = false;
        $this->validateStep($this->step);
        if ($this->step < 4) {
            $this->step++;
        }
    }

    public function previousStep(): void
    {
        $this->authorizeSuperAdmin();
        $this->aiMode = false;
        $this->quickMode = false;
        if ($this->step > 1) {
            $this->step--;
            $this->resetValidation();
        }
    }

    public function createTenant(): void
    {
        $this->authorizeSuperAdmin();

        $this->validateStep(1);
        $this->validateStep(2);
        $this->validateStep(3);
        $this->validateStep(4);

        $modulos = array_values(array_unique(array_merge(['dashboard'], $this->modulos)));
        $templateSlug = $this->templateSlug === 'custom' ? null : $this->templateSlug;

        $ownerData = $this->ownerMode === 'new'
            ? [
                'mode' => 'new',
                'name' => trim($this->ownerName),
                'email' => strtolower(trim($this->ownerEmail)),
                'password' => $this->ownerPassword,
            ]
            : [
                'mode' => 'existing',
                'user_id' => $this->existingOwnerId !== '' ? (int) $this->existingOwnerId : null,
                'email' => $this->existingOwnerEmail !== '' ? strtolower(trim($this->existingOwnerEmail)) : null,
            ];

        $feeCents = $this->parseBrlToCents($this->implantationFeeBrl);

        $quotaData = [
            'monthly_agent_runs_limit' => $this->monthlyAgentRunsLimit !== '' ? (int) $this->monthlyAgentRunsLimit : null,
            'monthly_delegations_limit' => $this->monthlyDelegationsLimit !== '' ? (int) $this->monthlyDelegationsLimit : null,
            'monthly_cost_usd_limit' => $this->monthlyCostUsdLimit !== '' ? (float) str_replace(',', '.', $this->monthlyCostUsdLimit) : null,
            'implantation_fee_cents' => $feeCents,
            'implantation_status' => $this->implantationStatus,
            'implantation_notes' => trim($this->implantationNotes) !== '' ? trim($this->implantationNotes) : null,
        ];

        $plainPassword = $this->ownerMode === 'new' ? $this->ownerPassword : null;

        try {
            $result = DB::transaction(function () use ($ownerData, $templateSlug, $modulos, $quotaData) {
                $provisioned = app(TenantProvisioner::class)->provisionWithOwner($ownerData, $templateSlug, [
                    'empresa_nome' => trim($this->empresaNome),
                    'whatsapp' => trim($this->whatsapp) !== '' ? trim($this->whatsapp) : null,
                    'country' => $this->country,
                    'cidade' => trim($this->cidade) !== '' ? trim($this->cidade) : null,
                    'descricao_empresa' => trim($this->descricaoEmpresa) !== '' ? trim($this->descricaoEmpresa) : null,
                    'anthropic_api_key' => trim($this->anthropicApiKey) !== '' ? trim($this->anthropicApiKey) : null,
                    'brand_id' => $this->brandId !== '' ? (int) $this->brandId : null,
                    'modulos' => $modulos,
                    'bot_ativo' => !$this->agencyDraft && $this->botAtivo,
                    'agent_engine_ativo' => !$this->agencyDraft && $this->agentEngineAtivo,
                    'publish_template' => !$this->agencyDraft,
                    'create_knowledge_base' => $this->createKnowledgeBase,
                    'quota' => $quotaData,
                ]);
                if ($this->aiPlanPreview !== null) {
                    $provisioned['empresa']->update(BriefingCompanyProfile::attributes(
                        (array) ($this->aiPlanPreview['company_profile'] ?? []),
                    ));
                }
                if ($this->agencyDraft) {
                    app(ProjectDeployment::class)->start($provisioned['empresa'], auth()->user(), $templateSlug);
                }

                return $provisioned;
            });
        } catch (InvalidArgumentException $e) {
            $msg = $e->getMessage();
            if (str_contains(mb_strtolower($msg), 'e-mail') || str_contains(mb_strtolower($msg), 'usuário') || str_contains(mb_strtolower($msg), 'proprietário') || str_contains(mb_strtolower($msg), 'senha')) {
                $field = $this->ownerMode === 'new' ? 'ownerEmail' : 'existingOwnerEmail';
                $this->addError($field, $msg);
                $this->step = 3;
            } else {
                $this->addError('empresaNome', $msg);
                $this->step = 2;
            }

            return;
        }

        /** @var Empresa $empresa */
        $empresa = $result['empresa'];
        /** @var User $owner */
        $owner = $result['owner'];

        app(AuditLogger::class)->record(
            action: $templateSlug !== null ? 'superadmin.tenant_provisioned_from_template' : 'superadmin.tenant_provisioned_custom',
            actor: auth()->user(),
            empresa: $empresa,
            targetType: 'empresa',
            targetId: $empresa->id,
            context: [
                'template' => $templateSlug ?? 'custom',
                'owner_id' => $owner->id,
                'owner_created' => (bool) $result['owner_created'],
                'brand_id' => $empresa->brand_id,
                'agent_engine_ativo' => (bool) $empresa->agent_engine_ativo,
                'modules_count' => count($modulos),
            ],
            ipAddress: request()->ip(),
        );

        $this->createdSummary = [
            'empresa_id' => $empresa->id,
            'empresa_nome' => $empresa->nome,
            'empresa_slug' => $empresa->slug,
            'country' => $empresa->country,
            'currency' => $empresa->currency,
            'brand_nome' => $result['brand']?->nome ?? 'Marca padrão da plataforma',
            'template_slug' => $templateSlug ?? 'custom',
            'modulos' => $modulos,
            'owner_name' => $owner->name,
            'owner_email' => $owner->email,
            'owner_created' => (bool) $result['owner_created'],
            'owner_password' => $plainPassword,
            'agent_nome' => $result['agent']?->nome,
            'workflow_nome' => $result['workflow']?->nome,
            'knowledge_base_nome' => $result['knowledge_base']?->nome,
            'custom_fields_count' => (int) ($result['custom_fields_count'] ?? 0),
            'agent_engine_ativo' => (bool) $empresa->agent_engine_ativo,
            'has_quota' => $result['quota'] !== null,
            'deployment_draft' => $this->agencyDraft,
        ];

        // Clear secrets from form properties immediately.
        $this->ownerPassword = '';
        $this->anthropicApiKey = '';
    }

    public function startAnother(): void
    {
        $this->authorizeSuperAdmin();
        $this->reset();
        $this->templateSlug = 'atendimento';
        $this->country = 'BR';
        $this->ownerMode = 'new';
        $this->botAtivo = true;
        $this->implantationStatus = 'none';
        $this->applyTemplateDefaults($this->templateSlug);
    }

    private function applyTemplateDefaults(string $slug): void
    {
        if ($slug === 'custom') {
            $this->modulos = ['dashboard', 'leads', 'chat', 'agenda', 'empresa'];
            $this->createKnowledgeBase = true;
            $this->agentEngineAtivo = false;

            return;
        }

        $tpl = SolutionTemplate::where('slug', $slug)->where('ativo', true)->first();
        if (!$tpl) {
            return;
        }

        $cfg = (array) $tpl->config;
        $tplModules = array_values(array_intersect(
            ModuleRegistry::ALL,
            (array) ($cfg['modulos'] ?? ['dashboard', 'leads', 'chat', 'agenda', 'empresa'])
        ));
        if (!in_array('dashboard', $tplModules, true)) {
            array_unshift($tplModules, 'dashboard');
        }
        $this->modulos = $tplModules;

        $hasAgent = !empty($cfg['agent']) && is_array($cfg['agent']);
        $this->createKnowledgeBase = $hasAgent;
        $this->agentEngineAtivo = $hasAgent;
    }

    private function validateStep(int $step): void
    {
        if ($step === 1) {
            $validSlugs = SolutionTemplate::where('ativo', true)->pluck('slug')->push('custom')->all();
            $this->validate([
                'templateSlug' => ['required', 'string', 'in:' . implode(',', $validSlugs)],
            ], [
                'templateSlug.in' => 'Selecione um template válido ou a opção personalizada.',
            ]);

            return;
        }

        if ($step === 2) {
            $this->validate([
                'empresaNome' => ['required', 'string', 'min:2', 'max:120'],
                'whatsapp' => ['nullable', 'string', 'max:20'],
                'country' => ['required', 'in:BR,AR'],
                'cidade' => ['nullable', 'string', 'max:100'],
                'descricaoEmpresa' => ['nullable', 'string', 'max:1000'],
                'brandId' => ['nullable', 'integer', 'exists:brands,id'],
                'modulos' => ['required', 'array', 'min:1'],
                'modulos.*' => ['string', 'in:' . implode(',', ModuleRegistry::ALL)],
            ], [
                'empresaNome.required' => 'Informe o nome da empresa.',
                'empresaNome.min' => 'O nome da empresa deve ter pelo menos 2 caracteres.',
                'modulos.required' => 'Selecione ao menos um módulo.',
            ]);

            return;
        }

        if ($step === 3) {
            if ($this->ownerMode === 'new') {
                $this->ownerEmail = strtolower(trim($this->ownerEmail));
                $this->validate([
                    'ownerName' => ['required', 'string', 'min:2', 'max:120'],
                    'ownerEmail' => ['required', 'email', 'max:255', 'unique:users,email'],
                    'ownerPassword' => ['required', 'string', 'min:8', 'max:128'],
                ], [
                    'ownerName.required' => 'Informe o nome completo do proprietário.',
                    'ownerEmail.required' => 'Informe o e-mail de login do proprietário.',
                    'ownerEmail.email' => 'Informe um e-mail válido.',
                    'ownerEmail.unique' => 'Este e-mail já está cadastrado. Troque para "Vincular usuário existente" ou use outro e-mail.',
                    'ownerPassword.required' => 'Defina ou gere uma senha inicial (mínimo 8 caracteres).',
                    'ownerPassword.min' => 'A senha inicial deve ter pelo menos 8 caracteres.',
                ]);

                return;
            }

            if ($this->existingOwnerId === '' && trim($this->existingOwnerEmail) === '') {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'existingOwnerEmail' => 'Selecione um usuário na lista ou informe o e-mail de um usuário existente.',
                ]);
            }

            $user = $this->existingOwnerId !== ''
                ? User::find((int) $this->existingOwnerId)
                : User::where('email', strtolower(trim($this->existingOwnerEmail)))->first();

            if (!$user) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'existingOwnerEmail' => 'Usuário proprietário não encontrado.',
                ]);
            }

            if ($user->empresa()->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'existingOwnerEmail' => 'Este usuário já é proprietário principal de outra empresa. Escolha outro usuário ou crie uma nova conta.',
                ]);
            }

            return;
        }

        if ($step === 4) {
            $this->anthropicApiKey = trim($this->anthropicApiKey);
            $this->validate([
                'monthlyAgentRunsLimit' => ['nullable', 'integer', 'min:1', 'max:10000000'],
                'monthlyDelegationsLimit' => ['nullable', 'integer', 'min:1', 'max:10000000'],
                'monthlyCostUsdLimit' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
                'implantationStatus' => ['required', 'in:' . implode(',', TenantQuota::IMPLANTATION_STATUSES)],
                'implantationNotes' => ['nullable', 'string', 'max:255'],
                'anthropicApiKey' => ['nullable', 'string', 'max:255', 'regex:' . AnthropicKeyResolver::KEY_PATTERN],
            ], [
                'anthropicApiKey.regex' => __('messages.anthropic_key_invalid_format'),
            ]);
        }
    }

    private function parseBrlToCents(string $raw): int
    {
        $clean = trim($raw);
        if ($clean === '') {
            return 0;
        }

        // Accept formats like "1500", "1500,50", "1.500,50", "1500.50"
        $clean = preg_replace('/[^\d.,]/', '', $clean) ?? '';
        if ($clean === '') {
            return 0;
        }

        if (str_contains($clean, ',')) {
            $clean = str_replace('.', '', $clean);
            $clean = str_replace(',', '.', $clean);
        }

        return max(0, (int) round(((float) $clean) * 100));
    }

    private function authorizeSuperAdmin(): void
    {
        abort_unless(app(RoleAccessService::class)->isSuperAdmin(auth()->user()), 403);
    }

    public function render()
    {
        $this->authorizeSuperAdmin();

        $templates = SolutionTemplate::where('ativo', true)->orderBy('id')->get();
        $brands = Brand::orderBy('nome')->get(['id', 'nome', 'slug']);
        $eligibleUsers = User::whereDoesntHave('empresa')
            ->orderBy('name')
            ->limit(100)
            ->get(['id', 'name', 'email', 'is_master_admin']);

        $selectedTemplate = $this->templateSlug !== 'custom'
            ? $templates->firstWhere('slug', $this->templateSlug)
            : null;

        $selectedBrand = $this->brandId !== ''
            ? $brands->firstWhere('id', (int) $this->brandId)
            : null;

        $selectedExistingOwner = null;
        if ($this->ownerMode === 'existing') {
            if ($this->existingOwnerId !== '') {
                $selectedExistingOwner = $eligibleUsers->firstWhere('id', (int) $this->existingOwnerId);
            } elseif (trim($this->existingOwnerEmail) !== '') {
                $selectedExistingOwner = User::where('email', strtolower(trim($this->existingOwnerEmail)))->first(['id', 'name', 'email']);
            }
        }

        return view('livewire.admin.create-tenant-wizard', [
            'templates' => $templates,
            'brands' => $brands,
            'eligibleUsers' => $eligibleUsers,
            'selectedTemplate' => $selectedTemplate,
            'selectedBrand' => $selectedBrand,
            'selectedExistingOwner' => $selectedExistingOwner,
            'moduleLabels' => self::MODULE_LABELS,
            'implantationLabels' => self::IMPLANTATION_LABELS,
            'transcriptionConfigured' => app(AiAutoSetupService::class)->isTranscriptionConfigured(),
        ]);
    }
}
