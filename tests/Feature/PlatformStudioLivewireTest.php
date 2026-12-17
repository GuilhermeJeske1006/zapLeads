<?php

namespace Tests\Feature;

use App\Livewire\Platform\AgentsManager;
use App\Livewire\Platform\DomainsManager;
use App\Livewire\Platform\IntegrationsManager;
use App\Livewire\Platform\KnowledgeManager;
use App\Livewire\Platform\WorkflowsManager;
use App\Models\Agent;
use App\Models\ApprovalRequest;
use App\Models\Brand;
use App\Models\Domain;
use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\Integration;
use App\Models\KnowledgeBase;
use App\Models\Tool;
use App\Models\ToolRun;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Support\Net\DnsResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class PlatformStudioLivewireTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(DnsResolver::class, new class extends DnsResolver {
            public function resolve(string $host): array
            {
                return strtolower($host) === 'erp.cliente.example' ? ['93.184.216.34'] : [];
            }
        });
    }

    public function test_studio_tabs_render_and_agents_manager_handles_draft_publish_rollback_and_rbac(): void
    {
        [$owner, $empresa] = $this->userWithEmpresa();
        $superadmin = $this->createSuperadmin();

        // Tenant user sees only Conhecimento, Membros, and Operações on /plataforma; admin-only tabs return 403.
        foreach (['conhecimento', 'membros', 'operacoes'] as $tab) {
            $this->actingAs($owner)->get("/plataforma?tab={$tab}")->assertOk();
        }
        foreach (['agentes', 'integracoes', 'workflows', 'templates'] as $blockedTab) {
            $this->actingAs($owner)->get("/plataforma?tab={$blockedTab}")->assertForbidden();
        }

        // Superadmin accesses all studio tabs for the company via /admin/empresas/{empresa}/plataforma.
        foreach (['agentes', 'integracoes', 'workflows', 'templates', 'conhecimento', 'operacoes'] as $tab) {
            $this->actingAs($superadmin)
                ->get(route('admin.tenants.studio', ['empresa' => $empresa->id, 'tab' => $tab]))
                ->assertOk();
        }

        config(['agents.engine_enabled' => true]);
        // Superadmin creates agent, publishes v1, edits & publishes v2, rolls back to v1, and toggles engine.
        Livewire::actingAs($superadmin)
            ->test(AgentsManager::class, ['empresa' => $empresa])
            ->set('novoNome', 'Consultor IA')
            ->set('novasInstrucoes', 'Instrução v1')
            ->call('createAgent')
            ->call('publish')
            ->set('instrucoes', 'Instrução v2 atualizada')
            ->call('saveDraft')
            ->call('publish')
            ->call('rollback', 1)
            ->call('toggleEngine');

        $agent = Agent::where('empresa_id', $empresa->id)->firstOrFail();
        $this->assertSame('Instrução v1', $agent->publishedVersion()?->config['instrucoes']);
        $this->assertTrue((bool) $empresa->fresh()->agent_engine_ativo);

        // Tenant owner and operator CANNOT access AgentsManager (403).
        Livewire::actingAs($owner)
            ->test(AgentsManager::class, ['empresa' => $empresa])
            ->assertForbidden();

        $operator = User::factory()->create(['onboarding_completed_at' => now()]);
        EmpresaUser::create(['empresa_id' => $empresa->id, 'user_id' => $operator->id, 'role' => EmpresaUser::ROLE_OPERATOR]);

        Livewire::actingAs($operator)
            ->test(AgentsManager::class, ['empresa' => $empresa])
            ->assertForbidden();
    }

    public function test_integrations_manager_creates_encrypted_integration_registers_tool_and_handles_approvals(): void
    {
        [$owner, $empresa] = $this->userWithEmpresa();
        $superadmin = $this->createSuperadmin();
        $agent = Agent::create(['empresa_id' => $empresa->id, 'nome' => 'Agente 1']);

        Livewire::actingAs($owner)
            ->test(IntegrationsManager::class, ['empresa' => $empresa])
            ->assertForbidden();

        Livewire::actingAs($superadmin)
            ->test(IntegrationsManager::class, ['empresa' => $empresa])
            ->set('intNome', 'ERP Principal')
            ->set('intBaseUrl', 'https://erp.cliente.example')
            ->set('intAuthType', Integration::AUTH_BEARER)
            ->set('intSecretToken', 'super-secret-livewire-token')
            ->call('createIntegration')
            ->set('toolName', 'buscar_contatos')
            ->set('toolDescription', 'Busca contatos do tenant')
            ->set('toolHandlerType', Tool::HANDLER_INTERNAL)
            ->set('toolInternalAction', 'search_contacts')
            ->set('toolRisk', Tool::RISK_READ_ONLY)
            ->call('registerTool');

        $integration = Integration::where('empresa_id', $empresa->id)->firstOrFail();
        $this->assertStringNotContainsString('super-secret-livewire-token', (string) $integration->getRawOriginal('credentials_encrypted'));

        $tool = Tool::where('empresa_id', $empresa->id)->where('name', 'buscar_contatos')->firstOrFail();

        $toolRun = ToolRun::create([
            'empresa_id' => $empresa->id,
            'tool_id' => $tool->id,
            'agent_id' => $agent->id,
            'tool_name' => $tool->name,
            'status' => ToolRun::STATUS_WAITING_APPROVAL,
            'payload_hash' => hash('sha256', '{}'),
            'input_redacted' => [],
        ]);

        $approval = ApprovalRequest::create([
            'empresa_id' => $empresa->id,
            'tool_run_id' => $toolRun->id,
            'tool_id' => $tool->id,
            'agent_id' => $agent->id,
            'payload_hash' => hash('sha256', '{}'),
            'payload_snapshot' => [],
            'status' => ApprovalRequest::STATUS_PENDING,
            'expires_at' => now()->addMinutes(30),
        ]);

        Livewire::actingAs($superadmin)
            ->test(IntegrationsManager::class, ['empresa' => $empresa])
            ->set('attachAgentId', $agent->id)
            ->set('attachToolId', $tool->id)
            ->call('attachTool')
            ->call('approveRequest', $approval->id);

        $this->assertSame(ApprovalRequest::STATUS_APPROVED, $approval->fresh()->status);
        $this->assertDatabaseHas('agent_tools', ['agent_id' => $agent->id, 'tool_id' => $tool->id, 'empresa_id' => $empresa->id]);
    }

    public function test_workflows_and_knowledge_managers_perform_crud_and_isolated_search(): void
    {
        [$owner, $empresa] = $this->userWithEmpresa();
        $superadmin = $this->createSuperadmin();

        // WorkflowsManager (Superadmin only)
        Livewire::actingAs($owner)
            ->test(WorkflowsManager::class, ['empresa' => $empresa])
            ->assertForbidden();

        Livewire::actingAs($superadmin)
            ->test(WorkflowsManager::class, ['empresa' => $empresa])
            ->set('novoNome', 'Qualificação Web')
            ->set('novaDefinicaoJson', json_encode(['entry_step' => 'fim', 'steps' => ['fim' => ['type' => 'end']]]))
            ->call('createWorkflow')
            ->call('publish');

        $wf = Workflow::where('empresa_id', $empresa->id)->firstOrFail();
        $this->assertNotNull($wf->published_version_id);

        $waitingRun = WorkflowRun::create([
            'empresa_id' => $empresa->id,
            'workflow_id' => $wf->id,
            'workflow_version_id' => $wf->published_version_id,
            'correlation_id' => (string) Str::uuid(),
            'status' => WorkflowRun::STATUS_WAITING,
            'current_step_id' => 'fim',
            'state' => [],
            'checkpoints' => [],
        ]);

        Livewire::actingAs($superadmin)
            ->test(WorkflowsManager::class, ['empresa' => $empresa])
            ->call('cancelRun', $waitingRun->id);

        $this->assertSame(WorkflowRun::STATUS_CANCELLED, $waitingRun->fresh()->status);

        // KnowledgeManager (tenant owner retains access)
        Livewire::actingAs($owner)
            ->test(KnowledgeManager::class, ['empresa' => $empresa])
            ->set('novaBaseNome', 'Políticas')
            ->call('createBase')
            ->set('docTitulo', 'Garantia')
            ->set('docConteudo', 'Garantia estendida de 24 meses para equipamentos industriais.')
            ->call('ingestDocument')
            ->set('consultaTeste', 'garantia 24 meses')
            ->call('testSearch')
            ->assertSee('Garantia');

        $this->assertSame(1, KnowledgeBase::where('empresa_id', $empresa->id)->count());
    }

    public function test_domains_manager_restricted_to_superadmin_and_manages_brand_and_domain_lifecycle(): void
    {
        [$regularUser] = $this->userWithEmpresa();
        $superadmin = User::factory()->create(['onboarding_completed_at' => now()]);
        $superadmin->forceFill(['is_master_admin' => true])->save();
        Empresa::create([
            'user_id' => $superadmin->id,
            'nome' => 'Root',
            'slug' => 'root-' . Str::lower(Str::random(6)),
            'whatsapp' => '+5547999990001',
            'ativo' => true,
        ]);

        // Regular user forbidden on /admin/dominios and DomainsManager component.
        $this->actingAs($regularUser)->get('/admin/dominios')->assertForbidden();
        Livewire::actingAs($regularUser)->test(DomainsManager::class)->assertForbidden();

        // Superadmin renders page and creates brand + registers & disables domain.
        $this->actingAs($superadmin)->get('/admin/dominios')->assertOk();

        Livewire::actingAs($superadmin)
            ->test(DomainsManager::class)
            ->set('brandSlug', 'parceiro-alpha')
            ->set('brandNome', 'Parceiro Alpha')
            ->call('createBrand')
            ->set('domainHostname', 'app.parceiroalpha.example')
            ->set('domainTipo', Domain::TYPE_PARTNER)
            ->call('registerDomain');

        $brand = Brand::where('slug', 'parceiro-alpha')->firstOrFail();
        $domain = Domain::where('hostname', 'app.parceiroalpha.example')->firstOrFail();
        $this->assertSame($brand->id, (int) $domain->brand_id);
        $this->assertSame(Domain::STATUS_PENDING, $domain->status);

        $oldToken = $domain->verification_token;
        Livewire::actingAs($superadmin)
            ->test(DomainsManager::class)
            ->call('disableDomain', $domain->id);

        $domain->refresh();
        $this->assertSame(Domain::STATUS_DISABLED, $domain->status);
        $this->assertNotSame($oldToken, $domain->verification_token);
    }

    public function test_basic_credentials_are_hidden_and_tool_preview_does_not_send_requests(): void
    {
        [, $empresa] = $this->userWithEmpresa();
        \Illuminate\Support\Facades\Http::fake();
        $form = Livewire::actingAs($this->createSuperadmin())
            ->test(IntegrationsManager::class, ['empresa' => $empresa])
            ->set('intNome', 'ERP Basic')->set('intBaseUrl', 'https://erp.cliente.example')
            ->set('intAuthType', 'basic')->set('intUsername', 'demo')->set('intSecretToken', 'example')
            ->call('createIntegration')->assertHasNoErrors()->assertSet('intSecretToken', '');
        $connection = $empresa->integrations()->sole();
        $this->assertSame(['Authorization' => 'Basic '.base64_encode('demo:example')], $connection->authHeaders());
        $form->call('toggleIntegration', $connection->id);
        $this->assertFalse($connection->fresh()->ativo);
        $form->set('toolName', 'lookup_item')->set('toolDescription', 'Consulta de estoque')
            ->set('toolHandlerType', 'http')->set('toolIntegrationId', $connection->id)
            ->set('toolHttpPath', '/stock/{sku}')->set('toolMapping', '{"codigo":"sku"}')
            ->set('responseMapping', '{"estoque":"produto.saldo"}')
            ->set('toolInputSchemaJson', '{"type":"object","properties":{"codigo":{"type":"string"}},"required":["codigo"]}')
            ->call('registerTool')->assertHasNoErrors();
        $tool = $empresa->tools()->sole();
        $this->assertSame(['estoque' => 'produto.saldo'], $tool->operation['response_mapping']);
        $form->call('previewTool', $tool->id)->assertHasErrors('sampleInput')
            ->set('sampleInput', '{"codigo":"A 32"}')->call('previewTool', $tool->id)
            ->assertHasNoErrors()->assertSee('/stock/A%2032')
            ->assertDontSee(base64_encode('demo:example'));
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_integrations_manager_supports_none_and_api_key_auth_without_error(): void
    {
        [, $empresa] = $this->userWithEmpresa();
        $superadmin = $this->createSuperadmin();

        Livewire::actingAs($superadmin)
            ->test(IntegrationsManager::class, ['empresa' => $empresa])
            ->set('intNome', 'Webhook Aberto')
            ->set('intBaseUrl', 'https://erp.cliente.example')
            ->set('intAuthType', Integration::AUTH_NONE)
            ->call('createIntegration')
            ->assertHasNoErrors();

        Livewire::actingAs($superadmin)
            ->test(IntegrationsManager::class, ['empresa' => $empresa])
            ->set('intNome', 'ERP ApiKey')
            ->set('intBaseUrl', 'https://erp.cliente.example')
            ->set('intAuthType', Integration::AUTH_API_KEY)
            ->set('intAuthHeader', 'X-ERP-Key')
            ->set('intSecretToken', 'secret-api-key-123')
            ->call('createIntegration')
            ->assertHasNoErrors();

        $apiKeyInt = Integration::where('empresa_id', $empresa->id)->where('nome', 'ERP ApiKey')->firstOrFail();
        $this->assertSame(Integration::AUTH_API_KEY, $apiKeyInt->auth_type);
        $this->assertSame(['X-ERP-Key' => 'secret-api-key-123'], $apiKeyInt->authHeaders());
    }

    public function test_dashboard_hides_prospecting_widget_when_prospeccao_module_is_disabled(): void
    {
        [$owner, $empresa] = $this->userWithEmpresa([
            'modulos_habilitados' => ['dashboard', 'chat', 'empresa'],
        ]);

        $this->actingAs($owner)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee(route('prospeccao.index'), false);
    }

    /** @return array{0: User, 1: Empresa} */
    private function userWithEmpresa(array $overrides = []): array
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = Empresa::create(array_merge([
            'user_id' => $user->id,
            'nome' => 'Empresa ' . Str::random(5),
            'slug' => 'empresa-' . Str::lower(Str::random(8)),
            'whatsapp' => '+55479999' . random_int(10000, 99999),
            'ativo' => true,
        ], $overrides));

        return [$user, $empresa];
    }

    private function createSuperadmin(): User
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $user->forceFill(['is_master_admin' => true])->save();

        return $user;
    }
}
