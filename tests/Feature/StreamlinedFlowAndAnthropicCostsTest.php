<?php

namespace Tests\Feature;

use Anthropic\Client as AnthropicClient;
use App\Livewire\Admin\CreateTenantWizard;
use App\Livewire\Platform\AgentsManager;
use App\Livewire\Platform\DomainsManager;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\Brand;
use App\Models\Conversation;
use App\Models\Domain;
use App\Models\Empresa;
use App\Models\TenantQuota;
use App\Models\Tool;
use App\Models\UsageRecord;
use App\Models\User;
use App\Services\Agents\AgentEngine;
use App\Services\Agents\AgentService;
use App\Services\Costs\UsageMeter;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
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

    public function test_agent_run_records_real_anthropic_cost_and_enforces_monthly_cost_quota(): void
    {
        config(['agents.engine_enabled' => true]);

        $empresa = $this->createEmpresa('Clínica Custo', ['agent_engine_ativo' => true]);
        $agent = app(AgentService::class)->create($empresa, 'Atendente', [
            'instrucoes' => 'Responda de forma objetiva.',
            'tier' => 'fast',
        ]);
        app(AgentService::class)->publish($agent);

        $quota = TenantQuota::create([
            'empresa_id' => $empresa->id,
            'monthly_cost_usd_limit' => 1.00,
        ]);

        $this->fakeClaude([
            ['mensagem' => 'Primeira resposta do agente.', 'precisa_humano' => false],
        ], inputTokens: 1000, outputTokens: 200);

        $conversation = Conversation::create([
            'empresa_id' => $empresa->id,
            'telefone' => '+5547991110001',
            'status' => 'active',
        ]);
        $conversation->messages()->create([
            'sender' => 'lead',
            'message' => 'Olá',
            'type' => 'text',
            'status' => 'delivered',
        ]);

        $first = app(AgentEngine::class)->reply($conversation, 'Olá');
        $this->assertSame('agent', $first['engine']);

        $run = AgentRun::where('empresa_id', $empresa->id)->sole();
        // Haiku: 1000 * $1/1M + 200 * $5/1M = $0.0020
        $this->assertEqualsWithDelta(0.002, (float) $run->custo_usd, 1e-6);

        $record = UsageRecord::where('empresa_id', $empresa->id)->where('metric', UsageRecord::METRIC_AGENT_RUN)->sole();
        $this->assertEqualsWithDelta(0.002, (float) $record->total_cost_usd, 1e-6);

        // Lowering the cap below settled spending blocks the next reply.
        $quota->update(['monthly_cost_usd_limit' => 0.0005]);
        $second = app(AgentEngine::class)->reply($conversation, 'Ainda tem vaga?');
        $this->assertSame('blocked', $second['engine']);
        $this->assertTrue($second['handoff']);
        $this->assertDatabaseCount('agent_runs', 1);
        $this->assertDatabaseMissing('usage_records', ['metric' => UsageRecord::METRIC_LEGACY_REPLY]);
    }

    public function test_quick_mode_creates_company_in_one_click_and_normalizes_uppercase_owner_email(): void
    {
        $superadmin = $this->createSuperadmin();

        Livewire::actingAs($superadmin)
            ->test(CreateTenantWizard::class)
            ->assertSet('quickMode', true)
            ->call('selectTemplate', 'atendimento')
            ->set('empresaNome', 'Ótica Visão Rápida')
            ->set('ownerName', 'Pedro Lima')
            ->set('ownerEmail', '  PEDRO@OTICA.EXAMPLE  ')
            ->set('ownerPassword', 'SenhaSegura99')
            ->call('createTenant')
            ->assertHasNoErrors()
            ->assertSee('Projeto criado em rascunho');

        $this->assertDatabaseHas('users', ['email' => 'pedro@otica.example']);
        $this->assertDatabaseHas('empresas', ['nome' => 'Ótica Visão Rápida', 'bot_ativo' => false, 'agent_engine_ativo' => false]);
    }

    public function test_agents_manager_supports_one_click_create_publish_rename_and_auto_syncs_tools(): void
    {
        $superadmin = $this->createSuperadmin();
        $empresa = $this->createEmpresa('Empresa Agente Fácil');

        $tool = Tool::create([
            'empresa_id' => $empresa->id,
            'name' => 'buscar_contatos',
            'description' => 'Busca contatos do CRM',
            'handler_type' => Tool::HANDLER_INTERNAL,
            'operation' => ['action' => 'search_contacts'],
            'input_schema' => ['type' => 'object', 'properties' => [], 'additionalProperties' => false],
            'risk' => Tool::RISK_READ_ONLY,
            'timeout_seconds' => 10,
            'ativo' => true,
        ]);

        Livewire::actingAs($superadmin)
            ->test(AgentsManager::class, ['empresa' => $empresa])
            ->call('applyCreatePreset', 'vendas')
            ->call('createAndPublishAgent')
            ->assertHasNoErrors()
            ->assertSee('criado e publicado!');

        $agent = Agent::where('empresa_id', $empresa->id)->sole();
        $this->assertSame('Consultor Comercial', $agent->nome);
        $this->assertNotNull($agent->published_version_id);

        // Rename + select tool + 1-click saveAndPublish auto-syncs agent_tools and bumps max_tool_calls.
        Livewire::actingAs($superadmin)
            ->test(AgentsManager::class, ['empresa' => $empresa])
            ->set('agentNome', 'Consultor Comercial VIP')
            ->set('ferramentas', ['buscar_contatos'])
            ->set('maxToolCalls', 0)
            ->call('saveAndPublish')
            ->assertHasNoErrors()
            ->assertSee('Alterações salvas e versão v2 publicada!');

        $agent->refresh();
        $this->assertSame('Consultor Comercial VIP', $agent->nome);
        $this->assertSame(2, $agent->publishedVersion()?->config['limites']['max_tool_calls']);
        $this->assertTrue(
            DB::table('agent_tools')
                ->where('agent_id', $agent->id)
                ->where('tool_id', $tool->id)
                ->where('empresa_id', $empresa->id)
                ->where('ativo', true)
                ->exists()
        );
    }

    public function test_domains_manager_shows_both_txt_and_cname_instructions_for_custom_domain(): void
    {
        $superadmin = $this->createSuperadmin();
        $brand = Brand::create([
            'slug' => 'marca-cname',
            'nome' => 'Marca CNAME',
            'cor_primaria' => '#2563eb',
            'tema' => 'dark',
        ]);

        Livewire::actingAs($superadmin)
            ->test(DomainsManager::class)
            ->set('domainBrandId', $brand->id)
            ->set('domainHostname', 'app.clientecname.example')
            ->set('domainTipo', Domain::TYPE_TENANT_CUSTOM)
            ->call('registerDomain')
            ->assertHasNoErrors()
            ->assertSee('TXT')
            ->assertSee('CNAME')
            ->assertSee((string) config('domains.cname_target'));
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

    /** @param list<array<string, mixed>|string> $payloads */
    private function fakeClaude(array $payloads, int $inputTokens = 120, int $outputTokens = 45): void
    {
        $responses = array_map(
            fn ($payload) => new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'msg_' . uniqid(),
                'type' => 'message',
                'role' => 'assistant',
                'model' => 'claude-haiku-4-5-20251001',
                'content' => [[
                    'type' => 'text',
                    'text' => is_array($payload) ? json_encode($payload, JSON_UNESCAPED_UNICODE) : $payload,
                ]],
                'stop_reason' => 'end_turn',
                'stop_sequence' => null,
                'usage' => ['input_tokens' => $inputTokens, 'output_tokens' => $outputTokens],
            ])),
            $payloads,
        );

        $stack = HandlerStack::create(new MockHandler($responses));
        $this->app->instance(AnthropicClient::class, new AnthropicClient(
            apiKey: 'fake-key',
            requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0],
        ));
    }
}
