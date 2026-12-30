<?php

namespace Tests\Feature;

use App\Livewire\Platform\KnowledgeManager;
use App\Livewire\Platform\MembersManager;
use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\KnowledgeBase;
use App\Models\User;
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
        foreach (['/', '/empresa', '/leads', '/piloto', '/prospeccao', '/plataforma', '/operacoes', '/chat'] as $tenantPath) {
            $this->actingAs($superadmin)
                ->get($tenantPath)
                ->assertRedirect(route('admin.operations.index'));
        }

        $this->assertSame(0, Empresa::count());

        // Superadmin sidebar shows only Superadmin links and NO tenant-only links.
        $this->actingAs($superadmin)
            ->get(route('admin.operations.index'))
            ->assertOk()
            ->assertSee('Painel Superadmin')
            ->assertSee('Operações')
            ->assertDontSee('Fluxos da Empresa')
            ->assertDontSee('Painel da Empresa');

    }

    public function test_normal_user_is_blocked_from_all_superadmin_routes(): void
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
        $this->actingAs($owner)->get('/admin/custos')->assertForbidden();
        $this->actingAs($owner)->get("/admin/empresas/{$empresa->id}/plataforma")->assertForbidden();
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
