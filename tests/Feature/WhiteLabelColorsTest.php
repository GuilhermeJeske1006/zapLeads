<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Empresa;
use App\Models\User;
use App\Services\WhiteLabel\BrandContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WhiteLabelColorsTest extends TestCase
{
    use RefreshDatabase;
    public static function primaryColors(): array
    {
        return [['#2563eb'], ['#dc2626'], ['#ffff00'], ['#ffffff'], ['#000000']];
    }

    #[DataProvider('primaryColors')]
    public function test_solid_brand_buttons_keep_white_text_readable(string $primary): void
    {
        $context = app(BrandContext::class);
        $context->set(null, new Brand(['cor_primaria' => $primary]));

        $solid = $context->solidPrimaryColor();
        $channels = array_map(function (string $hex): float {
            $value = hexdec($hex) / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($solid, 1), 2));
        $luminance = $channels[0] * 0.2126 + $channels[1] * 0.7152 + $channels[2] * 0.0722;

        $this->assertSame($primary, $context->primaryColor());
        $this->assertGreaterThanOrEqual(4.5, 1.05 / ($luminance + 0.05));
    }

    public function test_clearing_brand_restores_platform_colors(): void
    {
        $context = app(BrandContext::class);
        $context->set(null, new Brand(['cor_primaria' => '#dc2626', 'cor_fundo' => '#18181b']));
        $branded = view('components.brand-theme')->render();
        $this->assertStringContainsString('--color-green-500: var(--brand-primary)', $branded);

        $context->clear();
        $platform = view('components.brand-theme')->render();
        $this->assertStringContainsString('--brand-primary: #16a34a', $platform);
        $this->assertStringNotContainsString('--color-green-500:', $platform);
        $this->assertStringNotContainsString('#dc2626', $platform);
    }

    public function test_company_panel_uses_empresa_brand_colors_on_platform_host(): void
    {
        config(['domains.enabled' => true, 'domains.allowed_hosts' => ['localhost']]);

        $brand = Brand::create([
            'slug' => 'empresa-azul',
            'nome' => 'Empresa Azul',
            'cor_primaria' => '#2563eb',
            'cor_fundo' => '#0f172a',
            'tema' => 'light',
            'ativo' => true,
        ]);

        $owner = User::factory()->create(['onboarding_completed_at' => now()]);
        Empresa::create([
            'user_id' => $owner->id,
            'nome' => 'Empresa Azul Ltda',
            'brand_id' => $brand->id,
        ]);

        $this->actingAs($owner)
            ->get('http://localhost/')
            ->assertOk()
            ->assertSee('data-theme="light"', false)
            ->assertSee('--brand-primary: #2563eb', false)
            ->assertSee('--brand-bg: #0f172a', false)
            ->assertSee('--color-green-500: var(--brand-primary)', false);

        // Public /brand-config stays scoped to the hostname, not the logged-in tenant.
        $this->actingAs($owner)
            ->get('http://localhost/brand-config')
            ->assertOk()
            ->assertJson(['primary_color' => '#16a34a']);
    }

    public function test_inactive_empresa_brand_and_superadmin_routes_keep_platform_colors(): void
    {
        config(['domains.enabled' => true, 'domains.allowed_hosts' => ['localhost']]);

        $inactiveBrand = Brand::create([
            'slug' => 'marca-inativa',
            'nome' => 'Marca Inativa',
            'cor_primaria' => '#dc2626',
            'ativo' => false,
        ]);

        $owner = User::factory()->create(['onboarding_completed_at' => now()]);
        Empresa::create([
            'user_id' => $owner->id,
            'nome' => 'Empresa Sem Marca Ativa',
            'brand_id' => $inactiveBrand->id,
        ]);

        $this->actingAs($owner)
            ->get('http://localhost/')
            ->assertOk()
            ->assertSee('--brand-primary: #16a34a', false)
            ->assertDontSee('--brand-primary: #dc2626', false)
            ->assertDontSee('--color-green-500: var(--brand-primary)', false);

        $activeBrand = Brand::create([
            'slug' => 'marca-admin-tenant',
            'nome' => 'Marca Admin Tenant',
            'cor_primaria' => '#7c3aed',
            'ativo' => true,
        ]);

        $superadmin = User::factory()->create(['onboarding_completed_at' => now()]);
        $superadmin->forceFill(['is_master_admin' => true])->save();
        Empresa::create([
            'user_id' => $superadmin->id,
            'nome' => 'Empresa Superadmin',
            'brand_id' => $activeBrand->id,
        ]);

        // Superadmin area keeps platform colors.
        $this->actingAs($superadmin)
            ->get('http://localhost/admin/operacoes')
            ->assertOk()
            ->assertSee('--brand-primary: #16a34a', false)
            ->assertDontSee('--brand-primary: #7c3aed', false);

        // Switching to the company's own panel applies its brand colors.
        $this->actingAs($superadmin)
            ->get('http://localhost/')
            ->assertOk()
            ->assertSee('--brand-primary: #7c3aed', false);
    }
}
