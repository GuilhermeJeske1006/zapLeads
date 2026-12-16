<?php

namespace Tests\Feature;

use Anthropic\Client as AnthropicClient;
use App\Livewire\Admin\CreateTenantWizard;
use App\Livewire\Platform\IntegrationsManager;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\User;
use App\Services\AIService;
use App\Services\Anthropic\AnthropicKeyResolver;
use App\Services\Autopilot\AutopilotService;
use App\Services\Costs\UsageMeter;
use App\Services\Scoring\LeadScoringService;
use App\Services\Tenancy\TenantContext;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class EmpresaAnthropicKeyTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->sent = [];
    }

    public function test_company_key_is_encrypted_hidden_normalized_and_masked(): void
    {
        $owner = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = Empresa::create([
            'user_id' => $owner->id,
            'nome' => 'Clínica Alpha',
            'anthropic_api_key' => '  sk-ant-api03-secret-company-alpha-9876  ',
        ]);

        $rawColumn = DB::table('empresas')->where('id', $empresa->id)->value('anthropic_api_key');
        $this->assertNotNull($rawColumn);
        $this->assertNotSame('sk-ant-api03-secret-company-alpha-9876', $rawColumn);
        $this->assertStringNotContainsString('secret-company-alpha', (string) $rawColumn);

        $empresa->refresh();
        $this->assertSame('sk-ant-api03-secret-company-alpha-9876', $empresa->anthropic_api_key);
        $this->assertTrue($empresa->hasCustomAnthropicApiKey());
        $this->assertSame('sk-ant-api••••9876', $empresa->maskedAnthropicApiKey());

        // Hidden from array/JSON serialization so prompts, API responses, or logs never leak it.
        $this->assertArrayNotHasKey('anthropic_api_key', $empresa->toArray());
        $this->assertStringNotContainsString('secret-company-alpha', $empresa->toJson());

        // Whitespace-only values normalize to SQL NULL so platform fallback applies cleanly.
        $empresa->update(['anthropic_api_key' => '   ']);
        $this->assertNull(DB::table('empresas')->where('id', $empresa->id)->value('anthropic_api_key'));
        $this->assertFalse($empresa->fresh()->hasCustomAnthropicApiKey());
        $this->assertNull($empresa->fresh()->maskedAnthropicApiKey());
    }

    public function test_each_company_uses_its_own_key_and_platform_key_is_used_only_as_fallback(): void
    {
        config(['services.anthropic.key' => 'sk-ant-platform-fallback-0000']);

        $empresaA = Empresa::create([
            'user_id' => User::factory()->create()->id,
            'nome' => 'Empresa A',
            'anthropic_api_key' => 'sk-ant-company-a-1111',
        ]);
        $empresaB = Empresa::create([
            'user_id' => User::factory()->create()->id,
            'nome' => 'Empresa B',
            'anthropic_api_key' => 'sk-ant-company-b-2222',
        ]);
        $empresaC = Empresa::create([
            'user_id' => User::factory()->create()->id,
            'nome' => 'Empresa C (Fallback)',
            'anthropic_api_key' => null,
        ]);

        $this->fakeClaude([
            $this->answer('Resposta A'),
            $this->answer('Resposta B'),
            $this->answer('Resposta C'),
        ]);

        // Reuse the exact same AIService instance across all three companies to verify zero key pinning/leakage.
        $ai = app(AIService::class);
        $meter = app(UsageMeter::class);

        $respA = $meter->within(['empresa_id' => $empresaA->id, 'origem' => 'conversa'], fn () => $ai->text('fast', 'sys', 'hi'));
        $respB = $meter->within(['empresa_id' => $empresaB->id, 'origem' => 'conversa'], fn () => $ai->text('fast', 'sys', 'hi'));
        $respC = $meter->within(['empresa_id' => $empresaC->id, 'origem' => 'conversa'], fn () => $ai->text('fast', 'sys', 'hi'));

        $this->assertSame(['Resposta A', 'Resposta B', 'Resposta C'], [$respA, $respB, $respC]);
        $this->assertCount(3, $this->sent);
        $this->assertSame('sk-ant-company-a-1111', $this->sent[0]['request']->getHeaderLine('X-Api-Key'));
        $this->assertSame('sk-ant-company-b-2222', $this->sent[1]['request']->getHeaderLine('X-Api-Key'));
        $this->assertSame('sk-ant-platform-fallback-0000', $this->sent[2]['request']->getHeaderLine('X-Api-Key'));
    }

    public function test_company_key_works_without_platform_fallback_and_missing_both_skips_call(): void
    {
        config(['services.anthropic.key' => null]);

        $withKey = Empresa::create([
            'user_id' => User::factory()->create()->id,
            'nome' => 'Com Chave Própria',
            'anthropic_api_key' => 'sk-ant-only-tenant-3333',
        ]);
        $withoutKey = Empresa::create([
            'user_id' => User::factory()->create()->id,
            'nome' => 'Sem Chave',
            'anthropic_api_key' => null,
        ]);

        $this->fakeClaude([$this->answer('Funciona sem fallback')], defaultClientApiKey: '');

        $ai = app(AIService::class);
        $meter = app(UsageMeter::class);

        $ok = $meter->within(['empresa_id' => $withKey->id], fn () => $ai->text('fast', 'sys', 'hi'));
        $missing = $meter->within(['empresa_id' => $withoutKey->id], fn () => $ai->text('fast', 'sys', 'hi'));

        $this->assertSame('Funciona sem fallback', $ok);
        $this->assertSame('', $missing);
        $this->assertCount(1, $this->sent);
        $this->assertSame('sk-ant-only-tenant-3333', $this->sent[0]['request']->getHeaderLine('X-Api-Key'));

        // Also verify production-style non-shared container binding skips safely when neither key is set.
        $this->app->forgetInstance(AnthropicClient::class);
        $missingUnbound = $meter->within(['empresa_id' => $withoutKey->id], fn () => $ai->text('fast', 'sys', 'hi'));
        $this->assertSame('', $missingUnbound);
    }

    public function test_tenant_context_resolves_company_key_while_platform_scoped_meter_uses_fallback(): void
    {
        config(['services.anthropic.key' => 'sk-ant-platform-fallback-9999']);

        $empresa = Empresa::create([
            'user_id' => User::factory()->create()->id,
            'nome' => 'Tenant Ativo',
            'anthropic_api_key' => 'sk-ant-tenant-ctx-4444',
        ]);

        $this->fakeClaude([
            $this->answer('Do tenant'),
            $this->answer('Da plataforma'),
        ]);

        $ai = app(AIService::class);
        $tenants = app(TenantContext::class);
        $meter = app(UsageMeter::class);

        $tenants->runAs($empresa, function () use ($ai, $meter): void {
            // Direct tenant call without UsageMeter scope picks up TenantContext's company key.
            $this->assertSame('Do tenant', $ai->text('fast', 'sys', 'hi'));

            // Platform-only call (UsageMeter::within without empresa_id, e.g. AI tenant briefing)
            // must NEVER charge an unrelated tenant's key: it falls back to the platform key.
            $platform = $meter->within(['origem' => 'setup_ia'], fn () => $ai->text('fast', 'sys', 'briefing'));
            $this->assertSame('Da plataforma', $platform);
        });

        $this->assertSame('sk-ant-tenant-ctx-4444', $this->sent[0]['request']->getHeaderLine('X-Api-Key'));
        $this->assertSame('sk-ant-platform-fallback-9999', $this->sent[1]['request']->getHeaderLine('X-Api-Key'));
    }

    public function test_conversation_reply_lead_scoring_and_autopilot_blockers_respect_per_company_key(): void
    {
        config(['services.anthropic.key' => null, 'places.provider' => 'google']);

        $owner = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = Empresa::create([
            'user_id' => $owner->id,
            'nome' => 'Loja Delta',
            'descricao_empresa' => 'Software para clínicas',
            'tipo_cliente_alvo' => 'Clínicas',
            'endereco' => 'Rua A, 10',
            'cidade' => 'Blumenau',
            'anthropic_api_key' => 'sk-ant-delta-5555',
        ]);
        $empresaSemChave = Empresa::create([
            'user_id' => User::factory()->create(['onboarding_completed_at' => now()])->id,
            'nome' => 'Loja Sem Chave',
            'descricao_empresa' => 'Consultoria',
            'tipo_cliente_alvo' => 'Lojas',
            'endereco' => 'Rua B, 20',
            'cidade' => 'Blumenau',
        ]);

        // Autopilot blocker 'ia' checks company key + fallback.
        $autopilot = app(AutopilotService::class);
        $this->assertNotContains('ia', $autopilot->blockers($empresa));
        $this->assertContains('ia', $autopilot->blockers($empresaSemChave));

        // When platform fallback IS configured, company without its own key is no longer blocked by 'ia'.
        config(['services.anthropic.key' => 'sk-ant-fallback-autopilot']);
        $this->assertNotContains('ia', $autopilot->blockers($empresaSemChave));

        // Reset fallback to null and verify real AIService::gerarMensagem and LeadScoringService::evaluate use company key.
        config(['services.anthropic.key' => null]);
        $lead = Lead::create([
            'empresa_id' => $empresa->id,
            'nome' => 'Clínica Sorriso',
            'telefone' => '+5547999991111',
            'source' => 'internet',
        ]);
        $conversation = Conversation::create([
            'empresa_id' => $empresa->id,
            'lead_id' => $lead->id,
            'telefone' => '+5547999991111',
            'status' => 'active',
        ]);
        Message::create([
            'conversation_id' => $conversation->id,
            'sender' => 'lead',
            'message' => 'Olá, vocês atendem clínicas?',
            'status' => 'received',
        ]);

        $this->fakeClaude([
            $this->answer('Olá! Sim, atendemos clínicas.'),
            $this->answer([
                'leads' => [[
                    'id' => $lead->id,
                    'fit' => 88,
                    'motivo' => 'Clínica no perfil ideal.',
                    'dor' => 25,
                    'dor_provavel' => null,
                    'gancho' => null,
                ]],
            ]),
        ], defaultClientApiKey: '');

        $reply = app(AIService::class)->gerarMensagem($conversation);
        $this->assertSame('Olá! Sim, atendemos clínicas.', $reply);

        app(LeadScoringService::class)->evaluate($empresa, [$lead]);
        $this->assertSame(88, $lead->fresh()->ai_insights['match_score'] ?? null);

        $this->assertCount(2, $this->sent);
        $this->assertSame('sk-ant-delta-5555', $this->sent[0]['request']->getHeaderLine('X-Api-Key'));
        $this->assertSame('sk-ant-delta-5555', $this->sent[1]['request']->getHeaderLine('X-Api-Key'));
    }

    public function test_company_settings_page_saves_preserves_and_clears_anthropic_api_key(): void
    {
        config(['services.anthropic.key' => 'sk-ant-platform-fallback']);

        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = Empresa::create([
            'user_id' => $user->id,
            'nome' => 'Agenda Fácil',
            'slug' => 'agenda-facil',
            'whatsapp' => '+55 47 99999-8888',
            'endereco' => 'Rua XV, 100',
            'cidade' => 'Blumenau',
        ]);

        // Initial page shows fallback status.
        $this->actingAs($user)->get(route('empresa.edit'))
            ->assertOk()
            ->assertSee('name="anthropic_api_key"', false)
            ->assertSee(__('messages.anthropic_key_status_fallback'));

        // Save custom key.
        $this->put(route('empresa.update'), [
            'nome' => 'Agenda Fácil',
            'whatsapp' => '+55 47 99999-8888',
            'endereco' => 'Rua XV, 100',
            'cidade' => 'Blumenau',
            'anthropic_api_key' => 'sk-ant-api03-tenant-own-key-7777',
        ])->assertRedirect(route('empresa.edit'))->assertSessionHasNoErrors();

        $empresa->refresh();
        $this->assertSame('sk-ant-api03-tenant-own-key-7777', $empresa->anthropic_api_key);
        $this->assertSame('sk-ant-api03-tenant-own-key-7777', app(AnthropicKeyResolver::class)->forEmpresa($empresa));

        // Page shows masked key and NEVER renders the plaintext secret.
        $this->get(route('empresa.edit'))
            ->assertOk()
            ->assertSee('sk-ant-api••••7777')
            ->assertDontSee('sk-ant-api03-tenant-own-key-7777');

        // Updating another field with blank key input preserves existing key.
        $this->put(route('empresa.update'), [
            'nome' => 'Agenda Fácil Pro',
            'whatsapp' => '+55 47 99999-8888',
            'endereco' => 'Rua XV, 100',
            'cidade' => 'Blumenau',
            'anthropic_api_key' => '',
        ])->assertRedirect(route('empresa.edit'))->assertSessionHasNoErrors();

        $empresa->refresh();
        $this->assertSame('Agenda Fácil Pro', $empresa->nome);
        $this->assertSame('sk-ant-api03-tenant-own-key-7777', $empresa->anthropic_api_key);

        // Clearing reverts back to platform fallback.
        $this->put(route('empresa.update'), [
            'nome' => 'Agenda Fácil Pro',
            'whatsapp' => '+55 47 99999-8888',
            'endereco' => 'Rua XV, 100',
            'cidade' => 'Blumenau',
            'clear_anthropic_api_key' => '1',
        ])->assertRedirect(route('empresa.edit'))->assertSessionHasNoErrors();

        $empresa->refresh();
        $this->assertNull($empresa->anthropic_api_key);
        $this->assertSame('sk-ant-platform-fallback', app(AnthropicKeyResolver::class)->forEmpresa($empresa));
    }

    public function test_superadmin_can_manage_company_anthropic_key_in_studio_wizard_and_operations(): void
    {
        config(['services.anthropic.key' => 'sk-ant-platform-fallback']);

        $superadmin = User::factory()->create([
            'is_master_admin' => true,
            'onboarding_completed_at' => now(),
        ]);
        $empresa = Empresa::create([
            'user_id' => User::factory()->create(['onboarding_completed_at' => now()])->id,
            'nome' => 'Empresa Studio',
        ]);

        $this->actingAs($superadmin);

        // Superadmin sets key via IntegrationsManager in Tenant Studio.
        Livewire::test(IntegrationsManager::class, ['empresa' => $empresa])
            ->set('anthropicApiKey', 'sk-ant-studio-company-8888')
            ->call('saveAnthropicApiKey')
            ->assertHasNoErrors()
            ->assertSet('anthropicApiKey', '')
            ->assertSee('sk-ant-stu••••8888')
            ->assertDontSee('sk-ant-studio-company-8888');

        $this->assertSame('sk-ant-studio-company-8888', $empresa->fresh()->anthropic_api_key);

        $audit = AuditLog::where('action', 'superadmin.tenant_anthropic_key_updated')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame(['has_custom_key' => true], $audit->context);
        $this->assertStringNotContainsString('sk-ant-studio-company-8888', json_encode($audit->toArray()));

        // Operations dashboard shows badge for custom key vs fallback.
        $fallbackEmpresa = Empresa::create([
            'user_id' => User::factory()->create(['onboarding_completed_at' => now()])->id,
            'nome' => 'Empresa Fallback',
        ]);
        $this->get(route('admin.operations.index'))
            ->assertOk()
            ->assertSee('Anthropic própria')
            ->assertSee('Anthropic fallback');

        // Superadmin clears key back to fallback.
        Livewire::test(IntegrationsManager::class, ['empresa' => $empresa->fresh()])
            ->call('clearAnthropicApiKey')
            ->assertHasNoErrors()
            ->assertSee('Usando fallback da plataforma');

        $this->assertNull($empresa->fresh()->anthropic_api_key);

        // Superadmin sets key during tenant creation in CreateTenantWizard.
        Livewire::test(CreateTenantWizard::class)
            ->set('empresaNome', 'Nova Tenant Com Chave')
            ->set('ownerMode', 'new')
            ->set('ownerName', 'Maria Dona')
            ->set('ownerEmail', 'maria.chave@example.com')
            ->set('ownerPassword', 'SenhaForte123!')
            ->set('anthropicApiKey', 'sk-ant-wizard-tenant-6666')
            ->call('createTenant')
            ->assertHasNoErrors()
            ->assertSet('anthropicApiKey', '');

        $created = Empresa::where('nome', 'Nova Tenant Com Chave')->firstOrFail();
        $this->assertSame('sk-ant-wizard-tenant-6666', $created->anthropic_api_key);
        $this->assertSame('sk-ant-wizard-tenant-6666', app(AnthropicKeyResolver::class)->forEmpresa($created));
        $this->assertSame('sk-ant-platform-fallback', app(AnthropicKeyResolver::class)->forEmpresa($fallbackEmpresa));
    }

    public function test_invalid_or_autofilled_passwords_are_rejected_as_anthropic_api_keys(): void
    {
        $owner = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = Empresa::create([
            'user_id' => $owner->id,
            'nome' => 'Empresa Protegida',
            'whatsapp' => '47999990000',
            'endereco' => 'Rua A, 1',
            'cidade' => 'Blumenau',
        ]);
        $admin = User::factory()->create(['onboarding_completed_at' => now()]);
        $admin->forceFill(['is_master_admin' => true])->save();

        // Company settings rejects non-sk-ant- values (e.g., browser password autofill).
        $this->actingAs($owner)
            ->put(route('empresa.update'), [
                'nome' => 'Empresa Protegida',
                'whatsapp' => '47999990000',
                'endereco' => 'Rua A, 1',
                'cidade' => 'Blumenau',
                'anthropic_api_key' => 'g1h2j34g',
            ])
            ->assertSessionHasErrors('anthropic_api_key');
        $this->assertNull($empresa->fresh()->anthropic_api_key);

        // Superadmin studio rejects non-sk-ant- values.
        $this->actingAs($admin);
        Livewire::test(IntegrationsManager::class, ['empresa' => $empresa])
            ->set('anthropicApiKey', 'g1h2j34g')
            ->call('saveAnthropicApiKey')
            ->assertHasErrors(['anthropicApiKey']);
        $this->assertNull($empresa->fresh()->anthropic_api_key);

        // CreateTenantWizard rejects non-sk-ant- values.
        Livewire::test(CreateTenantWizard::class)
            ->set('empresaNome', 'Tenant Rejeitada')
            ->set('ownerMode', 'new')
            ->set('ownerName', 'João')
            ->set('ownerEmail', 'joao.rejeitada@example.com')
            ->set('ownerPassword', 'SenhaForte123!')
            ->set('anthropicApiKey', 'g1h2j34g')
            ->call('createTenant')
            ->assertHasErrors(['anthropicApiKey']);
        $this->assertDatabaseMissing('empresas', ['nome' => 'Tenant Rejeitada']);
    }

    /** @param array<int, Response> $responses */
    private function fakeClaude(array $responses, string $defaultClientApiKey = 'test-key'): void
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));

        $this->app->instance(AnthropicClient::class, new AnthropicClient(
            apiKey: $defaultClientApiKey,
            requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0],
        ));
    }

    private function answer(array|string $content): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_' . uniqid(),
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-haiku-4-5-20251001',
            'content' => [['type' => 'text', 'text' => is_array($content) ? json_encode($content) : $content]],
            'stop_reason' => 'end_turn',
            'stop_sequence' => null,
            'usage' => ['input_tokens' => 50, 'output_tokens' => 25],
        ]));
    }
}
