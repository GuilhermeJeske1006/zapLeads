<?php

namespace Tests\Feature;

use App\Livewire\Platform\DomainsManager;
use App\Models\Brand;
use App\Models\Domain;
use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\Seller;
use App\Models\User;
use App\Services\WhiteLabel\CloudflareTlsProvisioner;
use App\Services\WhiteLabel\Contracts\CertificateProbe;
use App\Services\WhiteLabel\Contracts\DnsLookup;
use App\Services\WhiteLabel\Contracts\DnsLookupException;
use App\Services\WhiteLabel\DomainService;
use App\Services\WhiteLabel\ManualTlsProvisioner;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Tests\TestCase;

class WhiteLabelDomainFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_platform_hosts_cannot_be_registered_and_a_stale_row_does_not_take_them_down(): void
    {
        config([
            'domains.enabled' => true,
            'domains.allowed_hosts' => ['painel.plataforma.example'],
            'domains.cname_target' => 'domains.plataforma.example',
        ]);
        $brand = $this->brand('marca');

        foreach (['Painel.Plataforma.Example', 'domains.plataforma.example'] as $host) {
            try {
                app(DomainService::class)->register($brand, $host);
                $this->fail("{$host} should be reserved");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // Rows created before the rule existed: pending, or bound to one empresa.
        [, $empresa] = $this->tenant('Alfa');
        $row = Domain::create(['hostname' => 'painel.plataforma.example', 'brand_id' => $brand->id, 'verification_token' => 't']);
        $this->get('http://painel.plataforma.example/login')->assertOk();

        $row->update(['empresa_id' => $empresa->id, 'status' => Domain::STATUS_ACTIVE, 'dns_verified_at' => now(), 'tls_status' => Domain::TLS_ACTIVE]);
        $this->get('http://painel.plataforma.example/onboarding/conta')->assertOk();
    }

    public function test_one_off_dns_failures_keep_an_active_domain_up(): void
    {
        $dns = new class implements DnsLookup {
            public bool $down = false;
            public array $txt = [];
            public function txtRecords(string $host): array
            {
                return $this->down ? throw new DnsLookupException('sem resposta') : $this->txt;
            }
            public function cnameTargets(string $host): array { return []; }
        };
        $service = new DomainService($dns, new ManualTlsProvisioner($this->probe(now()->addMonth())));

        $domain = $service->register($this->brand('marca'), 'app.cliente.example', Domain::TYPE_PRODUCT);
        $dns->txt = [$domain->txtRecordValue()];
        $domain = $service->provisionTls($service->verifyDns($domain));
        $this->assertTrue($domain->isActive());

        // Resolver not answering: nothing learned, however often.
        $dns->down = true;
        foreach (range(1, 5) as $i) {
            $domain = $service->refreshStatus($domain);
        }
        $this->assertTrue($domain->isActive());
        $this->assertSame(0, $domain->dns_failures);
        $dns->down = false;

        // Empty answers: two are tolerated, manual checks do not count, a good one starts over.
        $dns->txt = [];
        $domain = $service->refreshStatus($service->refreshStatus($domain));
        foreach (range(1, 3) as $i) {
            $domain = $service->verifyDns($domain);
        }
        $this->assertTrue($domain->isActive());
        $this->assertSame(2, $domain->dns_failures);

        $dns->txt = [$domain->txtRecordValue()];
        $this->assertSame(0, $service->refreshStatus($domain)->dns_failures);

        $dns->txt = [];
        foreach (range(1, 3) as $i) {
            $domain = $service->refreshStatus($domain);
        }
        $this->assertSame(Domain::STATUS_DISABLED, $domain->status);
    }

    public function test_cloudflare_outage_keeps_the_certificate_and_only_a_missing_hostname_fails_it(): void
    {
        config(['domains.cloudflare.zone_id' => 'z', 'domains.cloudflare.api_token' => 't', 'domains.cloudflare.api_base' => 'https://cf.test/v4']);
        $domain = new Domain(['hostname' => 'a.example.com', 'tls_status' => Domain::TLS_ACTIVE, 'tls_external_id' => 'ch_1']);

        Http::fakeSequence()
            ->push([], 500)
            ->push([], 429)
            ->pushResponse(fn () => throw new ConnectionException('timeout'))
            ->push([], 404);

        $cloudflare = new CloudflareTlsProvisioner;
        foreach (range(1, 3) as $i) {
            $this->assertSame(Domain::TLS_ACTIVE, $cloudflare->checkStatus($domain)['status']);
        }
        $this->assertSame(Domain::TLS_FAILED, $cloudflare->checkStatus($domain)['status']);
    }

    public function test_manual_tls_activates_only_after_a_valid_certificate_is_seen(): void
    {
        $none = new ManualTlsProvisioner($this->probe(null));
        $valid = new ManualTlsProvisioner($this->probe(now()->addMonth()));
        $domain = new Domain(['hostname' => 'a.example.com']);

        $this->assertSame(Domain::TLS_PROVISIONING, $none->requestCertificate($domain)['status']);
        $this->assertSame(Domain::TLS_ACTIVE, $valid->checkStatus($domain)['status']);

        $domain->fill(['tls_status' => Domain::TLS_ACTIVE, 'tls_expires_at' => now()->addDay()]);
        $this->assertSame(Domain::TLS_ACTIVE, $none->checkStatus($domain)['status']);
        $domain->tls_expires_at = now()->subDay();
        $this->assertSame(Domain::TLS_PROVISIONING, $none->checkStatus($domain)['status']);
    }

    public function test_tenant_domain_shows_and_changes_only_that_empresa_including_livewire_updates(): void
    {
        config(['domains.enabled' => true]);
        $brand = $this->brand('marca');
        [, $alfa] = $this->tenant('Alfa');
        [$member, $beta] = $this->tenant('Beta');
        EmpresaUser::create(['empresa_id' => $alfa->id, 'user_id' => $member->id, 'role' => EmpresaUser::ROLE_ADMIN]);
        $this->domain('alfa.cliente.example', $brand, $alfa);
        Seller::create(['empresa_id' => $alfa->id, 'nome' => 'Vendedora da Alfa']);
        $betaSeller = Seller::create(['empresa_id' => $beta->id, 'nome' => 'Vendedor da Beta']);

        $page = $this->actingAs($member)->get('http://alfa.cliente.example/calendario')
            ->assertOk()
            ->assertSee('Vendedora da Alfa')
            ->assertDontSee('Vendedor da Beta');

        // Without an empresa of their own, a member still gets the pages.
        $guestMember = User::factory()->create(['onboarding_completed_at' => now()]);
        EmpresaUser::create(['empresa_id' => $alfa->id, 'user_id' => $guestMember->id, 'role' => EmpresaUser::ROLE_ADMIN]);
        $this->actingAs($guestMember)->get('http://alfa.cliente.example/calendario')->assertOk()->assertSee('Vendedora da Alfa');

        $this->actingAs($member);
        $this->livewireUpdate('alfa.cliente.example', $page, 'sellers-panel', 'save', ['nome' => 'Novo vendedor'])->assertOk();
        $this->assertDatabaseHas('sellers', ['nome' => 'Novo vendedor', 'empresa_id' => $alfa->id]);
        $this->livewireUpdate('alfa.cliente.example', $page, 'sellers-panel', 'edit', [], [$betaSeller->id])->assertNotFound();

        // The update endpoint repeats the page's checks.
        [$stranger] = $this->tenant('Gama');
        $this->actingAs($stranger);
        $this->livewireUpdate('alfa.cliente.example', $page, 'sellers-panel', 'save', ['nome' => 'Invasor'])->assertForbidden();
        $this->assertDatabaseMissing('sellers', ['nome' => 'Invasor']);

        $this->actingAs($member);
        $brand->update(['modulos' => ['dashboard']]);
        $this->livewireUpdate('alfa.cliente.example', $page, 'sellers-panel', 'save', ['nome' => 'Sem módulo'])->assertForbidden();
    }

    public function test_catalogs_are_served_only_by_their_own_domain(): void
    {
        config(['domains.enabled' => true, 'domains.allowed_hosts' => ['localhost']]);
        $own = $this->brand('propria');
        [, $alfa] = $this->tenant('Alfa', ['slug' => 'alfa', 'brand_id' => $own->id]);
        $this->tenant('Beta', ['slug' => 'beta']);
        $this->domain('alfa.cliente.example', $own, $alfa);
        $this->domain('marca.parceiro.example', $own, null);
        $lead = ['nome' => 'Ana', 'telefone' => '47999990000'];

        $this->get('http://alfa.cliente.example/loja/alfa')->assertOk();
        $this->get('http://alfa.cliente.example/loja/beta')->assertNotFound();
        $this->postJson('http://alfa.cliente.example/loja/beta/lead', $lead)->assertNotFound();
        $this->get('http://marca.parceiro.example/loja/alfa')->assertOk();
        $this->get('http://marca.parceiro.example/loja/beta')->assertNotFound();
        $this->get('http://localhost/loja/beta')->assertOk();
        $this->assertDatabaseCount('leads', 0);
    }

    public function test_sign_up_is_closed_on_tenant_domains_and_branded_on_brand_domains(): void
    {
        config(['domains.enabled' => true]);
        $brand = $this->brand('parceira', 'Marca Parceira');
        [, $alfa] = $this->tenant('Alfa');
        $this->domain('alfa.cliente.example', $brand, $alfa);
        $this->domain('portal.parceiro.example', $brand, null);
        $form = ['name' => 'Novo', 'email' => 'novo@example.com', 'password' => 'Senha-forte-123', 'password_confirmation' => 'Senha-forte-123'];

        $this->get('http://alfa.cliente.example/login')->assertOk()->assertDontSee('alfa.cliente.example/register', false);
        $this->get('http://alfa.cliente.example/onboarding/conta')->assertNotFound();
        $this->post('http://alfa.cliente.example/register', $form)->assertNotFound();
        $this->post('http://alfa.cliente.example/onboarding/conta', $form)->assertNotFound();
        $this->assertDatabaseMissing('users', ['email' => 'novo@example.com']);

        $this->get('http://portal.parceiro.example/onboarding/conta')
            ->assertOk()
            ->assertSee('começar a usar o Marca Parceira')
            ->assertDontSee('FA labs')
            ->assertDontSee('ZapLeads');
        $this->post('http://portal.parceiro.example/register', $form)->assertRedirect();

        // The empresa created there gets a catalog address and belongs to the brand.
        $page = $this->get('http://portal.parceiro.example/onboarding/empresa')->assertOk();
        $this->livewireUpdate('portal.parceiro.example', $page, 'empresa-step', 'salvar', [
            'nome' => 'Padaria Nova', 'whatsapp' => '47999990000',
        ])->assertOk();

        $empresa = Empresa::where('nome', 'Padaria Nova')->firstOrFail();
        $this->assertStringStartsWith('padaria-nova-', $empresa->slug);
        $this->assertSame($brand->id, (int) $empresa->brand_id);
    }

    public function test_forbidden_page_offers_a_way_out(): void
    {
        config(['domains.enabled' => true]);
        [, $alfa] = $this->tenant('Alfa');
        [$stranger] = $this->tenant('Beta');
        $this->domain('alfa.cliente.example', $this->brand('marca', 'Marca X'), $alfa);

        $this->actingAs($stranger)->get('http://alfa.cliente.example/')
            ->assertForbidden()
            ->assertSee('Marca X')
            ->assertSee('action="http://alfa.cliente.example/logout"', false);
    }

    public function test_tls_error_shows_on_its_domain_not_on_the_registration_field(): void
    {
        $master = User::factory()->create();
        $master->forceFill(['is_master_admin' => true])->save();
        $domain = Domain::create(['hostname' => 'a.example.com', 'brand_id' => $this->brand('marca')->id, 'verification_token' => 't']);

        Livewire::actingAs($master)->test(DomainsManager::class)
            ->call('provisionTls', $domain->id)
            ->assertHasErrors("domain.{$domain->id}")
            ->assertHasNoErrors('domainHostname')
            ->assertSee('precisa estar com DNS verificado');
    }

    public function test_database_seeder_creates_a_usable_demo(): void
    {
        $this->seed();
        $this->seed();

        $admin = User::where('email', 'admin@catalogo.test')->firstOrFail();
        $this->actingAs($admin)->get('/')->assertOk();
        $this->get('/loja/loja-demo')->assertOk();
        $this->assertDatabaseCount('produtos', 4);
        $this->assertDatabaseCount('leads', 4);
    }

    private function livewireUpdate(string $host, TestResponse $page, string $component, string $method, array $updates, array $params = []): TestResponse
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', $page->getContent(), $matches);
        $snapshot = collect($matches[1])
            ->map(fn (string $raw) => html_entity_decode($raw, ENT_QUOTES))
            ->first(fn (string $json) => str_contains(json_decode($json, true)['memo']['name'], $component));
        $this->assertNotNull($snapshot, "{$component} not on the page");

        // In production each request starts clean; here the previous one's "middleware already ran" survives.
        app('livewire')->flushState();

        return $this->withHeaders(['X-Livewire' => 'true'])->postJson(
            "http://{$host}".app(HandleRequests::class)->getUpdateUri(),
            ['components' => [[
                'snapshot' => $snapshot,
                'updates' => (object) $updates,
                'calls' => [['method' => $method, 'params' => $params, 'path' => '']],
            ]]],
        );
    }

    private function probe(?CarbonInterface $expiry): CertificateProbe
    {
        return new class($expiry) implements CertificateProbe {
            public function __construct(private ?CarbonInterface $expiry) {}
            public function validCertificateExpiry(string $hostname): ?CarbonInterface { return $this->expiry; }
        };
    }

    private function brand(string $slug, string $nome = 'Marca'): Brand
    {
        return Brand::create(['slug' => $slug, 'nome' => $nome]);
    }

    /** @return array{User, Empresa} */
    private function tenant(string $nome, array $attributes = []): array
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);

        return [$user, Empresa::create(['user_id' => $user->id, 'nome' => $nome, 'ativo' => true, ...$attributes])];
    }

    private function domain(string $host, Brand $brand, ?Empresa $empresa): Domain
    {
        return Domain::create([
            'hostname' => $host,
            'tipo' => $empresa ? Domain::TYPE_TENANT_CUSTOM : Domain::TYPE_PARTNER,
            'brand_id' => $brand->id,
            'empresa_id' => $empresa?->id,
            'status' => Domain::STATUS_ACTIVE,
            'verification_token' => bin2hex(random_bytes(32)),
            'dns_verified_at' => now(),
            'tls_status' => Domain::TLS_ACTIVE,
        ]);
    }
}
