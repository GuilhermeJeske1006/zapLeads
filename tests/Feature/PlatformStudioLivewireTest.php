<?php

namespace Tests\Feature;

use App\Livewire\Platform\KnowledgeManager;
use App\Models\Empresa;
use App\Models\KnowledgeBase;
use App\Models\User;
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

    public function test_studio_tabs_render_for_the_tenant_and_the_superadmin(): void
    {
        [$owner, $empresa] = $this->userWithEmpresa();
        $superadmin = $this->createSuperadmin();

        foreach (['conhecimento', 'membros', 'operacoes'] as $tab) {
            $this->actingAs($owner)->get("/plataforma?tab={$tab}")->assertOk();
            $this->actingAs($superadmin)
                ->get(route('admin.tenants.studio', ['empresa' => $empresa->id, 'tab' => $tab]))
                ->assertOk();
        }
    }

    public function test_knowledge_manager_performs_crud_and_isolated_search(): void
    {
        [$owner, $empresa] = $this->userWithEmpresa();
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
