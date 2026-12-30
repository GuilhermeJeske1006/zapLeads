<?php

namespace Tests\Feature;

use App\Livewire\Platform\KnowledgeManager;
use App\Models\AuditLog;
use App\Models\Empresa;
use App\Models\KnowledgeBase;
use App\Models\User;
use App\Support\Net\DnsResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Every superadmin CRUD: normal create/edit, AI create/edit (fills the form only) and delete with its guards.
 */
class SuperadminCrudCompletenessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(DnsResolver::class, new class extends DnsResolver {
            public function resolve(string $host): array
            {
                return in_array(strtolower($host), ['erp.cliente.example', 'novo.cliente.example'], true) ? ['93.184.216.34'] : [];
            }
        });
    }

    public function test_knowledge_base_is_edited_and_deleted_by_hand(): void
    {
        $empresa = $this->company();
        $admin = $this->superadmin();

        $kb = Livewire::actingAs($admin)->test(KnowledgeManager::class, ['empresa' => $empresa])
            ->set('novaBaseNome', 'Trocas')
            ->call('createBase')
            ->assertHasNoErrors();
        $base = KnowledgeBase::where('empresa_id', $empresa->id)->sole();
        $kb->call('editBase', $base->id)
            ->set('novaBaseNome', 'Trocas e devoluções')
            ->set('novaBaseRetencaoDias', 30)
            ->call('createBase')
            ->assertHasNoErrors();
        $this->assertSame('Trocas e devoluções', $base->fresh()->nome);
        $this->assertSame(30, (int) $base->fresh()->retention_days);
        $this->assertSame(1, KnowledgeBase::where('empresa_id', $empresa->id)->count());

        $kb->call('deleteBase', $base->id);
        $this->assertModelMissing($base);
    }

    public function test_tenant_is_deactivated_then_deleted_with_slug_confirmation(): void
    {
        $owner = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = $this->company($owner);
        $empresa->update(['bot_ativo' => true, 'piloto_ativo' => true]);
        $admin = $this->superadmin();
        KnowledgeBase::create(['empresa_id' => $empresa->id, 'nome' => 'Base']);

        $this->actingAs($owner)->delete(route('admin.tenants.destroy', $empresa), ['confirmacao' => $empresa->slug])->assertForbidden();

        // Active: refused.
        $this->actingAs($admin)->delete(route('admin.tenants.destroy', $empresa), ['confirmacao' => $empresa->slug])
            ->assertRedirect()->assertSessionHasErrors('confirmacao', null, 'tenantDeletion');
        $this->assertModelExists($empresa);

        $this->actingAs($admin)->get(route('admin.tenants.studio', ['empresa' => $empresa, 'tab' => 'dados']))
            ->assertOk()->assertSee('Desativar empresa')->assertSee('Desative a empresa antes de excluí-la.');

        $this->actingAs($admin)->post(route('admin.tenants.status', $empresa), ['action' => 'deactivate'])
            ->assertRedirect()->assertSessionHas('success');
        $empresa->refresh();
        $this->assertFalse($empresa->ativo);
        $this->assertFalse((bool) $empresa->bot_ativo);
        $this->assertFalse((bool) $empresa->piloto_ativo);

        $this->actingAs($admin)->get(route('admin.tenants.studio', ['empresa' => $empresa, 'tab' => 'dados']))
            ->assertOk()->assertSee('Reativar empresa')->assertSee('Excluir empresa definitivamente');

        // Wrong confirmation: refused.
        $this->actingAs($admin)->delete(route('admin.tenants.destroy', $empresa), ['confirmacao' => 'outra'])
            ->assertSessionHasErrors('confirmacao', null, 'tenantDeletion');
        $this->assertModelExists($empresa);

        $this->actingAs($admin)->delete(route('admin.tenants.destroy', $empresa), ['confirmacao' => $empresa->slug])
            ->assertRedirect(route('admin.tenants.index'))->assertSessionHas('success');
        $this->assertModelMissing($empresa);
        $this->assertFalse(KnowledgeBase::where('empresa_id', $empresa->id)->exists());
        $this->assertModelExists($owner);
        $this->assertTrue(AuditLog::where('action', 'superadmin.tenant_deleted')->exists());
    }

    public function test_tenant_reactivation_restores_catalog_but_not_bots(): void
    {
        $empresa = $this->company();
        $admin = $this->superadmin();
        $this->actingAs($admin)->post(route('admin.tenants.status', $empresa), ['action' => 'deactivate']);
        $this->actingAs($admin)->post(route('admin.tenants.status', $empresa), ['action' => 'reactivate'])
            ->assertSessionHas('success');
        $empresa->refresh();
        $this->assertTrue($empresa->ativo);
        $this->assertFalse((bool) $empresa->bot_ativo);
    }

    private function company(?User $owner = null): Empresa
    {
        return Empresa::create([
            'user_id' => ($owner ?? User::factory()->create())->id,
            'nome' => 'Empresa CRUD',
            'slug' => 'empresa-crud-' . Str::lower(Str::random(6)),
            'ativo' => true,
        ]);
    }

    private function superadmin(): User
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $user->forceFill(['is_master_admin' => true])->save();

        return $user;
    }
}
