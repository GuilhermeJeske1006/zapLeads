<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Domain;
use App\Models\Empresa;
use App\Models\User;
use App\Services\WhiteLabel\BrandConfig;
use App\Services\WhiteLabel\CloudflareTlsProvisioner;
use App\Services\WhiteLabel\Contracts\CertificateProbe;
use Carbon\CarbonInterface;
use App\Services\WhiteLabel\Contracts\DnsLookup;
use App\Services\WhiteLabel\Contracts\TlsProvisioner;
use App\Services\WhiteLabel\DomainService;
use App\Services\WhiteLabel\ManualTlsProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class WhiteLabelDomainsTest extends TestCase
{
    use RefreshDatabase;

    public function test_local_preview_requires_loopback_and_never_activates_the_tenant_domain(): void
    {
        config(['domains.enabled' => true, 'domains.local_preview' => true]);
        [, $empresa] = $this->userWithEmpresa();
        $brand = Brand::create(['slug' => 'preview', 'nome' => 'Prévia', 'ativo' => true]);
        $domain = Domain::create([
            'hostname' => 'demo.localhost', 'brand_id' => $brand->id, 'empresa_id' => $empresa->id,
            'tipo' => Domain::TYPE_TENANT_SUBDOMAIN, 'verification_token' => 'test',
        ]);
        $url = 'http://demo.localhost/brand-config';
        $this->get($url)->assertNotFound();
        app()->instance('env', 'local');
        $this->get($url)->assertOk()->assertJson(['name' => 'Prévia']);
        $this->assertFalse($domain->fresh()->isActive());
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->get($url)->assertNotFound();
        $domain->update(['status' => Domain::STATUS_DISABLED]);
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->get($url)->assertNotFound();
    }

    public function test_brand_panel_and_domains_manager_show_open_links_only_for_openable_domains(): void
    {
        config(['domains.enabled' => true, 'domains.local_preview' => true]);
        app()->instance('env', 'local');

        $master = User::factory()->create(['onboarding_completed_at' => now()]);
        $master->forceFill(['is_master_admin' => true])->save();
        [, $empresa] = $this->userWithEmpresa();

        $brand = Brand::create(['slug' => 'marca-links', 'nome' => 'Marca Links', 'ativo' => true]);
        $active = $this->activateDomain('ativo.marca.example', $brand, Domain::TYPE_TENANT_CUSTOM, $empresa);
        $preview = Domain::create([
            'hostname' => 'demo.localhost',
            'tipo' => Domain::TYPE_TENANT_SUBDOMAIN,
            'brand_id' => $brand->id,
            'empresa_id' => $empresa->id,
            'status' => Domain::STATUS_PENDING,
            'verification_token' => 'tok-preview',
        ]);
        $pending = Domain::create([
            'hostname' => 'pendente.marca.example',
            'tipo' => Domain::TYPE_TENANT_CUSTOM,
            'brand_id' => $brand->id,
            'empresa_id' => $empresa->id,
            'status' => Domain::STATUS_PENDING,
            'verification_token' => 'tok-pending',
        ]);

        // Domain::openUrl respects active HTTPS, loopback preview with port, pending and inactive brand.
        $localReq = \Illuminate\Http\Request::create('http://127.0.0.1:8000/admin/dominios', 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $defaultPortReq = \Illuminate\Http\Request::create('http://127.0.0.1/admin/dominios', 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $this->assertSame('https://ativo.marca.example/login', $active->openUrl($localReq));
        $this->assertSame('http://demo.localhost:8000/login', $preview->openUrl($localReq));
        $this->assertSame('http://demo.localhost/login', $preview->openUrl($defaultPortReq));
        $this->assertNull($pending->openUrl($localReq));

        // Painel da Marca (/marca/{brand}/painel) shows links for active and local preview, not pending.
        $this->actingAs($master)
            ->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->get("http://localhost:8000/marca/{$brand->id}/painel")
            ->assertOk()
            ->assertSee('Domínios da Marca (3)')
            ->assertSee('href="https://ativo.marca.example/login"', false)
            ->assertSee('Abrir sistema')
            ->assertSee('href="http://demo.localhost:8000/login"', false)
            ->assertSee('Abrir prévia local')
            ->assertDontSee('pendente.marca.example/login', false);

        // Superadmin /admin/dominios shows both open links too.
        $this->actingAs($master)
            ->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->get('http://localhost:8000/admin/dominios')
            ->assertOk()
            ->assertSee('href="https://ativo.marca.example/login"', false)
            ->assertSee('Abrir sistema')
            ->assertSee('href="http://demo.localhost:8000/login"', false)
            ->assertSee('Abrir prévia local')
            ->assertDontSee('pendente.marca.example/login', false);

        // Inactive brand returns null for openUrl (ResolveDomain returns 404).
        $brand->update(['ativo' => false]);
        $this->assertNull($active->fresh('brand')->openUrl($localReq));
    }

    public function test_two_active_domains_render_different_brands_menus_and_enforce_modules_in_backend(): void
    {
        config(['domains.enabled' => true]);

        [$userA, $empresaA] = $this->userWithEmpresa();
        [$userB, $empresaB] = $this->userWithEmpresa();

        $brandA = Brand::create([
            'slug' => 'imob-alpha',
            'nome' => 'Imob Alpha',
            'cor_primaria' => '#2563eb',
            'cor_fundo' => '#0f172a',
            'login_titulo' => 'Portal Imob Alpha',
            'login_subtitulo' => 'Atendimento imobiliário inteligente',
            'modulos' => ['dashboard', 'chat', 'leads', 'agenda', 'empresa'],
        ]);
        $brandB = Brand::create([
            'slug' => 'comercial-beta',
            'nome' => 'Comercial Beta',
            'cor_primaria' => '#dc2626',
            'cor_fundo' => '#18181b',
            'login_titulo' => 'Central Beta',
            'modulos' => ['dashboard', 'prospeccao', 'piloto', 'produtos', 'empresa'],
        ]);

        $this->activateDomain('imob.plataforma.example', $brandA, Domain::TYPE_TENANT_CUSTOM, $empresaA);
        $this->activateDomain('app.beta.example', $brandB, Domain::TYPE_TENANT_CUSTOM, $empresaB);

        // Minimal public config differs per hostname and contains no internal secrets.
        $this->get('http://imob.plataforma.example/brand-config')
            ->assertOk()
            ->assertJson([
                'name' => 'Imob Alpha',
                'primary_color' => '#2563eb',
                'login_title' => 'Portal Imob Alpha',
                'modules' => ['dashboard', 'leads', 'chat', 'agenda', 'empresa'],
            ])
            ->assertJsonMissing(['verification_token', 'empresa_id']);

        $this->get('http://app.beta.example/brand-config')
            ->assertOk()
            ->assertJson([
                'name' => 'Comercial Beta',
                'primary_color' => '#dc2626',
                'login_title' => 'Central Beta',
                'modules' => ['dashboard', 'prospeccao', 'piloto', 'produtos', 'empresa'],
            ]);

        // Guest login screen shows each brand's own title and theme token.
        $this->get('http://imob.plataforma.example/login')
            ->assertOk()
            ->assertSee('Portal Imob Alpha')
            ->assertSee('--brand-primary: #2563eb')
            ->assertDontSee('Central Beta');

        $this->get('http://app.beta.example/login')
            ->assertOk()
            ->assertSee('Central Beta')
            ->assertSee('--brand-primary: #dc2626')
            ->assertDontSee('Portal Imob Alpha');

        // Authenticated UI renders different sidebar menus for A and B.
        $dashA = $this->actingAs($userA)->get('http://imob.plataforma.example/')->assertOk();
        $dashA->assertSee('Imob Alpha');
        $dashA->assertSee('--brand-primary: #2563eb', false)
            ->assertSee('--brand-bg: #0f172a', false)
            ->assertSee('--color-green-600: var(--brand-solid)', false)
            ->assertSee('--color-emerald-500: var(--brand-primary)', false)
            ->assertDontSee('--brand-primary: #dc2626', false);
        $navA = $this->extractNav($dashA->getContent());
        $this->assertStringContainsString('/chat', $navA);
        $this->assertStringNotContainsString('/prospeccao', $navA);
        $this->assertStringNotContainsString('/produtos', $navA);

        $dashB = $this->actingAs($userB)->get('http://app.beta.example/')->assertOk();
        $dashB->assertSee('Comercial Beta');
        $dashB->assertSee('--brand-primary: #dc2626', false)
            ->assertSee('--brand-bg: #18181b', false)
            ->assertDontSee('--brand-primary: #2563eb', false);
        $navB = $this->extractNav($dashB->getContent());
        $this->assertStringContainsString('/prospeccao', $navB);
        $this->assertStringContainsString('/produtos', $navB);
        $this->assertStringNotContainsString('/chat', $navB);

        // Backend enforces disabled modules directly (not just hidden in UI).
        $this->actingAs($userA)->get('http://imob.plataforma.example/prospeccao')->assertForbidden();
        $this->actingAs($userA)->get('http://imob.plataforma.example/produtos')->assertForbidden();
        $this->actingAs($userA)->get('http://imob.plataforma.example/chat')->assertOk();

        $this->actingAs($userB)->get('http://app.beta.example/chat')->assertForbidden();
        $this->actingAs($userB)->get('http://app.beta.example/produtos')->assertOk();
    }

    public function test_unknown_host_and_unverified_domains_are_rejected_without_fallback(): void
    {
        config(['domains.enabled' => true, 'domains.allowed_hosts' => ['localhost']]);

        [, $empresa] = $this->userWithEmpresa();
        $brand = Brand::create(['slug' => 'cliente-x', 'nome' => 'Cliente X']);

        // Unknown host -> 404.
        $this->get('http://desconhecido.attacker.example/login')->assertNotFound();
        $this->get('http://desconhecido.attacker.example/brand-config')->assertNotFound();

        // Pending, verified (no TLS), provisioning, failed and disabled domains -> 404.
        foreach ([
            ['host' => 'pending.cliente.example', 'status' => Domain::STATUS_PENDING, 'dns' => null, 'tls' => Domain::TLS_NONE],
            ['host' => 'verified.cliente.example', 'status' => Domain::STATUS_VERIFIED, 'dns' => now(), 'tls' => Domain::TLS_NONE],
            ['host' => 'prov.cliente.example', 'status' => Domain::STATUS_PROVISIONING, 'dns' => now(), 'tls' => Domain::TLS_PROVISIONING],
            ['host' => 'failed.cliente.example', 'status' => Domain::STATUS_FAILED, 'dns' => null, 'tls' => Domain::TLS_FAILED],
            ['host' => 'disabled.cliente.example', 'status' => Domain::STATUS_DISABLED, 'dns' => null, 'tls' => Domain::TLS_NONE],
            // Even if status were tampered to active without active TLS, isActive() refuses it.
            ['host' => 'fakeactive.cliente.example', 'status' => Domain::STATUS_ACTIVE, 'dns' => now(), 'tls' => Domain::TLS_PROVISIONING],
        ] as $case) {
            Domain::create([
                'hostname' => $case['host'],
                'tipo' => Domain::TYPE_TENANT_CUSTOM,
                'brand_id' => $brand->id,
                'empresa_id' => $empresa->id,
                'status' => $case['status'],
                'verification_token' => bin2hex(random_bytes(32)),
                'dns_verified_at' => $case['dns'],
                'tls_status' => $case['tls'],
            ]);

            $this->get("http://{$case['host']}/login")->assertNotFound();
        }

        // Allowed base platform host still works.
        $this->get('http://localhost/login')->assertOk();
    }

    public function test_user_from_tenant_a_cannot_access_tenant_b_domain_and_non_admin_cannot_access_admin_domain(): void
    {
        config(['domains.enabled' => true]);

        [$userA, $empresaA] = $this->userWithEmpresa();
        [$userB, $empresaB] = $this->userWithEmpresa();
        $master = User::factory()->create(['onboarding_completed_at' => now()]);
        $master->forceFill(['is_master_admin' => true])->save();
        Empresa::create(['user_id' => $master->id, 'nome' => 'Platform Admin']);

        $brand = Brand::create(['slug' => 'marca-shared', 'nome' => 'Marca Shared']);
        $this->activateDomain('app.a.example', $brand, Domain::TYPE_TENANT_CUSTOM, $empresaA);
        $this->activateDomain('app.b.example', $brand, Domain::TYPE_TENANT_CUSTOM, $empresaB);
        $this->activateDomain('admin.plataforma.example', $brand, Domain::TYPE_ADMIN, null);

        // Cross-tenant access blocked even when authenticated.
        $this->actingAs($userA)->get('http://app.a.example/')->assertOk();
        $this->actingAs($userA)->get('http://app.b.example/')->assertForbidden();
        $this->actingAs($userB)->get('http://app.a.example/')->assertForbidden();

        // Admin domain requires master admin.
        $this->actingAs($userA)->get('http://admin.plataforma.example/')->assertForbidden();
        $this->actingAs($master)->get('http://admin.plataforma.example/')->assertOk();
    }

    public function test_webhooks_bypass_domain_allowlist_and_rely_on_channel_auth(): void
    {
        config(['domains.enabled' => true, 'domains.allowed_hosts' => ['localhost'], 'twilio.webhook_validate' => false]);

        // Even on an unmapped host, central webhook endpoint is reachable (not 404 by domain filter).
        $this->post('http://hooks.central.example/webhook/twilio', ['From' => 'whatsapp:+5547999998888', 'To' => 'whatsapp:+5547000000000', 'Body' => 'Oi'])
            ->assertNoContent();
    }

    public function test_dns_verification_manual_tls_never_fakes_active_and_cloudflare_adapter_activates_and_prevents_takeover(): void
    {
        config([
            'domains.cname_target' => 'domains.plataforma.example',
            'domains.cloudflare.zone_id' => 'zone_123',
            'domains.cloudflare.api_token' => 'cf_tok',
            'domains.cloudflare.api_base' => 'https://api.cloudflare.test/client/v4',
        ]);

        $brand = Brand::create(['slug' => 'parceiro', 'nome' => 'Parceiro']);
        [, $empresa] = $this->userWithEmpresa();

        // Fake DNS lookup controllable per test step.
        $dnsState = ['txt' => [], 'cname' => []];
        $fakeDns = new class($dnsState) implements DnsLookup {
            public function __construct(public array &$state) {}
            public function txtRecords(string $host): array { return $this->state['txt'][$host] ?? []; }
            public function cnameTargets(string $host): array { return $this->state['cname'][$host] ?? []; }
        };

        // 1. Register + DNS fail when TXT missing.
        $noCertificate = new class implements CertificateProbe {
            public function validCertificateExpiry(string $hostname): ?CarbonInterface { return null; }
        };
        $manualService = new DomainService($fakeDns, new ManualTlsProvisioner($noCertificate));
        $domain = $manualService->register($brand, 'App.Cliente.Example', Domain::TYPE_TENANT_CUSTOM, $empresa);
        $this->assertSame('app.cliente.example', $domain->hostname);
        $this->assertSame(Domain::STATUS_PENDING, $domain->status);

        // Cannot provision TLS before DNS verification.
        try {
            $manualService->provisionTls($domain);
            $this->fail('Expected InvalidArgumentException before DNS verification.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // TXT present, CNAME still missing -> fails verification.
        $dnsState['txt'][$domain->txtRecordHost()] = [$domain->txtRecordValue()];
        $domain = $manualService->verifyDns($domain);
        $this->assertSame(Domain::STATUS_FAILED, $domain->status);
        $this->assertNull($domain->dns_verified_at);

        // TXT + CNAME present -> verified (still not active!).
        $dnsState['cname']['app.cliente.example'] = ['domains.plataforma.example'];
        $domain = $manualService->verifyDns($domain);
        $this->assertSame(Domain::STATUS_VERIFIED, $domain->status);
        $this->assertFalse($domain->isActive());

        // ManualTlsProvisioner NEVER simulates an active certificate.
        $domain = $manualService->provisionTls($domain);
        $this->assertSame(Domain::STATUS_PROVISIONING, $domain->status);
        $this->assertSame(Domain::TLS_PROVISIONING, $domain->tls_status);
        $this->assertFalse($domain->isActive());

        // 2. Cloudflare adapter confirms active TLS -> domain becomes active!
        Http::fake([
            'api.cloudflare.test/client/v4/zones/zone_123/custom_hostnames' => Http::response([
                'success' => true,
                'result' => [
                    'id' => 'ch_abc',
                    'ssl' => [
                        'status' => 'active',
                        'certificates' => [['expires_on' => '2027-06-01T00:00:00Z']],
                    ],
                ],
            ]),
            'api.cloudflare.test/client/v4/zones/zone_123/custom_hostnames/ch_abc' => Http::response(['success' => true]),
        ]);

        $cfService = new DomainService($fakeDns, new CloudflareTlsProvisioner);
        $domain = $cfService->provisionTls($domain);
        $this->assertTrue($domain->isActive());
        $this->assertSame('ch_abc', $domain->tls_external_id);
        $this->assertNotNull($domain->activated_at);

        // 3. Domain takeover prevention: DNS TXT removed on an active domain -> disabled, TLS revoked, token rotated.
        $oldToken = $domain->verification_token;
        $dnsState['txt'] = [];
        $domain = $cfService->refreshStatus($cfService->refreshStatus($domain));
        $this->assertTrue($domain->isActive(), 'Two missing answers are not yet a loss.');
        $domain = $cfService->refreshStatus($domain);
        $this->assertSame(Domain::STATUS_DISABLED, $domain->status);
        $this->assertFalse($domain->isActive());
        $this->assertNull($domain->tls_external_id);
        $this->assertNotSame($oldToken, $domain->verification_token);
        Http::assertSent(fn ($req) => $req->method() === 'DELETE' && str_contains($req->url(), '/custom_hostnames/ch_abc'));
    }

    public function test_hostname_normalization_and_brand_config_reject_unsafe_inputs(): void
    {
        foreach ([
            '',
            'https://app.example.com',
            'app.example.com:8443',
            'app.example.com/path',
            '*.example.com',
            '127.0.0.1',
            'localhost',
            '-bad.example.com',
        ] as $badHost) {
            try {
                Domain::normalizeHostname($badHost);
                $this->fail("Expected InvalidArgumentException for host '{$badHost}'");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ([
            ['slug' => 'ok', 'nome' => '<script>alert(1)</script>'],
            ['slug' => 'ok', 'nome' => 'Marca', 'cor_primaria' => 'red; background:url(javascript:alert(1))'],
            ['slug' => 'ok', 'nome' => 'Marca', 'suporte_url' => 'javascript:alert(1)'],
            ['slug' => 'ok', 'nome' => 'Marca', 'termos_url' => 'http://insecure.example'],
            ['slug' => 'ok', 'nome' => 'Marca', 'logo_path' => '../etc/passwd.png'],
            ['slug' => 'ok', 'nome' => 'Marca', 'logo_path' => 'logos/evil.svg'],
            ['slug' => 'ok', 'nome' => 'Marca', 'modulos' => ['inexistente']],
        ] as $badBrand) {
            try {
                BrandConfig::normalize($badBrand);
                $this->fail('Expected InvalidArgumentException for ' . json_encode($badBrand));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_session_cookie_configuration_is_host_only_and_httponly(): void
    {
        $this->assertNull(config('session.domain'));
        $this->assertTrue((bool) config('session.http_only'));
        $this->assertSame('lax', config('session.same_site'));
    }

    public function test_white_label_login_applies_theme_tokens_and_support_terms_links(): void
    {
        config(['domains.enabled' => true]);

        $brand = Brand::create([
            'slug' => 'marca-theme',
            'nome' => 'Marca Theme',
            'cor_primaria' => '#2563eb',
            'cor_fundo' => '#0f172a',
            'tema' => 'light',
            'login_titulo' => 'Acesso Parceiro',
            'suporte_url' => 'https://suporte.parceiro.example',
            'termos_url' => 'https://termos.parceiro.example',
            'ativo' => true,
        ]);

        Domain::create([
            'hostname' => 'portal.parceiro.example',
            'tipo' => Domain::TYPE_PARTNER,
            'brand_id' => $brand->id,
            'status' => Domain::STATUS_ACTIVE,
            'verification_token' => 'tok-theme-1',
            'dns_verified_at' => now(),
            'tls_provider' => 'manual',
            'tls_status' => Domain::TLS_ACTIVE,
            'activated_at' => now(),
        ]);

        $this->get('http://portal.parceiro.example/login')
            ->assertOk()
            ->assertSee('data-theme="light"', false)
            ->assertSee('--brand-primary: #2563eb', false)
            ->assertSee('--brand-bg: #0f172a', false)
            ->assertSee('--color-gray-950: var(--brand-bg)', false)
            ->assertSee('--focus: var(--brand-text)', false)
            ->assertSee('--color-green-600: var(--brand-solid)', false)
            ->assertDontSee('background-color: #f8fafc !important', false)
            ->assertSee('var(--brand-primary, #16a34a)', false)
            ->assertSee('https://suporte.parceiro.example', false)
            ->assertSee('https://termos.parceiro.example', false);
    }

    public function test_onboarding_and_public_catalog_apply_brand_colors(): void
    {
        config(['domains.enabled' => true]);
        [, $empresa] = $this->userWithEmpresa();
        $empresa->update(['slug' => 'loja-cores', 'ativo' => true]);
        $brand = Brand::create([
            'slug' => 'cores', 'nome' => 'Marca Cores',
            'cor_primaria' => '#dc2626', 'cor_fundo' => '#fff7ed', 'tema' => 'light',
        ]);
        $this->activateDomain('cores.cliente.example', $brand, Domain::TYPE_TENANT_CUSTOM, $empresa);

        // Sign-up is not offered on a tenant's own domain, only on a brand's.
        $this->activateDomain('cadastro.cliente.example', $brand, Domain::TYPE_PARTNER, null);

        foreach (['http://cadastro.cliente.example/onboarding/conta', 'http://cores.cliente.example/loja/loja-cores'] as $url) {
            $this->get($url)
                ->assertOk()
                ->assertSee('data-theme="light"', false)
                ->assertSee('--brand-primary: #dc2626', false)
                ->assertSee('--brand-bg: #fff7ed', false)
                ->assertSee('--color-gray-950: var(--brand-bg)', false);
        }
    }

    public function test_domains_manage_artisan_command_lifecycle(): void
    {
        [, $empresa] = $this->userWithEmpresa();

        $this->artisan('domains:manage', [
            'acao' => 'criar-marca',
            '--slug' => 'cli-brand',
            '--nome' => 'Marca CLI',
            '--cor' => '#0ea5e9',
            '--modulos' => 'dashboard,chat',
        ])->assertSuccessful();

        $this->artisan('domains:manage', [
            'acao' => 'registrar',
            '--slug' => 'cli-brand',
            '--host' => 'cli.cliente.example',
            '--tipo' => Domain::TYPE_TENANT_CUSTOM,
            '--empresa' => $empresa->id,
        ])->assertSuccessful();

        $this->artisan('domains:refresh', ['--dry-run' => true])
            ->expectsOutputToContain('cli.cliente.example (status=pending')
            ->assertSuccessful();

        $domain = Domain::where('hostname', 'cli.cliente.example')->firstOrFail();
        $this->assertSame(Domain::STATUS_PENDING, $domain->status);

        $this->artisan('domains:manage', ['acao' => 'listar'])->assertSuccessful();
        $this->artisan('domains:manage', ['acao' => 'desativar', '--host' => 'cli.cliente.example'])->assertSuccessful();
        $this->assertSame(Domain::STATUS_DISABLED, $domain->fresh()->status);
    }

    private function extractNav(string $html): string
    {
        preg_match('/<nav\b[^>]*>(.*?)<\/nav>/s', $html, $matches);

        return $matches[1] ?? '';
    }

    private function activateDomain(string $host, Brand $brand, string $tipo, ?Empresa $empresa): Domain
    {
        return Domain::create([
            'hostname' => $host,
            'tipo' => $tipo,
            'brand_id' => $brand->id,
            'empresa_id' => $empresa?->id,
            'status' => Domain::STATUS_ACTIVE,
            'verification_token' => bin2hex(random_bytes(32)),
            'dns_verified_at' => now(),
            'tls_provider' => 'cloudflare',
            'tls_status' => Domain::TLS_ACTIVE,
            'activated_at' => now(),
        ]);
    }

    /** @return array{User, Empresa} */
    private function userWithEmpresa(): array
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);

        return [$user, Empresa::create(['user_id' => $user->id, 'nome' => 'Empresa ' . $user->id])];
    }
}
