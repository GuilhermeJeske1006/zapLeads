<?php

namespace Tests\Feature;

use App\Livewire\Admin\EditCompanyWithAi;
use App\Livewire\Platform\WorkflowsManager;
use App\Livewire\SalesProfile;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Admin\AiAutoSetupService;
use App\Services\AIService;
use App\Services\Workflows\WorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

class SuperadminTenantManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_superadmin_can_review_and_apply_a_company_edit_from_audio(): void
    {
        $admin = User::factory()->create(['is_master_admin' => true]);
        $other = Empresa::create(['user_id' => $admin->id, 'nome' => 'Outra empresa', 'slug' => 'outra']);
        $owner = User::factory()->create();
        $target = Empresa::create([
            'user_id' => $owner->id, 'nome' => 'Empresa alvo', 'slug' => 'alvo',
            'anthropic_api_key' => 'sk-ant-test-secret',
        ]);
        $briefing = 'Mude a cidade para Curitiba e a oferta para Consultoria.';
        $this->mock(AiAutoSetupService::class)->shouldReceive('transcribeAudio')->once()->andReturn($briefing);
        $this->mock(AIService::class)->shouldReceive('structured')->once()
            ->withArgs(fn ($tier, $system, $prompt) => str_contains($system, 'Canais WhatsApp')
                && str_contains($prompt, $briefing)
                && str_contains($prompt, 'Empresa alvo')
                && !str_contains($prompt, 'sk-ant-test-secret'))
            ->andReturn(['changes' => [
                ['field' => 'cidade', 'value' => 'Curitiba'],
                ['field' => 'oferta_principal', 'value' => 'Consultoria'],
            ]]);

        $this->actingAs($admin)->withSession(['active_tenant_id' => $other->id]);
        $studio = route('admin.tenants.studio', $target);
        $this->get(route('admin.tenants.index'))->assertSee($studio.'#editar-com-ia')->assertSee($studio.'#excluir-empresa');
        $this->get($studio)->assertSeeLivewire('admin.edit-company-with-ai');

        $editor = Livewire::test(EditCompanyWithAi::class, ['empresa' => $target])
            ->set('aiEditAudio', UploadedFile::fake()->create('pedido.mp3', 20, 'audio/mpeg'))
            ->assertSet('aiEditBriefing', $briefing)
            ->call('generatePreview')
            ->assertHasNoErrors()
            ->assertSee('Curitiba');
        $this->assertNull($target->fresh()->cidade);
        $editor->call('applyPreview')->assertHasNoErrors()->assertRedirect($studio.'?tab=dados');
        $this->assertSame('Curitiba', $target->fresh()->cidade);
        $this->assertSame('Consultoria', $target->fresh()->oferta_principal);
        $this->assertSame('sk-ant-test-secret', $target->fresh()->anthropic_api_key);
        $this->assertNull($other->fresh()->cidade);

        Livewire::actingAs($owner)->test(EditCompanyWithAi::class, ['empresa' => $target])->assertForbidden();
    }

    public function test_company_ai_rejects_unsupported_fields_and_stale_previews(): void
    {
        $admin = User::factory()->create(['is_master_admin' => true]);
        $target = Empresa::create(['user_id' => $admin->id, 'nome' => 'Empresa alvo', 'slug' => 'alvo']);
        $this->mock(AIService::class)->shouldReceive('structured')->twice()->andReturn(
            ['changes' => [['field' => 'ativo', 'value' => 'false']]],
            ['changes' => [['field' => 'nome', 'value' => 'Nome da prévia']]],
        );

        $editor = Livewire::actingAs($admin)->test(EditCompanyWithAi::class, ['empresa' => $target])
            ->set('aiEditBriefing', 'Desative a empresa.')
            ->call('generatePreview')
            ->assertHasErrors('aiEditBriefing')
            ->assertSet('changes', [])
            ->set('aiEditBriefing', 'Mude para Nome da prévia.')
            ->call('generatePreview')
            ->assertHasNoErrors();

        $target->update(['nome' => 'Nome salvo por outro administrador']);
        $editor->call('applyPreview')->assertHasErrors('aiEditBriefing')->assertSet('changes', []);
        $this->assertSame('Nome salvo por outro administrador', $target->fresh()->nome);
        $this->assertTrue($target->fresh()->ativo);
    }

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
