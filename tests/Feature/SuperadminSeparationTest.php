<?php

namespace Tests\Feature;

use App\Livewire\Platform\AgentsManager;
use App\Livewire\Platform\IntegrationsManager;
use App\Livewire\Platform\KnowledgeManager;
use App\Livewire\Platform\MembersManager;
use App\Livewire\Platform\TemplatesAndFieldsManager;
use App\Livewire\Platform\WorkflowsManager;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\KnowledgeBase;
use App\Models\User;
use App\Models\Workflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class SuperadminSeparationTest extends TestCase
{
    use RefreshDatabase;

    public function test_pure_superadmin_logs_into_admin_panel_and_never_creates_ghost_empresa(): void
    {
        $superadmin = User::factory()->create([
            'email' => 'root@plataforma.test',
            'onboarding_completed_at' => now(),
        ]);
        $superadmin->forceFill(['is_master_admin' => true])->save();

        // Login redirects superadmin directly to /admin/operacoes.
        $this->post('/login', [
            'email' => $superadmin->email,
            'password' => 'password',
        ])->assertRedirect(route('admin.operations.index', absolute: false));

        // Visiting tenant routes without an owned empresa redirects cleanly to Superadmin panel and creates 0 empresas.
        foreach (['/', '/empresa', '/leads', '/produtos', '/piloto', '/prospeccao', '/plataforma', '/operacoes', '/chat', '/calendario'] as $tenantPath) {
            $this->actingAs($superadmin)
                ->get($tenantPath)
                ->assertRedirect(route('admin.operations.index'));
        }

        $this->assertSame(0, Empresa::count());

        // Superadmin sidebar shows only Superadmin links (including Agentes & Fluxos) and NO tenant-only links.
        $this->actingAs($superadmin)
            ->get(route('admin.operations.index'))
            ->assertOk()
            ->assertSee('Painel Superadmin')
            ->assertSee('Operações &amp; Empresas', false)
            ->assertSee('Agentes &amp; Fluxos', false)
            ->assertSee('Marcas e Domínios')
            ->assertDontSee('Fluxos da Empresa')
            ->assertDontSee('Painel da Empresa');

        // /admin/agentes renders empty state cleanly when no empresas exist yet.
        $this->actingAs($superadmin)
            ->get(route('admin.agents.index'))
            ->assertOk()
            ->assertSee('Nenhuma empresa cadastrada ainda');
    }

    public function test_normal_user_is_blocked_from_all_superadmin_and_agent_config_routes_and_components(): void
    {
        [$owner, $empresa] = $this->createTenant('Clinica Normal');

        // Login redirects normal user to company dashboard.
        $this->post('/login', [
            'email' => $owner->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard', absolute: false));

        // Dashboard shows Conhecimento & Equipe, and NO IA & Automação, Agentes IA, Fluxos, or Superadmin links.
        $this->actingAs($owner)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Conhecimento &amp; Equipe', false)
            ->assertDontSee('IA &amp; Automação', false)
            ->assertDontSee('Agentes IA')
            ->assertDontSee('Fluxos da Empresa')
            ->assertDontSee('Painel Superadmin')
            ->assertDontSee('/admin/operacoes');

        // /empresa does NOT expose legacy AI persona or links to agent/workflow configuration.
        $this->actingAs($owner)
            ->get(route('empresa.edit'))
            ->assertOk()
            ->assertDontSee('ai_persona')
            ->assertDontSee('Configurar Agentes IA')
            ->assertDontSee('Criar Fluxos da Empresa');

        // All Superadmin routes return 403 for normal user.
        $this->actingAs($owner)->get('/admin')->assertForbidden();
        $this->actingAs($owner)->get('/admin/operacoes')->assertForbidden();
        $this->actingAs($owner)->get('/admin/agentes')->assertForbidden();
        $this->actingAs($owner)->get('/admin/custos')->assertForbidden();
        $this->actingAs($owner)->get('/admin/dominios')->assertForbidden();
        $this->actingAs($owner)->get('/admin/assinaturas')->assertForbidden();
        $this->actingAs($owner)->get("/admin/empresas/{$empresa->id}/plataforma")->assertForbidden();
        $this->actingAs($owner)->post('/admin/operacoes/empresas/provisionar', [
            'template_slug' => 'atendimento',
            'empresa_nome' => 'Tentativa Invasao',
            'owner_email' => $owner->email,
        ])->assertForbidden();

        // Admin-only studio tabs on /plataforma are forbidden for normal user.
        foreach (['agentes', 'workflows', 'integracoes', 'templates'] as $blockedTab) {
            $this->actingAs($owner)
                ->get("/plataforma?tab={$blockedTab}")
                ->assertForbidden();
        }

        // Direct Livewire mounts for admin-only components are blocked with 403 for normal user.
        Livewire::actingAs($owner)->test(AgentsManager::class, ['empresa' => $empresa])->assertForbidden();
        Livewire::actingAs($owner)->test(WorkflowsManager::class, ['empresa' => $empresa])->assertForbidden();
        Livewire::actingAs($owner)->test(IntegrationsManager::class, ['empresa' => $empresa])->assertForbidden();
        Livewire::actingAs($owner)->test(TemplatesAndFieldsManager::class, ['empresa' => $empresa])->assertForbidden();

        $this->assertDatabaseMissing('empresas', ['nome' => 'Tentativa Invasao']);
    }

    public function test_normal_user_manages_knowledge_and_team_while_operator_is_read_only(): void
    {
        [$owner, $empresa] = $this->createTenant('Loja Fluxo');
        $operator = User::factory()->create(['onboarding_completed_at' => now()]);
        EmpresaUser::create([
            'empresa_id' => $empresa->id,
            'user_id' => $operator->id,
            'role' => EmpresaUser::ROLE_OPERATOR,
        ]);

        // Default /plataforma lands on Base de Conhecimento and exposes only Conhecimento, Equipe & Operações.
        $this->actingAs($owner)
            ->get('/plataforma')
            ->assertOk()
            ->assertSee('Proprietário da Empresa')
            ->assertSee('Base de Conhecimento')
            ->assertSee('Equipe &amp; Permissões', false)
            ->assertSee('Operações')
            ->assertDontSee('Agentes IA')
            ->assertDontSee('Fluxos (Workflows)')
            ->assertDontSee('Integrações &amp; Ferramentas', false)
            ->assertDontSee('Templates &amp; Campos', false);

        $this->actingAs($owner)->get('/plataforma?tab=membros')->assertOk()->assertSee('Membros e Permissões');
        $this->actingAs($owner)->get('/plataforma?tab=operacoes')->assertOk()->assertSee('Status de Automação');

        // Owner can manage knowledge base.
        Livewire::actingAs($owner)
            ->test(KnowledgeManager::class, ['empresa' => $empresa])
            ->set('novaBaseNome', 'FAQ Comercial')
            ->call('createBase')
            ->assertHasNoErrors();

        $this->assertSame(1, KnowledgeBase::where('empresa_id', $empresa->id)->count());

        // Operator can view /plataforma but cannot mutate KnowledgeBase or Members.
        $this->actingAs($operator)
            ->get('/plataforma?tab=conhecimento')
            ->assertOk()
            ->assertSee('Modo Operador');

        Livewire::actingAs($operator)
            ->test(KnowledgeManager::class, ['empresa' => $empresa])
            ->set('novaBaseNome', 'Base Bloqueada')
            ->call('createBase')
            ->assertForbidden();

        Livewire::actingAs($operator)
            ->test(MembersManager::class, ['empresa' => $empresa])
            ->set('email', 'outro@empresa.test')
            ->call('addMember')
            ->assertForbidden();
    }

    public function test_superadmin_can_provision_tenant_and_configure_custom_agents_workflows_and_ai_persona_per_company(): void
    {
        $superadmin = User::factory()->create(['onboarding_completed_at' => now()]);
        $superadmin->forceFill(['is_master_admin' => true])->save();

        $clientOwner = User::factory()->create([
            'email' => 'dono@cliente.test',
            'onboarding_completed_at' => now(),
        ]);

        // Superadmin provisions a new company from /admin/operacoes.
        $this->actingAs($superadmin)
            ->post(route('admin.operations.tenants.provision'), [
                'template_slug' => 'atendimento',
                'empresa_nome' => 'Cliente Provisionado',
                'owner_email' => 'dono@cliente.test',
                'create_knowledge_base' => true,
            ])
            ->assertRedirect();

        $empresa = Empresa::where('nome', 'Cliente Provisionado')->firstOrFail();
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'superadmin.tenant_provisioned_from_template',
            'empresa_id' => $empresa->id,
        ]);

        // /admin/agentes redirects directly to the company's Agents & Workflows studio.
        $this->actingAs($superadmin)
            ->get(route('admin.agents.index'))
            ->assertRedirect(route('admin.tenants.studio', ['empresa' => $empresa->id, 'tab' => 'agentes']));

        // Superadmin opens that client's studio via /admin/empresas/{empresa}/plataforma (only admin tabs, no Membros).
        $this->actingAs($superadmin)
            ->get(route('admin.tenants.studio', ['empresa' => $empresa->id, 'tab' => 'agentes']))
            ->assertOk()
            ->assertSee('Painel Admin — Agentes &amp; Fluxos Personalizados', false)
            ->assertSee('Cliente Provisionado')
            ->assertSee('Painel Superadmin')
            ->assertSee('Personalidade da IA (Bot Legado / Fallback)')
            ->assertDontSee('Equipe &amp; Permissões', false)
            ->assertDontSee('IA &amp; Automação', false);

        foreach (['workflows', 'integracoes', 'templates', 'conhecimento', 'operacoes'] as $adminTab) {
            $this->actingAs($superadmin)
                ->get(route('admin.tenants.studio', ['empresa' => $empresa->id, 'tab' => $adminTab]))
                ->assertOk();
        }

        $this->assertTrue(
            AuditLog::where('action', 'superadmin.tenant_studio_opened')
                ->where('empresa_id', $empresa->id)
                ->exists()
        );

        // Superadmin configures custom agent, workflow, and legacy AI persona for the client company.
        Livewire::actingAs($superadmin)
            ->test(AgentsManager::class, ['empresa' => $empresa])
            ->set('novoNome', 'Agente Implantado Superadmin')
            ->set('novasInstrucoes', 'Atendimento padrão implantado pelo superadmin.')
            ->call('createAgent')
            ->call('publish')
            ->set('aiPersona', 'Você é o assistente exclusivo da Cliente Provisionado.')
            ->call('saveAiPersona')
            ->assertHasNoErrors();

        Livewire::actingAs($superadmin)
            ->test(WorkflowsManager::class, ['empresa' => $empresa])
            ->set('novoNome', 'Fluxo Personalizado Admin')
            ->set('novoTrigger', 'message.received')
            ->set('novaDefinicaoJson', json_encode([
                'entry_step' => 'fim',
                'steps' => ['fim' => ['type' => 'end']],
            ]))
            ->call('createWorkflow')
            ->call('publish')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('agents', [
            'empresa_id' => $empresa->id,
            'nome' => 'Agente Implantado Superadmin',
        ]);
        $this->assertDatabaseHas('workflows', [
            'empresa_id' => $empresa->id,
            'nome' => 'Fluxo Personalizado Admin',
        ]);
        $this->assertSame('Você é o assistente exclusivo da Cliente Provisionado.', $empresa->fresh()->ai_persona);
        $this->assertTrue(
            AuditLog::where('action', 'empresa.ai_persona_updated')
                ->where('empresa_id', $empresa->id)
                ->exists()
        );
    }

    public function test_invited_tenant_admin_member_resolves_company_without_creating_ghost_empresa(): void
    {
        [$owner, $empresa] = $this->createTenant('Empresa Principal');
        $invitedAdmin = User::factory()->create(['onboarding_completed_at' => now()]);
        EmpresaUser::create([
            'empresa_id' => $empresa->id,
            'user_id' => $invitedAdmin->id,
            'role' => EmpresaUser::ROLE_ADMIN,
        ]);

        $this->actingAs($invitedAdmin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Empresa Principal')
            ->assertSee('Admin da Empresa');

        $this->actingAs($invitedAdmin)
            ->get(route('empresa.edit'))
            ->assertOk()
            ->assertSee('Empresa Principal');

        // Still only 1 empresa in DB (no ghost empresa created for invited admin).
        $this->assertSame(1, Empresa::count());
    }

    /** @return array{0: User, 1: Empresa} */
    private function createTenant(string $nome): array
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = Empresa::create([
            'user_id' => $user->id,
            'nome' => $nome,
            'slug' => Str::slug($nome) . '-' . Str::lower(Str::random(5)),
            'whatsapp' => '+55479999' . random_int(10000, 99999),
            'ativo' => true,
        ]);
        EmpresaUser::create([
            'empresa_id' => $empresa->id,
            'user_id' => $user->id,
            'role' => EmpresaUser::ROLE_OWNER,
        ]);

        return [$user, $empresa];
    }
}
