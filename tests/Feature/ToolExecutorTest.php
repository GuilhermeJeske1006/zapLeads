<?php

namespace Tests\Feature;

use Anthropic\Client as AnthropicClient;
use App\Models\Agent;
use App\Models\ApprovalRequest;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\Tool;
use App\Models\ToolRun;
use App\Models\User;
use App\Services\Agents\AgentEngine;
use App\Services\Agents\AgentService;
use App\Services\Tools\ApprovalService;
use App\Services\Tools\IntegrationHub;
use App\Services\Tools\ToolExecutor;
use App\Support\Net\DnsResolver;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class ToolExecutorTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, list<string>> */
    private array $dnsMap = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->dnsMap = [
            'erp.cliente.example' => ['93.184.216.34'],
            'internal.attacker.example' => ['127.0.0.1'],
            'metadata.attacker.example' => ['169.254.169.254'],
        ];

        $map = &$this->dnsMap;
        $this->app->instance(DnsResolver::class, new class($map) extends DnsResolver {
            public function __construct(private array &$map) {}
            public function resolve(string $host): array
            {
                if (filter_var($host, FILTER_VALIDATE_IP)) {
                    return [$host];
                }

                return $this->map[strtolower($host)] ?? [];
            }
        });
    }

    public function test_connection_changes_invalidate_checks_and_discard_late_results(): void
    {
        [, $empresa] = $this->userWithEmpresa();
        $hub = app(IntegrationHub::class);
        $data = ['nome' => 'ERP', 'base_url' => 'https://erp.cliente.example',
            'auth_type' => 'bearer', 'credentials' => ['token' => 'first']];
        $connection = $hub->createIntegration($empresa, $data);
        Http::fake(['*' => Http::response(['ok' => true])]);
        foreach (['credentials' => ['token' => 'second'], 'health_path' => '/check',
            'base_url' => 'https://erp.cliente.example/v2', 'auth_header' => 'X-Test'] as $key => $value) {
            $this->assertTrue($hub->testConnection($connection)['ok']);
            $stale = clone $connection;
            unset($data['credentials']);
            $data[$key] = $value;
            $hub->updateIntegration($connection, $data);
            $this->assertFalse($connection->ativo);
            $this->assertNull($connection->last_tested_at);
            $this->assertFalse($hub->testConnection($stale)['ok']);
            $this->assertNull($connection->fresh()->last_test_ok);
        }
    }

    public function test_agent_queries_simulated_api_through_tool_executor_with_encrypted_credentials(): void
    {
        config(['agents.engine_enabled' => true]);
        Http::fake([
            'https://erp.cliente.example/products/stock*' => Http::response([
                'sku' => 'SKU-42',
                'available' => 17,
                'product' => ['stock' => 17, 'cost' => 12],
                'token' => 'leak-me-not-secret',
            ], 200),
        ]);

        [$user, $empresa] = $this->userWithEmpresa(['agent_engine_ativo' => true]);
        $hub = app(IntegrationHub::class);

        $integration = $hub->createIntegration($empresa, [
            'nome' => 'ERP Principal',
            'base_url' => 'https://erp.cliente.example',
            'auth_type' => Integration::AUTH_BEARER,
            'credentials' => ['token' => 'super-secret-erp-token'],
            'health_path' => '/products/stock',
        ]);

        // Credentials stay encrypted in DB and hidden from serialization.
        $this->assertArrayNotHasKey('credentials_encrypted', $integration->toArray());
        $this->assertStringNotContainsString('super-secret-erp-token', (string) $integration->getRawOriginal('credentials_encrypted'));

        // Connection test succeeds using encrypted credentials.
        $testResult = $hub->testConnection($integration);
        $this->assertTrue($testResult['ok']);
        $this->assertTrue($integration->fresh()->last_test_ok);

        $tool = $hub->registerTool($empresa, [
            'name' => 'consultar_estoque',
            'description' => 'Consulta estoque disponível por SKU.',
            'integration_id' => $integration->id,
            'handler_type' => Tool::HANDLER_HTTP,
            'operation' => ['method' => 'GET', 'path' => '/products/stock',
                'response_mapping' => ['available' => 'product.stock', 'token' => 'token', 'alias' => 'token']],
            'input_schema' => [
                'type' => 'object',
                'properties' => ['sku' => ['type' => 'string', 'minLength' => 2]],
                'required' => ['sku'],
                'additionalProperties' => false,
            ],
            'risk' => Tool::RISK_READ_ONLY,
            'timeout_seconds' => 15,
        ]);

        $agentService = app(AgentService::class);
        $agent = $agentService->create($empresa, 'Consultor Estoque', [
            'instrucoes' => 'Consulte o estoque quando o cliente informar um SKU.',
            'ferramentas' => ['consultar_estoque'],
            'limites' => ['max_steps' => 3, 'max_tool_calls' => 2, 'timeout_seconds' => 30],
        ]);
        $hub->attachToAgent($agent, $tool);
        $agentService->publish($agent);

        $this->fakeClaude([
            $this->answer([
                'mensagem' => '',
                'precisa_humano' => false,
                'tool_call' => ['name' => 'consultar_estoque', 'input_json' => json_encode(['sku' => 'SKU-42'])],
            ]),
            $this->answer([
                'mensagem' => 'Temos 17 unidades do SKU-42 disponíveis agora!',
                'precisa_humano' => false,
                'tool_call' => null,
            ]),
        ]);

        $conversation = Conversation::create(['empresa_id' => $empresa->id, 'telefone' => '+5547999991111', 'status' => 'active']);
        $conversation->messages()->create(['sender' => 'lead', 'message' => 'Tem SKU-42 em estoque?', 'type' => 'text', 'status' => 'delivered']);

        $reply = app(AgentEngine::class)->reply($conversation, 'Tem SKU-42 em estoque?');

        $this->assertSame('agent', $reply['engine']);
        $this->assertSame('Temos 17 unidades do SKU-42 disponíveis agora!', $reply['mensagem']);
        Http::assertSent(fn ($req) => $req->hasHeader('Authorization', 'Bearer super-secret-erp-token')
            && str_contains($req->url(), 'sku=SKU-42'));

        $toolRun = ToolRun::firstOrFail();
        $this->assertSame(ToolRun::STATUS_SUCCEEDED, $toolRun->status);
        $this->assertSame(200, $toolRun->http_status);
        // Sensitive keys in response are redacted in audit log.
        $this->assertSame('[REDACTED]', $toolRun->output_redacted['token']);
        $this->assertSame(17, $toolRun->output_redacted['available']);
        $this->assertSame('[REDACTED]', $toolRun->output_redacted['alias']);
        $this->assertArrayNotHasKey('product', $toolRun->output_redacted);
    }

    public function test_invalid_params_unauthorized_tool_and_cross_tenant_calls_are_blocked(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);

        [, $empresaA] = $this->userWithEmpresa();
        [, $empresaB] = $this->userWithEmpresa();
        $hub = app(IntegrationHub::class);
        $executor = app(ToolExecutor::class);

        $intA = $hub->createIntegration($empresaA, ['nome' => 'ERP A', 'base_url' => 'https://erp.cliente.example']);
        $intB = $hub->createIntegration($empresaB, ['nome' => 'ERP B', 'base_url' => 'https://erp.cliente.example']);

        // Cannot register tool in A pointing at integration in B.
        try {
            $hub->registerTool($empresaA, [
                'name' => 'roubo_integracao',
                'description' => 'Cross tenant',
                'integration_id' => $intB->id,
                'operation' => ['method' => 'GET', 'path' => '/x'],
                'input_schema' => ['type' => 'object', 'properties' => []],
            ]);
            $this->fail('Expected InvalidArgumentException for cross-tenant integration.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $toolA = $hub->registerTool($empresaA, [
            'name' => 'consultar_estoque',
            'description' => 'Estoque',
            'integration_id' => $intA->id,
            'operation' => ['method' => 'GET', 'path' => '/stock'],
            'input_schema' => [
                'type' => 'object',
                'properties' => ['sku' => ['type' => 'string']],
                'required' => ['sku'],
                'additionalProperties' => false,
            ],
        ]);
        $agentA = app(AgentService::class)->create($empresaA, 'Agente A', ['instrucoes' => 'Oi']);
        $agentB = app(AgentService::class)->create($empresaB, 'Agente B', ['instrucoes' => 'Oi']);

        // Unauthorized (not attached via agent_tools).
        $unauth = $executor->execute($empresaA, $agentA, 'consultar_estoque', ['sku' => '123']);
        $this->assertSame(ToolRun::STATUS_BLOCKED, $unauth->status);
        $this->assertSame('tool_not_authorized', $unauth->erro);

        // Attach to A, then test invalid params (extra field + missing required + wrong type).
        $hub->attachToAgent($agentA, $toolA);
        $badExtra = $executor->execute($empresaA, $agentA, 'consultar_estoque', ['sku' => '123', 'url' => 'http://169.254.169.254']);
        $this->assertSame(ToolRun::STATUS_BLOCKED, $badExtra->status);
        $this->assertStringContainsString('campos não permitidos', (string) $badExtra->erro);

        $badType = $executor->execute($empresaA, $agentA, 'consultar_estoque', ['sku' => 999]);
        $this->assertSame(ToolRun::STATUS_BLOCKED, $badType->status);

        // Cross-tenant agent trying to run tool in empresa A.
        $cross = $executor->execute($empresaA, $agentB, 'consultar_estoque', ['sku' => '123']);
        $this->assertSame(ToolRun::STATUS_BLOCKED, $cross->status);
        $this->assertSame('cross_tenant_agent', $cross->erro);

        Http::assertNothingSent();
    }

    public function test_ssrf_metadata_dns_rebinding_and_redirects_are_blocked(): void
    {
        [, $empresa] = $this->userWithEmpresa();
        $hub = app(IntegrationHub::class);

        // Blocked at registration time: non-HTTPS, loopback, private IP, cloud metadata, internal DNS.
        foreach ([
            'http://erp.cliente.example',
            'https://127.0.0.1',
            'https://169.254.169.254',
            'https://10.0.0.1',
            'https://internal.attacker.example',
            'https://metadata.attacker.example',
            'https://user:pass@erp.cliente.example',
        ] as $unsafeUrl) {
            try {
                $hub->createIntegration($empresa, ['nome' => 'Bad ' . md5($unsafeUrl), 'base_url' => $unsafeUrl]);
                $this->fail("Expected InvalidArgumentException for {$unsafeUrl}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // Register legitimate integration, then simulate DNS rebinding to metadata IP at execution time.
        $integration = $hub->createIntegration($empresa, ['nome' => 'ERP Rebind', 'base_url' => 'https://erp.cliente.example']);
        $tool = $hub->registerTool($empresa, [
            'name' => 'ler_dados',
            'description' => 'Lê dados',
            'integration_id' => $integration->id,
            'operation' => ['method' => 'GET', 'path' => '/data'],
            'input_schema' => ['type' => 'object', 'properties' => [], 'additionalProperties' => false],
        ]);
        $agent = app(AgentService::class)->create($empresa, 'Agente', ['instrucoes' => 'Oi']);
        $hub->attachToAgent($agent, $tool);

        // Rebind DNS to AWS metadata IP!
        $this->dnsMap['erp.cliente.example'] = ['169.254.169.254'];
        Http::fake(['*' => Http::response(['secret' => 'iam'])]);

        $rebindRun = app(ToolExecutor::class)->execute($empresa, $agent, 'ler_dados', []);
        $this->assertSame(ToolRun::STATUS_BLOCKED, $rebindRun->status);
        $this->assertSame('ssrf_blocked', $rebindRun->erro);
        Http::assertNothingSent();

        // Restore public IP, now API attempts a 302 redirect -> blocked!
        $this->dnsMap['erp.cliente.example'] = ['93.184.216.34'];
        Http::swap(new HttpFactory($this->app['events']));
        Http::fake(['https://erp.cliente.example/data' => Http::response('', 302, ['Location' => 'https://evil.example/steal'])]);

        $redirectRun = app(ToolExecutor::class)->execute($empresa, $agent, 'ler_dados', []);
        $this->assertSame(ToolRun::STATUS_BLOCKED, $redirectRun->status);
        $this->assertSame('redirect_blocked', $redirectRun->erro);
    }

    public function test_write_idempotency_and_ambiguous_failure_reconciliation(): void
    {
        [, $empresa] = $this->userWithEmpresa();
        $hub = app(IntegrationHub::class);
        $executor = app(ToolExecutor::class);

        $integration = $hub->createIntegration($empresa, ['nome' => 'CRM', 'base_url' => 'https://erp.cliente.example']);
        $tool = $hub->registerTool($empresa, [
            'name' => 'criar_ticket',
            'description' => 'Abre chamado',
            'integration_id' => $integration->id,
            'operation' => ['method' => 'POST', 'path' => '/tickets'],
            'input_schema' => [
                'type' => 'object',
                'properties' => ['titulo' => ['type' => 'string']],
                'required' => ['titulo'],
                'additionalProperties' => false,
            ],
            'risk' => Tool::RISK_WRITE_SAFE,
        ]);
        $agent = app(AgentService::class)->create($empresa, 'Suporte', ['instrucoes' => 'Oi']);
        $hub->attachToAgent($agent, $tool);

        // Missing idempotency key on write is blocked.
        $noKey = $executor->execute($empresa, $agent, 'criar_ticket', ['titulo' => 'Erro']);
        $this->assertSame(ToolRun::STATUS_BLOCKED, $noKey->status);
        $this->assertSame('idempotency_key_required', $noKey->erro);

        // First call succeeds.
        Http::fake(function () use ($executor, $empresa, $agent) {
            $duplicate = $executor->execute($empresa, $agent, 'criar_ticket', ['titulo' => 'Erro'], idempotencyKey: 'idem-1');
            $this->assertSame('execution_in_progress', $duplicate->erro);

            return Http::response(['id' => 501], 201);
        });
        $first = $executor->execute($empresa, $agent, 'criar_ticket', ['titulo' => 'Erro'], idempotencyKey: 'idem-1');
        $this->assertSame(ToolRun::STATUS_SUCCEEDED, $first->status);

        // Same key + same payload returns cached run without calling API a second time.
        $replay = $executor->execute($empresa, $agent, 'criar_ticket', ['titulo' => 'Erro'], idempotencyKey: 'idem-1');
        $this->assertSame($first->id, $replay->id);
        Http::assertSentCount(1);

        // Same key + different payload is rejected.
        $mismatch = $executor->execute($empresa, $agent, 'criar_ticket', ['titulo' => 'Outro'], idempotencyKey: 'idem-1');
        $this->assertSame(ToolRun::STATUS_BLOCKED, $mismatch->status);
        $this->assertSame('idempotency_payload_mismatch', $mismatch->erro);

        // Transport timeout/error on write -> marked ambiguous; blind retry blocked until reconciled.
        Http::swap(new HttpFactory($this->app['events']));
        Http::fake(fn () => throw new ConnectionException('timed out'));
        $ambiguous = $executor->execute($empresa, $agent, 'criar_ticket', ['titulo' => 'Timeout'], idempotencyKey: 'idem-2');
        $this->assertSame(ToolRun::STATUS_AMBIGUOUS, $ambiguous->status);

        $blindRetry = $executor->execute($empresa, $agent, 'criar_ticket', ['titulo' => 'Timeout'], idempotencyKey: 'idem-2');
        $this->assertSame(ToolRun::STATUS_BLOCKED, $blindRetry->status);
        $this->assertSame('ambiguous_requires_reconciliation', $blindRetry->erro);
    }

    public function test_critical_action_requires_human_approval_bound_to_exact_payload_and_ttl(): void
    {
        [$userA, $empresaA] = $this->userWithEmpresa();
        [$userB] = $this->userWithEmpresa();
        $hub = app(IntegrationHub::class);
        $executor = app(ToolExecutor::class);
        $approvals = app(ApprovalService::class);

        $integration = $hub->createIntegration($empresaA, ['nome' => 'Financeiro', 'base_url' => 'https://erp.cliente.example']);
        $tool = $hub->registerTool($empresaA, [
            'name' => 'reenviar_pedido',
            'description' => 'Reenvia o pedido ao cliente',
            'integration_id' => $integration->id,
            'operation' => ['method' => 'POST', 'path' => '/orders/resend'],
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'pedido_id' => ['type' => 'string'],
                    'valor' => ['type' => 'number', 'minimum' => 1],
                ],
                'required' => ['pedido_id', 'valor'],
                'additionalProperties' => false,
            ],
            'risk' => Tool::RISK_WRITE_CRITICAL,
        ]);
        $agent = app(AgentService::class)->create($empresaA, 'Financeiro', ['instrucoes' => 'Oi']);
        $hub->attachToAgent($agent, $tool);

        Http::fake(['https://erp.cliente.example/orders/resend' => Http::response(['refunded' => true], 200)]);

        // 1. Initial call pauses and creates pending approval bound to exact payload hash.
        $waiting = $executor->execute($empresaA, $agent, 'reenviar_pedido', ['pedido_id' => 'P-9', 'valor' => 50], idempotencyKey: 'ref-1');
        $this->assertSame(ToolRun::STATUS_WAITING_APPROVAL, $waiting->status);
        $approval = $waiting->approvalRequest;
        $this->assertNotNull($approval);
        $this->assertSame(ApprovalRequest::STATUS_PENDING, $approval->status);
        Http::assertNothingSent();

        // 2. Cross-tenant user cannot approve.
        try {
            $approvals->approve($approval, $userB);
            $this->fail('Expected InvalidArgumentException for cross-tenant approver.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // 3. Authorized user approves.
        $approval = $approvals->approve($approval, $userA, 'Verificado com financeiro');
        $this->assertSame(ApprovalRequest::STATUS_APPROVED, $approval->status);

        // 4. Tampered payload (valor 50 -> 5000) is BLOCKED even with valid approval!
        $tampered = $executor->execute($empresaA, $agent, 'reenviar_pedido', ['pedido_id' => 'P-9', 'valor' => 5000], idempotencyKey: 'ref-1', approval: $approval);
        $this->assertSame(ToolRun::STATUS_BLOCKED, $tampered->status);
        $this->assertSame('approval_payload_mismatch', $tampered->erro);
        Http::assertNothingSent();

        // 5. Expired approval is BLOCKED.
        $approval->update(['expires_at' => now()->subMinute()]);
        $expired = $executor->execute($empresaA, $agent, 'reenviar_pedido', ['pedido_id' => 'P-9', 'valor' => 50], idempotencyKey: 'ref-1', approval: $approval);
        $this->assertSame(ToolRun::STATUS_BLOCKED, $expired->status);
        $this->assertSame('approval_expired', $expired->erro);
        Http::assertNothingSent();

        // 6. Valid unexpired approval with exact payload executes and marks approval executed.
        $approval->update(['status' => ApprovalRequest::STATUS_APPROVED, 'expires_at' => now()->addMinutes(10)]);
        $executed = $executor->execute($empresaA, $agent, 'reenviar_pedido', ['pedido_id' => 'P-9', 'valor' => 50], idempotencyKey: 'ref-1', approval: $approval);
        $this->assertSame(ToolRun::STATUS_SUCCEEDED, $executed->status);
        $this->assertSame(ApprovalRequest::STATUS_EXECUTED, $approval->fresh()->status);
        Http::assertSentCount(1);
    }

    public function test_internal_tools_are_tenant_scoped_and_trigger_handoff(): void
    {
        [, $empresaA] = $this->userWithEmpresa();
        [, $empresaB] = $this->userWithEmpresa();

        Lead::create(['empresa_id' => $empresaA->id, 'nome' => 'Clínica Sol', 'telefone' => '+5547999990011', 'cidade' => 'Blumenau']);
        Lead::create(['empresa_id' => $empresaB->id, 'nome' => 'Clínica Sol Secreta', 'telefone' => '+5547999990022', 'cidade' => 'Blumenau']);

        $hub = app(IntegrationHub::class);
        $executor = app(ToolExecutor::class);
        $agentA = app(AgentService::class)->create($empresaA, 'Interno', ['instrucoes' => 'Oi']);

        $searchTool = $hub->registerTool($empresaA, [
            'name' => 'buscar_contatos',
            'description' => 'Busca contatos da empresa',
            'handler_type' => Tool::HANDLER_INTERNAL,
            'operation' => ['action' => 'search_contacts'],
            'input_schema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string']], 'additionalProperties' => false],
            'risk' => Tool::RISK_READ_ONLY,
        ]);
        $handoffTool = $hub->registerTool($empresaA, [
            'name' => 'transferir_humano',
            'description' => 'Transfere para atendimento humano',
            'handler_type' => Tool::HANDLER_INTERNAL,
            'operation' => ['action' => 'handoff'],
            'input_schema' => ['type' => 'object', 'properties' => ['motivo' => ['type' => 'string']], 'additionalProperties' => false],
            'risk' => Tool::RISK_WRITE_SAFE,
        ]);
        $hub->attachToAgent($agentA, $searchTool);
        $hub->attachToAgent($agentA, $handoffTool);

        // Search returns ONLY tenant A's lead, never tenant B's.
        $searchRun = $executor->execute($empresaA, $agentA, 'buscar_contatos', ['query' => 'Clínica']);
        $this->assertSame(ToolRun::STATUS_SUCCEEDED, $searchRun->status);
        $this->assertSame(1, $searchRun->output_redacted['count']);
        $this->assertSame('Clínica Sol', $searchRun->output_redacted['contacts'][0]['nome']);

        // Handoff pauses bot on conversation.
        $conv = Conversation::create(['empresa_id' => $empresaA->id, 'telefone' => '+5547988880000', 'status' => 'active']);
        $handoffRun = $executor->execute($empresaA, $agentA, 'transferir_humano', ['motivo' => 'Pedido complexo'], $conv, idempotencyKey: 'ho-1');
        $this->assertSame(ToolRun::STATUS_SUCCEEDED, $handoffRun->status);
        $this->assertSame('awaiting_human', $conv->fresh()->automation_mode);
    }

    /** @return array{User, Empresa} */
    private function userWithEmpresa(array $overrides = []): array
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);

        return [$user, Empresa::create(array_merge(['user_id' => $user->id, 'nome' => 'Empresa ' . $user->id], $overrides))];
    }

    /** @param array<int, Response> $responses */
    private function fakeClaude(array $responses): void
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $this->app->instance(AnthropicClient::class, new AnthropicClient(
            apiKey: 'test-key',
            requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0],
        ));
    }

    private function answer(array $content): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_' . uniqid(), 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-4-5-20251001',
            'content' => [['type' => 'text', 'text' => json_encode($content)]],
            'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
        ]));
    }
}
