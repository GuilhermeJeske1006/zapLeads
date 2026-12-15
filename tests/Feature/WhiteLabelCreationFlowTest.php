<?php

namespace Tests\Feature;

use App\Livewire\Platform\DomainsManager;
use App\Models\Brand;
use App\Models\Domain;
use App\Models\Empresa;
use App\Models\User;
use App\Services\WhiteLabel\Contracts\DnsLookup;
use App\Services\WhiteLabel\Contracts\TlsProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WhiteLabelCreationFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_creation_assignment_dns_tls_login_and_revocation_through_livewire(): void
    {
        config(['domains.enabled' => true, 'domains.cname_target' => 'domains.plataforma.example']);
        $admin = User::factory()->create(['onboarding_completed_at' => now()]);
        $admin->forceFill(['is_master_admin' => true])->save();
        $owner = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = Empresa::create(['user_id' => $owner->id, 'nome' => 'Cliente White Label']);

        $this->app->instance(DnsLookup::class, new class implements DnsLookup {
            public function txtRecords(string $host): array
            {
                $domain = Domain::where('hostname', 'portal.cliente.example')->firstOrFail();
                return $host === $domain->txtRecordHost() ? [$domain->txtRecordValue()] : [];
            }
            public function cnameTargets(string $host): array
            {
                return ['domains.plataforma.example'];
            }
        });
        $tls = \Mockery::mock(TlsProvisioner::class);
        $tls->shouldReceive('providerName')->andReturn('test');
        $tls->shouldReceive('requestCertificate')->once()->andReturn([
            'status' => Domain::TLS_ACTIVE, 'external_id' => 'test-certificate',
            'expires_at' => now()->addDays(90), 'error' => null,
        ]);
        $tls->shouldReceive('revoke')->once();
        $this->app->instance(TlsProvisioner::class, $tls);

        $form = Livewire::actingAs($admin)->test(DomainsManager::class)
            ->set('brandSlug', 'cliente-wl')->set('brandNome', 'Cliente White Label')
            ->set('brandCorPrimaria', '#2563eb')->set('brandCorFundo', '#f8fafc')
            ->set('brandTema', 'light')->set('brandSuporteEmail', 'suporte@cliente.example')
            ->set('brandSuporteUrl', 'https://cliente.example/suporte')
            ->set('brandTermosUrl', 'https://cliente.example/termos')
            ->call('createBrand')->assertHasNoErrors();
        $brand = Brand::where('slug', 'cliente-wl')->firstOrFail();
        $form->set('assignEmpresaId', $empresa->id)->set('assignBrandId', $brand->id)
            ->call('assignBrandToEmpresa')->assertHasNoErrors();
        $this->assertSame($brand->id, $empresa->fresh()->brand_id);
        $form->set('domainHostname', 'portal.cliente.example')
            ->set('domainEmpresaId', $empresa->id)->set('domainBrandId', $brand->id)
            ->set('domainTipo', Domain::TYPE_TENANT_CUSTOM)
            ->call('registerDomain')->assertHasNoErrors();
        $domain = Domain::where('hostname', 'portal.cliente.example')->firstOrFail();
        $this->assertSame(Domain::STATUS_PENDING, $domain->status);
        $this->get('http://portal.cliente.example/brand-config')->assertNotFound();
        $form->call('verifyDns', $domain->id)->assertHasNoErrors();
        $this->assertSame(Domain::STATUS_VERIFIED, $domain->fresh()->status);
        $this->get('http://portal.cliente.example/brand-config')->assertNotFound();
        $form->call('provisionTls', $domain->id)->assertHasNoErrors();
        $this->assertTrue($domain->fresh()->isActive());
        $this->get('http://portal.cliente.example/brand-config')->assertOk()
            ->assertJson(['name' => 'Cliente White Label', 'primary_color' => '#2563eb', 'theme' => 'light']);
        auth()->logout();
        $this->get('http://portal.cliente.example/login')->assertOk()
            ->assertSee('Cliente White Label')->assertSee('data-theme="light"', false)
            ->assertSee('https://cliente.example/suporte')->assertSee('https://cliente.example/termos');
        $this->post('http://portal.cliente.example/login', [
            'email' => $owner->email, 'password' => 'password',
        ])->assertSessionHasNoErrors()->assertRedirect('/');
        $this->assertAuthenticatedAs($owner);
        $this->get('http://portal.cliente.example/')->assertOk()->assertSee('Cliente White Label');
        $outsider = User::factory()->create(['onboarding_completed_at' => now()]);
        Empresa::create(['user_id' => $outsider->id, 'nome' => 'Outra empresa']);
        $this->actingAs($outsider)->get('http://portal.cliente.example/')->assertForbidden();
        Livewire::actingAs($admin)->test(DomainsManager::class)
            ->call('disableDomain', $domain->id)->assertHasNoErrors();
        $this->get('http://portal.cliente.example/brand-config')->assertNotFound();
    }

    public function test_editing_brand_preserves_assets_login_and_module_settings(): void
    {
        $admin = User::factory()->create(['onboarding_completed_at' => now()]);
        $admin->forceFill(['is_master_admin' => true])->save();
        $settings = [
            'logo_path' => 'brands/cliente/logo.png', 'favicon_path' => 'brands/cliente/favicon.ico',
            'login_titulo' => 'Portal do Cliente', 'login_subtitulo' => 'Acesso exclusivo',
            'modulos' => ['dashboard', 'empresa'],
        ];
        $brand = Brand::create(array_merge($settings, ['slug' => 'cliente', 'nome' => 'Cliente']));
        Livewire::actingAs($admin)->test(DomainsManager::class)
            ->call('editBrand', $brand->id)->set('brandNome', 'Cliente Editado')
            ->set('brandCorPrimaria', '#dc2626')->set('brandCorFundo', '#fff7ed')->set('brandTema', 'light')
            ->call('createBrand')->assertHasNoErrors();
        $brand->refresh();
        $this->assertSame($settings, $brand->only(array_keys($settings)));
        $this->assertSame('#dc2626', $brand->cor_primaria);
        $this->assertSame('#fff7ed', $brand->cor_fundo);
        $this->assertSame('light', $brand->tema);
    }
}
