<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\TenantQuota;
use App\Models\User;
use App\Services\Costs\UsageMeter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class StreamlinedFlowAndAnthropicCostsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_costs_separates_anthropic_from_other_apis_supports_company_filter_and_cache_savings(): void
    {
        $superadmin = $this->createSuperadmin();
        $empresaA = $this->createEmpresa('Clínica Alfa');
        $empresaB = $this->createEmpresa('Loja Beta');

        TenantQuota::create([
            'empresa_id' => $empresaA->id,
            'monthly_cost_usd_limit' => 5.00,
        ]);

        $meter = app(UsageMeter::class);
        $meter->within(['empresa_id' => $empresaA->id, 'origem' => 'conversa'], fn () => $meter->claude('claude-sonnet-5-5', 100_000, 50_000, cacheRead: 200_000));
        $meter->within(['empresa_id' => $empresaA->id, 'origem' => 'workflow'], fn () => $meter->claude('claude-haiku-4-5-20251001', 10_000, 2_000));
        $meter->within(['empresa_id' => $empresaA->id, 'origem' => 'busca'], fn () => $meter->places('text_search_enterprise'));
        $meter->within(['empresa_id' => $empresaB->id, 'origem' => 'simulador'], fn () => $meter->claude('claude-haiku-4-5-20251001', 50_000, 10_000));
        $meter->within(['empresa_id' => $empresaB->id, 'origem' => 'enriquecimento'], fn () => $meter->lookup());

        $response = $this->actingAs($superadmin)->get(route('admin.costs.index', ['dias' => 30]));
        $response->assertOk()
            ->assertSee('API Anthropic (Claude)')
            ->assertSee('Outras APIs Pagas')
            ->assertSee('Anthropic vs Outras APIs por Empresa')
            ->assertSee('Conversas &amp; Agentes', false)
            ->assertSee('Fluxos (Workflows)')
            ->assertSee('Simulador')
            ->assertDontSee('messages.cost_origin_workflow')
            ->assertDontSee('messages.cost_origin_simulador')
            ->assertSee('Clínica Alfa')
            ->assertSee('Loja Beta')
            ->assertSee('Economia estimada com cache');

        // Filtering by Empresa A isolates its costs and hides Empresa B's Twilio Lookup spend.
        $filtered = $this->actingAs($superadmin)->get(route('admin.costs.index', ['dias' => 30, 'empresa' => $empresaA->id]));
        $filtered->assertOk()
            ->assertSee('Filtrado: Clínica Alfa')
            ->assertSee('Clínica Alfa')
            ->assertSee('Google Places')
            ->assertDontSee('line_type_intelligence');
    }

    private function createSuperadmin(): User
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $user->forceFill(['is_master_admin' => true])->save();

        return $user;
    }

    private function createEmpresa(string $nome, array $overrides = []): Empresa
    {
        $owner = User::factory()->create(['onboarding_completed_at' => now()]);

        return Empresa::create(array_merge([
            'user_id' => $owner->id,
            'nome' => $nome,
            'slug' => Str::slug($nome) . '-' . Str::lower(Str::random(5)),
            'ativo' => true,
        ], $overrides));
    }
}
