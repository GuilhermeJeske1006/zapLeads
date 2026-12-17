<?php

namespace Tests\Feature;

use App\Models\AutomationIncident;
use App\Models\Empresa;
use App\Models\User;
use App\Notifications\OperationAlert;
use App\Notifications\OperationDigest;
use App\Services\WhiteLabel\BrandContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FaLabsBrandingTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_brand_context_and_public_config_use_fa_labs(): void
    {
        $brand = app(BrandContext::class);

        $this->assertSame('FA labs', $brand->name());
        $this->assertStringEndsWith('/brand/logo.svg', $brand->logoUrl());
        $this->assertStringEndsWith('/favicon/favicon.ico', $brand->faviconUrl());

        $this->getJson('/brand-config')
            ->assertOk()
            ->assertJson([
                'name' => 'FA labs',
                'login_title' => 'FA labs',
            ]);
    }

    public function test_login_and_onboarding_render_fa_labs_branding_and_favicons(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('FA labs')
            ->assertSee('brand/logo.svg', false)
            ->assertSee('favicon/favicon.svg', false)
            ->assertDontSee('ZapLeads');

        $this->get('/onboarding/conta')
            ->assertOk()
            ->assertSee('FA labs')
            ->assertSee('brand/logo.svg', false)
            ->assertSee('favicon/favicon.svg', false)
            ->assertDontSee('ZapLeads');
    }

    public function test_operation_notifications_use_configured_app_name(): void
    {
        $user = User::factory()->create();
        $empresa = Empresa::create(['user_id' => $user->id, 'nome' => 'Cliente Teste']);
        $incident = AutomationIncident::create([
            'empresa_id' => $empresa->id,
            'key' => 'round:test',
            'severity' => 'warning',
            'status' => 'open',
            'opened_at' => now(),
            'last_seen_at' => now(),
        ]);

        foreach (['pt_BR', 'es'] as $locale) {
            app()->setLocale($locale);
            $alertMail = (new OperationAlert($incident))->toMail($user);
            $digestMail = (new OperationDigest(['sent' => 3]))->toMail($user);

            $this->assertStringContainsString('FA labs', $alertMail->subject);
            $this->assertStringNotContainsString('ZapLeads', $alertMail->subject);
            $this->assertStringContainsString('FA labs', $digestMail->subject);
            $this->assertStringNotContainsString('ZapLeads', $digestMail->subject);
        }
    }

    public function test_brand_and_favicon_assets_exist_and_manifest_is_valid(): void
    {
        $requiredAssets = [
            'brand/logo.svg',
            'brand/logo.png',
            'brand/logo-full.svg',
            'favicon.ico',
            'favicon/favicon.ico',
            'favicon/favicon.svg',
            'favicon/favicon-96x96.png',
            'favicon/apple-touch-icon.png',
            'favicon/web-app-manifest-192x192.png',
            'favicon/web-app-manifest-512x512.png',
            'favicon/site.webmanifest',
        ];

        foreach ($requiredAssets as $relative) {
            $fullPath = public_path($relative);
            $this->assertFileExists($fullPath);
            $this->assertGreaterThan(0, filesize($fullPath), "{$relative} should not be empty");
        }

        $manifest = json_decode((string) file_get_contents(public_path('favicon/site.webmanifest')), true);
        $this->assertIsArray($manifest);
        $this->assertSame('FA labs', $manifest['name'] ?? null);
        $this->assertSame('FA labs', $manifest['short_name'] ?? null);
        $this->assertSame('/favicon/web-app-manifest-192x192.png', $manifest['icons'][0]['src'] ?? null);
    }
}
