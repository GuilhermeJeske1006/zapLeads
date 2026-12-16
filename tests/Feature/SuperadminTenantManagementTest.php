<?php

namespace Tests\Feature;

use App\Livewire\Platform\WorkflowsManager;
use App\Livewire\SalesProfile;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Workflows\WorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SuperadminTenantManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_superadmin_can_find_a_company_and_edit_its_settings_and_workflow_in_isolation(): void
    {
        $admin = User::factory()->create(['is_master_admin' => true]);
        $active = Empresa::create(['user_id' => $admin->id, 'nome' => 'Empresa ativa', 'slug' => 'empresa-ativa']);
        $owner = User::factory()->create(['email' => 'contato@empresa-alvo.test']);
        $target = Empresa::create(['user_id' => $owner->id, 'nome' => 'Empresa alvo', 'slug' => 'empresa-alvo']);
        $studio = route('admin.tenants.studio', $target);
        $update = route('admin.tenants.update', $target);

        $this->actingAs($admin)->withSession(['active_tenant_id' => $active->id]);

        $this->get(route('admin.tenants.index'))
            ->assertOk()
            ->assertSee($active->nome)
            ->assertSee($target->nome)
            ->assertSee($studio);
        $this->get(route('admin.tenants.index', ['busca' => $owner->email]))
            ->assertOk()
            ->assertSee($target->nome)
            ->assertDontSee($active->nome);

        $this->get($studio)
            ->assertOk()
            ->assertSee($update)
            ->assertSeeLivewire('sales-profile');
        $this->get($studio.'?tab=workflows')->assertOk()->assertSeeLivewire('platform.workflows-manager');
        $this->get($studio.'?tab=membros')->assertOk()->assertSeeLivewire('platform.members-manager');

        $this->from($studio)->put($update, ['slug' => $active->slug, 'anthropic_api_key' => 'sk-ant-example'])
            ->assertRedirect($studio)
            ->assertSessionHasErrors('slug')
            ->assertSessionMissing('_old_input.anthropic_api_key');

        $this->put($update, ['nome' => 'Empresa atualizada', 'slug' => $target->slug, 'cidade' => 'Curitiba'])
            ->assertRedirect($studio.'?tab=dados')
            ->assertSessionHas('active_tenant_id', $active->id);

        Livewire::test(SalesProfile::class, ['empresa' => $target])
            ->set('descricaoEmpresa', 'Descrição atualizada da empresa')
            ->call('salvar')
            ->assertHasNoErrors();

        $definition = ['entry_step' => 'fim', 'steps' => ['fim' => ['type' => 'end']]];
        $service = app(WorkflowService::class);
        $otherWorkflow = $service->create($active, 'Fluxo de outra empresa', $definition);
        $workflow = $service->create($target, 'Atendimento', $definition);
        $updatedDefinition = [
            'entry_step' => 'encerrar',
            'steps' => ['encerrar' => ['type' => 'end']],
        ];

        Livewire::test(WorkflowsManager::class, ['empresa' => $target])
            ->set('workflowNome', 'Atendimento atualizado')
            ->set('workflowDescricao', 'Fluxo para clientes novos')
            ->set('workflowTrigger', 'lead.created')
            ->call('saveWorkflowDetails')
            ->set('definicaoJson', json_encode($updatedDefinition, JSON_THROW_ON_ERROR))
            ->call('saveDraft')
            ->call('publish')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('empresas', [
            'id' => $target->id,
            'nome' => 'Empresa atualizada',
            'cidade' => 'Curitiba',
            'descricao_empresa' => 'Descrição atualizada da empresa',
        ]);
        $this->assertSame('Empresa ativa', $active->fresh()->nome);
        $this->assertNull($active->fresh()->descricao_empresa);
        $this->assertDatabaseHas('workflows', [
            'id' => $workflow->id,
            'nome' => 'Atendimento atualizado',
            'descricao' => 'Fluxo para clientes novos',
            'trigger_type' => 'lead.created',
        ]);
        $this->assertSame('encerrar', $workflow->fresh()->publishedVersion()->definition['entry_step']);
        $this->assertNull($otherWorkflow->fresh()->published_version_id);

        $this->actingAs($owner)->get(route('admin.tenants.index'))->assertForbidden();
        $this->get($studio)->assertForbidden();
        $this->put($update, ['nome' => 'Atualização indevida'])->assertForbidden();
        $this->assertSame('Empresa atualizada', $target->fresh()->nome);
    }
}
