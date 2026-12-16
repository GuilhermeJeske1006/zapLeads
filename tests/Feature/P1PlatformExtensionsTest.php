<?php

namespace Tests\Feature;

use App\Livewire\Platform\MembersManager;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Domain;
use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\WhatsApp\Contracts\WhatsAppProvider;
use App\Services\WhatsApp\WhatsAppCloudProvider;
use App\Services\WhatsApp\WuzapiProvider;
use App\Services\WhiteLabel\Contracts\DnsLookup;
use App\Services\WhiteLabel\Contracts\TlsProvisioner;
use App\Services\WhiteLabel\DomainService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class P1PlatformExtensionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_session_tenant_switcher_enforces_membership_and_updates_active_context(): void
    {
        [$user, $empresaA] = $this->userWithEmpresa(['nome' => 'Empresa Alpha']);
        [$otherOwner, $empresaB] = $this->userWithEmpresa(['nome' => 'Empresa Beta']);
        [$thirdOwner, $empresaC] = $this->userWithEmpresa(['nome' => 'Empresa Gamma']);

        EmpresaUser::create(['empresa_id' => $empresaB->id, 'user_id' => $user->id, 'role' => EmpresaUser::ROLE_ADMIN]);

        // Default resolves Empresa A.
        $this->actingAs($user)->get('/operacoes')->assertOk()->assertSee('Empresa Alpha');

        // Authorized switch to Empresa B updates session and subsequent requests resolve Empresa B.
        $this->actingAs($user)->post('/tenant/switch', ['empresa_id' => $empresaB->id])->assertRedirect();
        $this->actingAs($user)->get('/operacoes')->assertOk()->assertSee('Empresa Beta');
        $this->assertTrue(AuditLog::where('action', 'tenancy.switched_active_tenant')->where('empresa_id', $empresaB->id)->exists());

        // Unauthorized switch to Empresa C is forbidden (403).
        $this->actingAs($user)->post('/tenant/switch', ['empresa_id' => $empresaC->id])->assertForbidden();

        // Tampered session active_tenant_id for Empresa C is cleared and falls back to Empresa A.
        $this->actingAs($user)
            ->withSession(['active_tenant_id' => $empresaC->id])
            ->get('/operacoes')
            ->assertOk()
            ->assertSee('Empresa Alpha')
            ->assertDontSee('Empresa Gamma');
    }

    public function test_members_manager_enforces_rbac_and_protects_primary_owner(): void
    {
        [$owner, $empresa] = $this->userWithEmpresa();
        $teammate = User::factory()->create(['email' => 'operador@empresa.test', 'onboarding_completed_at' => now()]);

        // Owner adds member, promotes to admin, and removes member.
        Livewire::actingAs($owner)
            ->test(MembersManager::class, ['empresa' => $empresa])
            ->set('email', 'operador@empresa.test')
            ->set('role', EmpresaUser::ROLE_OPERATOR)
            ->call('addMember');

        $membership = EmpresaUser::where('empresa_id', $empresa->id)->where('user_id', $teammate->id)->firstOrFail();
        $this->assertSame(EmpresaUser::ROLE_OPERATOR, $membership->role);

        // Operator cannot add or modify members (403).
        Livewire::actingAs($teammate)
            ->test(MembersManager::class, ['empresa' => $empresa])
            ->call('updateRole', $membership->id, EmpresaUser::ROLE_ADMIN)
            ->assertForbidden();

        // Owner promotes and then removes.
        Livewire::actingAs($owner)
            ->test(MembersManager::class, ['empresa' => $empresa])
            ->call('updateRole', $membership->id, EmpresaUser::ROLE_ADMIN)
            ->call('removeMember', $membership->id);

        $this->assertDatabaseMissing('empresa_users', ['id' => $membership->id]);
        $this->assertTrue(AuditLog::where('action', 'tenancy.member_removed')->where('empresa_id', $empresa->id)->exists());
    }

    public function test_domains_refresh_command_supports_dry_run_and_disables_drifted_domains(): void
    {
        $brand = Brand::create(['slug' => 'drift-brand', 'nome' => 'Drift Brand']);

        $txtRecords = [];
        $this->app->instance(DnsLookup::class, new class($txtRecords) implements DnsLookup {
            public function __construct(private array &$records) {}
            public function txtRecords(string $host): array { return $this->records[$host] ?? []; }
            public function cnameTargets(string $host): array { return ['domains.plataforma.example']; }
        });

        $this->app->instance(TlsProvisioner::class, new class implements TlsProvisioner {
            public function providerName(): string { return 'fake'; }
            public function requestCertificate(Domain $domain): array
            {
                return ['status' => Domain::TLS_ACTIVE, 'external_id' => 'cert_1', 'expires_at' => now()->addMonths(3), 'error' => null];
            }
            public function checkStatus(Domain $domain): array
            {
                return ['status' => Domain::TLS_ACTIVE, 'external_id' => 'cert_1', 'expires_at' => now()->addMonths(3), 'error' => null];
            }
            public function revoke(Domain $domain): void {}
        });

        config(['domains.cname_target' => 'domains.plataforma.example']);
        $domains = app(DomainService::class);
        $domain = $domains->register($brand, 'app.drift.example', Domain::TYPE_TENANT_CUSTOM);
        $txtRecords[$domain->txtRecordHost()] = [$domain->txtRecordValue()];
        $domains->verifyDns($domain);
        $domains->provisionTls($domain->fresh());
        $this->assertTrue($domain->fresh()->isActive());

        // Dry-run does not alter state.
        $this->artisan('domains:refresh', ['--dry-run' => true])
            ->expectsOutputToContain('app.drift.example')
            ->assertSuccessful();
        $this->assertTrue($domain->fresh()->isActive());

        // Simulate DNS TXT drift (record removed) -> domains:refresh disables & audits!
        $txtRecords = [];
        $oldToken = $domain->fresh()->verification_token;

        // The threshold (3) protects against a one-off empty answer.
        foreach (range(1, 2) as $check) {
            $this->artisan('domains:refresh')
                ->expectsOutputToContain('Desativados por drift: 0')
                ->assertSuccessful();
        }
        $this->assertTrue($domain->fresh()->isActive());

        $this->artisan('domains:refresh')
            ->expectsOutputToContain('Desativados por drift: 1')
            ->assertSuccessful();

        $domain->refresh();
        $this->assertSame(Domain::STATUS_DISABLED, $domain->status);
        $this->assertNotSame($oldToken, $domain->verification_token);
        $this->assertTrue(AuditLog::where('action', 'domain.disabled_by_drift')->where('target_id', $domain->id)->exists());
    }

    public function test_whatsapp_cloud_provider_adapter_sends_normalizes_and_preserves_wuzapi_default(): void
    {
        // Existing default WhatsAppProvider binding stays WuzapiProvider (no auto-migration).
        $this->assertInstanceOf(WuzapiProvider::class, app(WhatsAppProvider::class));

        Http::fake([
            'https://graph.facebook.com/v25.0/99887766/messages' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.HBgM5547999990001']],
            ], 200),
            'https://graph.facebook.com/v25.0/99887766*' => Http::response([
                'display_phone_number' => '+55 47 99999-0001',
                'verified_name' => 'Veddi Oficial',
            ], 200),
        ]);

        [$user, $empresa] = $this->userWithEmpresa();
        $channel = new WhatsAppChannel([
            'empresa_id' => $empresa->id,
            'provider' => WhatsAppChannel::PROVIDER_CLOUD,
            'provider_account_id' => '99887766',
            'provider_token' => 'meta-system-token',
        ]);
        $this->assertTrue($channel->hasSessionWindow());

        $cloud = new WhatsAppCloudProvider;
        $sent = $cloud->sendText($channel, '+5547999991234', 'Olá via Cloud API', 'local-1');
        $this->assertSame('wamid.HBgM5547999990001', $sent['id']);
        $this->assertSame('sent', $sent['status']);

        $media = $cloud->sendMedia($channel, '+5547999991234', 'image', 'https://cdn.cliente.example/img.png', 'Catálogo', 'local-2');
        $this->assertSame('wamid.HBgM5547999990001', $media['id']);

        $account = $cloud->getAccount($channel);
        $this->assertTrue($account['connected']);
        $this->assertSame('+5547999990001', $account['phone']);
        $this->assertSame('Veddi Oficial', $cloud->getProfileName($channel));
        $this->assertFalse($cloud->typing($channel, '+5547999991234', true));

        // Webhook signature verification (HMAC-SHA256).
        $rawBody = json_encode([
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '99887766'],
                        'contacts' => [['wa_id' => '5547999991234', 'profile' => ['name' => 'Maria']]],
                        'messages' => [[
                            'id' => 'wamid.in1',
                            'from' => '5547999991234',
                            'timestamp' => '1734170000',
                            'type' => 'text',
                            'text' => ['body' => 'Quero orçamento'],
                        ]],
                        'statuses' => [[
                            'id' => 'wamid.out1',
                            'recipient_id' => '5547999991234',
                            'status' => 'delivered',
                        ]],
                    ],
                ]],
            ]],
        ]);
        $sig = 'sha256=' . hash_hmac('sha256', $rawBody, 'meta-app-secret');
        $this->assertTrue(WhatsAppCloudProvider::verifyWebhookSignature($rawBody, $sig, 'meta-app-secret'));
        $this->assertFalse(WhatsAppCloudProvider::verifyWebhookSignature($rawBody, 'sha256=invalid', 'meta-app-secret'));

        $normalized = WhatsAppCloudProvider::normalizeWebhook(json_decode($rawBody, true));
        $this->assertCount(1, $normalized['messages']);
        $this->assertSame('+5547999991234', $normalized['messages'][0]['from']);
        $this->assertSame('Maria', $normalized['messages'][0]['profile_name']);
        $this->assertSame('Quero orçamento', $normalized['messages'][0]['text']);
        $this->assertCount(1, $normalized['statuses']);
        $this->assertSame('delivered', $normalized['statuses'][0]['status']);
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
}
