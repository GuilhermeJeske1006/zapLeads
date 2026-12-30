<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\User;
use App\Services\Costs\UsageMeter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CostsExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_export_anthropic_costs_csv_with_formula_protection_and_rbac(): void
    {
        $superadmin = $this->createSuperadmin();
        $regularUser = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = Empresa::create([
            'user_id' => $regularUser->id,
            'nome' => '=HYPERLINK("http://evil.test","Clinica")',
            'slug' => 'clinica-csv-' . Str::lower(Str::random(5)),
            'ativo' => true,
        ]);

        $meter = app(UsageMeter::class);
        $meter->within(['empresa_id' => $empresa->id, 'origem' => 'conversa'], fn () => $meter->claude('claude-sonnet-5-5', 50_000, 10_000));
        $meter->within(['empresa_id' => $empresa->id, 'origem' => 'busca'], fn () => $meter->places('text_search_enterprise'));

        $this->actingAs($regularUser)->get(route('admin.costs.export'))->assertForbidden();

        $response = $this->actingAs($superadmin)->get(route('admin.costs.export', ['dias' => 30]));
        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));

        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('Total Anthropic (USD)', $csv);
        $this->assertStringContainsString('Outras APIs (USD)', $csv);
        // Formula injection neutralized with leading apostrophe.
        $this->assertStringContainsString("'=HYPERLINK(", $csv);
    }

    private function createSuperadmin(): User
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $user->forceFill(['is_master_admin' => true])->save();

        return $user;
    }
}
