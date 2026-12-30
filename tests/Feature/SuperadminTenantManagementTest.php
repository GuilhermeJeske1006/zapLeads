<?php

namespace Tests\Feature;

use App\Livewire\SalesProfile;
use App\Models\Empresa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SuperadminTenantManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_superadmin_can_find_a_company_and_edit_its_settings_in_isolation(): void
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

        $this->assertDatabaseHas('empresas', [
            'id' => $target->id,
            'nome' => 'Empresa atualizada',
            'cidade' => 'Curitiba',
            'descricao_empresa' => 'Descrição atualizada da empresa',
        ]);
        $this->assertSame('Empresa ativa', $active->fresh()->nome);
        $this->assertNull($active->fresh()->descricao_empresa);

        $this->actingAs($owner)->get(route('admin.tenants.index'))->assertForbidden();
        $this->get($studio)->assertForbidden();
        $this->put($update, ['nome' => 'Atualização indevida'])->assertForbidden();
        $this->assertSame('Empresa atualizada', $target->fresh()->nome);
    }
}
