<?php

namespace App\Livewire\Admin;

use App\Models\Brand;
use App\Models\Empresa;
use App\Models\SolutionTemplate;
use App\Models\TenantQuota;
use App\Models\User;
use App\Services\Operations\AuditLogger;
use App\Services\Operations\RoleAccessService;
use App\Services\Templates\TemplateCatalog;
use App\Services\Templates\TenantProvisioner;
use App\Services\WhiteLabel\ModuleRegistry;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Component;

/**
 * Superadmin guided 4-step wizard to create and provision a fully working Empresa (tenant):
 * 1) Solution template or custom blank setup
 * 2) Company profile, region, White Label brand, and enabled modules
 * 3) Owner account (create new user or link an eligible existing user)
 * 4) Automation flags, optional quotas/implantation control, review, and atomic provisioning.
 */
class CreateTenantWizard extends Component
{
    public int $step = 1;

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
    public string $monthlyAgentRunsLimit = '';
    public string $monthlyDelegationsLimit = '';
    public string $monthlyCostUsdLimit = '';
    public string $implantationFeeBrl = '';
    public string $implantationStatus = 'none';
    public string $implantationNotes = '';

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

    public function goToStep(int $targetStep): void
    {
        $this->authorizeSuperAdmin();
        if ($this->createdSummary !== null) {
            return;
        }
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
        $this->validateStep($this->step);
        if ($this->step < 4) {
            $this->step++;
        }
    }

    public function previousStep(): void
    {
        $this->authorizeSuperAdmin();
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
            $result = app(TenantProvisioner::class)->provisionWithOwner($ownerData, $templateSlug, [
                'empresa_nome' => trim($this->empresaNome),
                'whatsapp' => trim($this->whatsapp) !== '' ? trim($this->whatsapp) : null,
                'country' => $this->country,
                'cidade' => trim($this->cidade) !== '' ? trim($this->cidade) : null,
                'descricao_empresa' => trim($this->descricaoEmpresa) !== '' ? trim($this->descricaoEmpresa) : null,
                'brand_id' => $this->brandId !== '' ? (int) $this->brandId : null,
                'modulos' => $modulos,
                'bot_ativo' => $this->botAtivo,
                'agent_engine_ativo' => $this->agentEngineAtivo,
                'create_knowledge_base' => $this->createKnowledgeBase,
                'quota' => $quotaData,
            ]);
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
        ];

        // Clear password from form property immediately.
        $this->ownerPassword = '';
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
            $this->validate([
                'monthlyAgentRunsLimit' => ['nullable', 'integer', 'min:1', 'max:10000000'],
                'monthlyDelegationsLimit' => ['nullable', 'integer', 'min:1', 'max:10000000'],
                'monthlyCostUsdLimit' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
                'implantationStatus' => ['required', 'in:' . implode(',', TenantQuota::IMPLANTATION_STATUSES)],
                'implantationNotes' => ['nullable', 'string', 'max:255'],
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
        ]);
    }
}
