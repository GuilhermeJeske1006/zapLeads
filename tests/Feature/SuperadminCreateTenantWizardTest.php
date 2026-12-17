<?php

namespace Tests\Feature;

use Anthropic\Client as AnthropicClient;
use App\Livewire\Admin\CreateTenantWizard;
use App\Livewire\Platform\AgentsManager;
use App\Livewire\Platform\KnowledgeManager;
use App\Livewire\Platform\MembersManager;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Conversation;
use App\Models\CustomFieldDefinition;
use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\KnowledgeBase;
use App\Models\TenantQuota;
use App\Models\UsageRecord;
use App\Models\User;
use App\Models\Workflow;
use App\Services\Agents\AgentEngine;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class SuperadminCreateTenantWizardTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_superadmin_is_forbidden_from_create_tenant_route_and_wizard(): void
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        Empresa::create([
            'user_id' => $user->id,
            'nome' => 'Empresa Comum',
            'slug' => 'empresa-comum-' . Str::lower(Str::random(5)),
            'ativo' => true,
        ]);

        $this->actingAs($user)->get(route('admin.tenants.create'))->assertForbidden();
        Livewire::actingAs($user)->test(CreateTenantWizard::class)->assertForbidden();
    }

    public function test_superadmin_creates_full_company_with_new_owner_and_owner_can_sign_in_and_operate_immediately(): void
    {
        $superadmin = $this->createSuperadmin();
        $brand = Brand::create([
            'slug' => 'marca-parceira',
            'nome' => 'Marca Parceira',
            'cor_primaria' => '#2563eb',
            'tema' => 'dark',
        ]);

        // Entry points in Superadmin UI point clearly to the wizard.
        $this->actingAs($superadmin)
            ->get(route('admin.operations.index'))
            ->assertOk()
            ->assertSee('Nova Empresa')
            ->assertSee(route('admin.tenants.create'), false);

        $this->actingAs($superadmin)
            ->get(route('admin.agents.index'))
            ->assertOk()
            ->assertSee(route('admin.tenants.create'), false);

        $this->actingAs($superadmin)
            ->get(route('admin.tenants.create'))
            ->assertOk()
            ->assertSee('Assistente de Criação de Empresa');

        $password = 'SenhaForte1234';

        Livewire::actingAs($superadmin)
            ->test(CreateTenantWizard::class)
            // Step 1: Select template
            ->call('selectTemplate', 'qualificacao_imobiliaria')
            ->call('nextStep')
            ->assertSet('step', 2)
            // Step 2: Company data, brand, region, modules
            ->set('empresaNome', 'Imobiliária Estrela Sul')
            ->set('whatsapp', '+5411999990000')
            ->set('country', 'AR')
            ->set('cidade', 'Buenos Aires')
            ->set('descricaoEmpresa', 'Imobiliária focada em alto padrão.')
            ->set('brandId', (string) $brand->id)
            ->call('nextStep')
            ->assertSet('step', 3)
            // Step 3: New owner user
            ->set('ownerMode', 'new')
            ->set('ownerName', 'Carlos Mendes')
            ->set('ownerEmail', 'carlos@estrelasul.example')
            ->set('ownerPassword', $password)
            ->call('nextStep')
            ->assertSet('step', 4)
            // Step 4: Quotas & create
            ->set('agentEngineAtivo', true)
            ->set('createKnowledgeBase', true)
            ->set('monthlyAgentRunsLimit', '1000')
            ->set('monthlyDelegationsLimit', '200')
            ->set('monthlyCostUsdLimit', '45.50')
            ->set('implantationFeeBrl', '1.500,50')
            ->set('implantationStatus', 'pending')
            ->set('implantationNotes', 'Pacote imobiliário inicial')
            ->set('agencyDraft', false)
            ->call('createTenant')
            ->assertHasNoErrors()
            ->assertSee('Empresa criada')
            ->assertSee('Imobiliária Estrela Sul')
            ->assertSee('carlos@estrelasul.example')
            ->assertSee($password);

        // Verify all database records were created cleanly.
        $owner = User::where('email', 'carlos@estrelasul.example')->firstOrFail();
        $this->assertNotNull($owner->onboarding_completed_at);
        $this->assertNotNull($owner->email_verified_at);

        $empresa = Empresa::where('nome', 'Imobiliária Estrela Sul')->firstOrFail();
        $this->assertSame($owner->id, (int) $empresa->user_id);
        $this->assertSame($brand->id, (int) $empresa->brand_id);
        $this->assertSame('AR', $empresa->country);
        $this->assertSame('ARS', $empresa->currency);
        $this->assertSame('es', $empresa->locale);
        $this->assertSame('America/Argentina/Buenos_Aires', $empresa->timezone);
        $this->assertTrue((bool) $empresa->agent_engine_ativo);
        $this->assertTrue((bool) $empresa->bot_ativo);
        $this->assertSame('+5411999990000', $empresa->whatsapp);

        $this->assertDatabaseHas('empresa_users', [
            'empresa_id' => $empresa->id,
            'user_id' => $owner->id,
            'role' => EmpresaUser::ROLE_OWNER,
        ]);

        $agent = Agent::where('empresa_id', $empresa->id)->firstOrFail();
        $this->assertNotNull($agent->published_version_id);

        $kb = KnowledgeBase::where('empresa_id', $empresa->id)->firstOrFail();
        $this->assertSame([$kb->id], $agent->publishedVersion()?->config['base_conhecimento_ids']);

        $workflow = Workflow::where('empresa_id', $empresa->id)->firstOrFail();
        $this->assertNotNull($workflow->published_version_id);

        $this->assertSame(3, CustomFieldDefinition::where('empresa_id', $empresa->id)->count());

        $quota = TenantQuota::where('empresa_id', $empresa->id)->firstOrFail();
        $this->assertSame(1000, $quota->monthly_agent_runs_limit);
        $this->assertSame(200, $quota->monthly_delegations_limit);
        $this->assertEqualsWithDelta(45.50, $quota->monthly_cost_usd_limit, 0.001);
        $this->assertSame(150050, $quota->implantation_fee_cents);
        $this->assertSame('pending', $quota->implantation_status);

        // Audit log exists and NEVER leaks the password.
        $audit = AuditLog::where('action', 'superadmin.tenant_provisioned_from_template')
            ->where('empresa_id', $empresa->id)
            ->firstOrFail();
        $this->assertStringNotContainsString($password, json_encode($audit->context));

        // End-to-end: the newly created owner logs in and operates immediately without onboarding redirect!
        auth()->logout();
        $this->post('/login', [
            'email' => 'carlos@estrelasul.example',
            'password' => $password,
        ])->assertRedirect(route('dashboard', absolute: false));

        $this->actingAs($owner)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Imobiliária Estrela Sul');

        $this->actingAs($owner)
            ->get(route('empresa.edit'))
            ->assertOk()
            ->assertSee('Imobiliária Estrela Sul');

        $this->actingAs($owner)
            ->get(route('platform.studio'))
            ->assertOk()
            ->assertSee('Base Principal');

        $this->actingAs($owner)
            ->get(route('admin.tenants.create'))
            ->assertForbidden();
    }

    public function test_superadmin_creates_custom_blank_company_for_existing_user_without_completed_onboarding(): void
    {
        $superadmin = $this->createSuperadmin();
        $existingUser = User::factory()->create([
            'name' => 'Ana Costa',
            'email' => 'ana@existente.example',
            'onboarding_completed_at' => null,
        ]);

        Livewire::actingAs($superadmin)
            ->test(CreateTenantWizard::class)
            ->call('selectTemplate', 'custom')
            ->call('nextStep')
            ->set('empresaNome', 'Consultoria Costa')
            ->set('modulos', ['dashboard', 'leads', 'chat', 'empresa'])
            ->call('nextStep')
            ->call('setOwnerMode', 'existing')
            ->set('existingOwnerId', (string) $existingUser->id)
            ->call('nextStep')
            ->set('createKnowledgeBase', false)
            ->set('agentEngineAtivo', false)
            ->set('agencyDraft', false)
            ->call('createTenant')
            ->assertHasNoErrors()
            ->assertSee('Empresa criada')
            ->assertSee('Usuário existente vinculado');

        $empresa = Empresa::where('nome', 'Consultoria Costa')->firstOrFail();
        $this->assertSame($existingUser->id, (int) $empresa->user_id);
        $this->assertSame(0, Agent::where('empresa_id', $empresa->id)->count());
        $this->assertSame(0, Workflow::where('empresa_id', $empresa->id)->count());
        $this->assertSame(0, KnowledgeBase::where('empresa_id', $empresa->id)->count());
        $this->assertNotNull($existingUser->fresh()->onboarding_completed_at);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'superadmin.tenant_provisioned_custom',
            'empresa_id' => $empresa->id,
        ]);

        // The linked user can go directly to the dashboard.
        $this->actingAs($existingUser->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Consultoria Costa');
    }

    public function test_wizard_validates_duplicate_email_and_already_bound_owner_and_generates_password(): void
    {
        $superadmin = $this->createSuperadmin();
        $busyOwner = User::factory()->create([
            'email' => 'ocupado@empresa.example',
            'onboarding_completed_at' => now(),
        ]);
        Empresa::create([
            'user_id' => $busyOwner->id,
            'nome' => 'Empresa Existente',
            'slug' => 'empresa-existente-' . Str::lower(Str::random(5)),
            'ativo' => true,
        ]);

        $component = Livewire::actingAs($superadmin)
            ->test(CreateTenantWizard::class)
            ->call('nextStep')
            ->set('empresaNome', 'Nova Tentativa')
            ->call('nextStep')
            ->call('generatePassword');

        $this->assertGreaterThanOrEqual(12, strlen((string) $component->get('ownerPassword')));

        // Duplicate email in "new" mode is rejected cleanly at step 3.
        $component
            ->set('ownerMode', 'new')
            ->set('ownerName', 'Pessoa Duplicada')
            ->set('ownerEmail', 'ocupado@empresa.example')
            ->call('nextStep')
            ->assertHasErrors(['ownerEmail']);

        // Existing user who already owns an empresa is rejected cleanly.
        $component
            ->call('setOwnerMode', 'existing')
            ->set('existingOwnerEmail', 'ocupado@empresa.example')
            ->call('nextStep')
            ->assertHasErrors(['existingOwnerEmail']);

        $this->assertDatabaseMissing('empresas', ['nome' => 'Nova Tentativa']);
    }

    public function test_full_end_to_end_lifecycle_from_superadmin_login_to_owner_team_and_live_agent_reply(): void
    {
        config(['agents.engine_enabled' => true]);

        $superadmin = $this->createSuperadmin();

        // 1. Superadmin signs in and lands on /admin/operacoes.
        $this->post('/login', [
            'email' => $superadmin->email,
            'password' => 'password',
        ])->assertRedirect(route('admin.operations.index', absolute: false));

        // 2. Superadmin walks through all 4 steps (including stepper back/forward and password generation).
        $wizard = Livewire::actingAs($superadmin)
            ->test(CreateTenantWizard::class)
            ->call('selectTemplate', 'atendimento')
            ->call('nextStep')
            ->assertSet('step', 2)
            ->set('empresaNome', 'Clínica Vida Plena')
            ->set('whatsapp', '+5547998887766')
            ->set('cidade', 'Joinville - SC')
            ->set('descricaoEmpresa', 'Clínica médica com agendamento pelo WhatsApp.')
            ->call('previousStep')
            ->assertSet('step', 1)
            ->call('goToStep', 2)
            ->assertSet('step', 2)
            ->call('nextStep')
            ->assertSet('step', 3)
            ->set('ownerMode', 'new')
            ->set('ownerName', 'Dra. Juliana Alves')
            ->set('ownerEmail', 'juliana@vidaplena.example')
            ->call('generatePassword');

        $generatedPassword = (string) $wizard->get('ownerPassword');
        $this->assertGreaterThanOrEqual(12, strlen($generatedPassword));

        $wizard
            ->call('nextStep')
            ->assertSet('step', 4)
            ->set('agentEngineAtivo', true)
            ->set('createKnowledgeBase', true)
            ->set('monthlyAgentRunsLimit', '500')
            ->set('implantationFeeBrl', '900,00')
            ->set('implantationStatus', 'paid')
            ->set('agencyDraft', false)
            ->call('createTenant')
            ->assertHasNoErrors()
            ->assertSee('Empresa criada')
            ->assertSee($generatedPassword);

        // Resetting wizard via startAnother works cleanly for a next company.
        $wizard->call('startAnother')
            ->assertSet('step', 1)
            ->assertSet('createdSummary', null)
            ->assertSet('empresaNome', '');

        $empresa = Empresa::where('nome', 'Clínica Vida Plena')->firstOrFail();
        $owner = User::where('email', 'juliana@vidaplena.example')->firstOrFail();

        // 3. New company appears in /admin/operacoes with owner email and counts.
        $this->actingAs($superadmin)
            ->get(route('admin.operations.index'))
            ->assertOk()
            ->assertSee('Clínica Vida Plena')
            ->assertSee('juliana@vidaplena.example')
            ->assertSee('1 agente(s)');

        // 4. Superadmin opens every Studio tab for the new company and customizes the provisioned agent.
        foreach (['agentes', 'workflows', 'integracoes', 'templates', 'conhecimento', 'operacoes'] as $tab) {
            $this->actingAs($superadmin)
                ->get(route('admin.tenants.studio', ['empresa' => $empresa->id, 'tab' => $tab]))
                ->assertOk()
                ->assertSee('Clínica Vida Plena');
        }

        Livewire::actingAs($superadmin)
            ->test(AgentsManager::class, ['empresa' => $empresa])
            ->set('instrucoes', 'Responda dúvidas de convênios usando a base de conhecimento da Clínica Vida Plena.')
            ->call('saveDraft')
            ->call('publish')
            ->assertHasNoErrors();

        // 5. Superadmin can pause and resume Kill Switch for the newly created company.
        $this->actingAs($superadmin)
            ->post(route('admin.operations.kill-switch'), [
                'empresa_id' => $empresa->id,
                'action' => 'halt',
                'reason' => 'Teste operacional',
            ])
            ->assertRedirect();
        $this->assertFalse(app(AgentEngine::class)->enabledFor($empresa->fresh()));

        $this->actingAs($superadmin)
            ->post(route('admin.operations.kill-switch'), [
                'empresa_id' => $empresa->id,
                'action' => 'resume',
            ])
            ->assertRedirect();
        $this->assertTrue(app(AgentEngine::class)->enabledFor($empresa->fresh()));

        // 6. Owner logs in with the generated credentials and operates all enabled modules.
        auth()->logout();
        $this->post('/login', [
            'email' => 'juliana@vidaplena.example',
            'password' => $generatedPassword,
        ])->assertRedirect(route('dashboard', absolute: false));

        foreach (['dashboard', 'leads.index', 'chat.index', 'agenda.index', 'empresa.edit', 'platform.studio', 'tenant.operations.index'] as $routeName) {
            $this->actingAs($owner)->get(route($routeName))->assertOk();
        }

        // Disabled modules for 'atendimento' template are properly blocked (403).
        foreach (['prospeccao.index', 'piloto.index', 'produtos.index'] as $disabledRoute) {
            $this->actingAs($owner)->get(route($disabledRoute))->assertForbidden();
        }

        // Owner updates company profile via PUT /empresa.
        $this->actingAs($owner)
            ->put(route('empresa.update'), [
                'nome' => 'Clínica Vida Plena',
                'whatsapp' => '+5547998887766',
                'endereco' => 'Rua das Flores, 120 - Centro',
                'cidade' => 'Joinville - SC',
            ])
            ->assertRedirect(route('empresa.edit'));
        $this->assertSame('Rua das Flores, 120 - Centro', $empresa->fresh()->endereco);

        // Owner adds FAQ document to the provisioned Base Principal.
        $kb = KnowledgeBase::where('empresa_id', $empresa->id)->firstOrFail();
        Livewire::actingAs($owner)
            ->test(KnowledgeManager::class, ['empresa' => $empresa])
            ->set('selectedBaseId', $kb->id)
            ->set('docTitulo', 'Convênios Aceitos')
            ->set('docConteudo', 'Aceitamos Unimed, Bradesco Saúde e atendimento particular com retorno em 15 dias.')
            ->call('ingestDocument')
            ->assertHasNoErrors();

        // Owner invites an operator team member.
        $operator = User::factory()->create([
            'name' => 'Recepção Vida',
            'email' => 'recepcao@vidaplena.example',
            'onboarding_completed_at' => now(),
        ]);
        Livewire::actingAs($owner)
            ->test(MembersManager::class, ['empresa' => $empresa])
            ->set('email', 'recepcao@vidaplena.example')
            ->set('role', EmpresaUser::ROLE_OPERATOR)
            ->call('addMember')
            ->assertHasNoErrors();

        // 7. Operator can access dashboard & read /plataforma, but cannot mutate knowledge/team or open /admin.
        $this->actingAs($operator)->get(route('dashboard'))->assertOk()->assertSee('Clínica Vida Plena');
        $this->actingAs($operator)->get(route('platform.studio'))->assertOk()->assertSee('Modo Operador');
        $this->actingAs($operator)->get(route('admin.operations.index'))->assertForbidden();

        // 8. Live AI Agent execution uses the provisioned & published agent + Base Principal knowledge base!
        $this->fakeClaude([
            [
                'mensagem' => 'Sim! A Clínica Vida Plena aceita Unimed e Bradesco Saúde, além de particular.',
                'precisa_humano' => false,
            ],
        ]);

        $conversation = Conversation::create([
            'empresa_id' => $empresa->id,
            'telefone' => '+5547991112233',
            'status' => 'active',
        ]);
        $conversation->messages()->create([
            'sender' => 'lead',
            'message' => 'Vocês aceitam convênio Unimed?',
            'type' => 'text',
            'status' => 'delivered',
        ]);

        $reply = app(AgentEngine::class)->reply($conversation, 'Vocês aceitam convênio Unimed?');

        $this->assertSame('agent', $reply['engine']);
        $this->assertFalse($reply['handoff']);
        $this->assertStringContainsString('Unimed', $reply['mensagem']);
        $this->assertSame(1, AgentRun::where('empresa_id', $empresa->id)->where('status', 'succeeded')->count());
        $this->assertSame(1, UsageRecord::where('empresa_id', $empresa->id)->where('metric', UsageRecord::METRIC_AGENT_RUN)->count());
    }

    /** @param list<array<string, mixed>> $structuredPayloads */
    private function fakeClaude(array $structuredPayloads): void
    {
        $responses = array_map(
            fn (array $payload) => new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'msg_' . uniqid(),
                'type' => 'message',
                'role' => 'assistant',
                'model' => 'claude-haiku-4-5-20251001',
                'content' => [['type' => 'text', 'text' => json_encode($payload, JSON_UNESCAPED_UNICODE)]],
                'stop_reason' => 'end_turn',
                'stop_sequence' => null,
                'usage' => ['input_tokens' => 120, 'output_tokens' => 45],
            ])),
            $structuredPayloads,
        );

        $stack = HandlerStack::create(new MockHandler($responses));
        $this->app->instance(AnthropicClient::class, new AnthropicClient(
            apiKey: 'fake-key',
            requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0],
        ));
    }

    private function createSuperadmin(): User
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $user->forceFill(['is_master_admin' => true])->save();

        return $user;
    }
}
