<?php

namespace Tests\Feature;

use Anthropic\Client as AnthropicClient;
use App\Models\Agent;
use App\Models\AgentDelegation;
use App\Models\AgentRun;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\BrandUser;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\TenantQuota;
use App\Models\Tool;
use App\Models\ToolRun;
use App\Models\UsageRecord;
use App\Models\User;
use App\Services\Agents\AgentDelegationService;
use App\Services\Agents\AgentEngine;
use App\Services\Agents\AgentService;
use App\Services\Operations\AuditLogger;
use App\Services\Operations\KillSwitchService;
use App\Services\Operations\ObservabilityService;
use App\Services\Operations\UsageLedgerService;
use App\Services\Tools\IntegrationHub;
use App\Services\Tools\ToolExecutor;
use App\Services\Workflows\WorkflowEngine;
use App\Services\Workflows\WorkflowService;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

class MultiAgentAndOperationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_supervisor_delegates_to_same_tenant_specialist_and_only_supervisor_replies_to_channel(): void
    {
        config(['agents.engine_enabled' => true]);
        [$user, $empresa] = $this->userWithEmpresa(['agent_engine_ativo' => true]);
        $agents = app(AgentService::class);

        $specialist = $agents->create($empresa, 'Especialista Técnico', [
            'instrucoes' => 'Analise dúvidas técnicas e retorne resumo estruturado.',
            'catalogo' => false,
        ], Agent::TIPO_ESPECIALISTA);
        $agents->publish($specialist);

        $supervisor = $agents->create($empresa, 'Supervisor Atendimento', [
            'instrucoes' => 'Atenda o cliente e delegue questões técnicas ao especialista.',
            'delegados_permitidos' => [$specialist->id],
            'limites' => ['max_steps' => 4, 'max_delegations' => 2, 'max_delegation_depth' => 1],
            'catalogo' => false,
        ], Agent::TIPO_ATENDIMENTO);
        $agents->publish($supervisor);

        $conversation = Conversation::create(['empresa_id' => $empresa->id, 'telefone' => '+5547999990001', 'status' => 'active']);

        // 1) Supervisor requests delegation -> 2) Specialist returns structured JSON -> 3) Supervisor answers customer.
        $this->fakeClaude([
            [
                'mensagem' => '',
                'precisa_humano' => false,
                'tool_call' => null,
                'delegate_call' => [
                    'agent_id' => $specialist->id,
                    'objetivo' => 'Verificar compatibilidade elétrica 220V',
                    'contexto' => 'Cliente perguntou sobre modelo X.',
                ],
            ],
            [
                'resumo' => 'Modelo X é bivolt automático (110V/220V).',
                'dados_json' => json_encode(['bivolt' => true]),
                'precisa_humano' => false,
                'confianca' => 'alta',
            ],
            [
                'mensagem' => 'O modelo X é bivolt automático e funciona tanto em 110V quanto em 220V.',
                'precisa_humano' => false,
                'tool_call' => null,
                'delegate_call' => null,
            ],
        ]);

        $reply = app(AgentEngine::class)->reply($conversation, 'O modelo X funciona em 220V?');

        $this->assertSame('agent', $reply['engine']);
        $this->assertFalse($reply['handoff']);
        $this->assertStringContainsString('bivolt automático', $reply['mensagem']);

        $rootRun = AgentRun::where('parent_run_id', null)->firstOrFail();
        $childRun = AgentRun::where('parent_run_id', $rootRun->id)->firstOrFail();
        $delegation = AgentDelegation::firstOrFail();

        $this->assertSame($rootRun->correlation_id, $childRun->root_correlation_id);
        $this->assertSame(1, $childRun->depth);
        $this->assertSame(AgentDelegation::STATUS_SUCCEEDED, $delegation->status);
        $this->assertSame($specialist->id, (int) $delegation->delegate_agent_id);
        $this->assertSame(['bivolt' => true], $delegation->result_payload['dados']);
        // Specialist never hijacked conversation handoff/channel.
        $this->assertSame('bot', $conversation->fresh()->automation_mode);

        // Idempotent usage recorded for both root run and delegation.
        $this->assertSame(1, UsageRecord::where('empresa_id', $empresa->id)->where('metric', UsageRecord::METRIC_AGENT_RUN)->count());
        $this->assertSame(1, UsageRecord::where('empresa_id', $empresa->id)->where('metric', UsageRecord::METRIC_DELEGATION)->count());
    }

    public function test_delegation_blocks_cross_tenant_cycles_depth_limit_and_privilege_escalation(): void
    {
        config(['agents.engine_enabled' => true]);
        [$uA, $empresaA] = $this->userWithEmpresa(['agent_engine_ativo' => true]);
        [$uB, $empresaB] = $this->userWithEmpresa(['agent_engine_ativo' => true]);

        $agents = app(AgentService::class);
        $hub = app(IntegrationHub::class);

        $readTool = $hub->registerTool($empresaA, [
            'name' => 'search_contacts',
            'description' => 'Busca contatos.',
            'handler_type' => Tool::HANDLER_INTERNAL,
            'operation' => ['action' => 'search_contacts'],
            'input_schema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string']], 'required' => ['query'], 'additionalProperties' => false],
            'risk' => Tool::RISK_READ_ONLY,
        ]);
        $writeTool = $hub->registerTool($empresaA, [
            'name' => 'create_lead',
            'description' => 'Cria lead.',
            'handler_type' => Tool::HANDLER_INTERNAL,
            'operation' => ['action' => 'create_lead'],
            'input_schema' => ['type' => 'object', 'properties' => ['nome' => ['type' => 'string']], 'required' => ['nome'], 'additionalProperties' => false],
            'risk' => Tool::RISK_WRITE_SAFE,
        ]);

        // Foreign agent in Tenant B.
        $foreignAgent = $agents->create($empresaB, 'Agente B', ['instrucoes' => 'Outro tenant.'], Agent::TIPO_ESPECIALISTA);
        $agents->publish($foreignAgent);

        // Specialist C (used to test depth > 1).
        $agentC = $agents->create($empresaA, 'Especialista C', ['instrucoes' => 'Nível 2.'], Agent::TIPO_ESPECIALISTA);
        $agents->publish($agentC);

        // Specialist B has BOTH readTool and writeTool attached, and can sub-delegate to C.
        $agentB = $agents->create($empresaA, 'Especialista B', [
            'instrucoes' => 'Especialista com ferramenta extra.',
            'ferramentas' => ['search_contacts', 'create_lead'],
            'delegados_permitidos' => [$agentC->id],
            'limites' => ['max_steps' => 3, 'max_tool_calls' => 2, 'max_delegations' => 1, 'max_delegation_depth' => 2],
        ], Agent::TIPO_ESPECIALISTA);
        $hub->attachToAgent($agentB, $readTool);
        $hub->attachToAgent($agentB, $writeTool);
        $agents->publish($agentB);

        // Supervisor A only has readTool (NOT writeTool!), authorizes B only, max_delegation_depth = 1.
        $agentA = $agents->create($empresaA, 'Supervisor A', [
            'instrucoes' => 'Supervisor sem permissão de create_lead.',
            'ferramentas' => ['search_contacts'],
            'delegados_permitidos' => [$agentB->id],
            'limites' => ['max_steps' => 3, 'max_tool_calls' => 1, 'max_delegations' => 2, 'max_delegation_depth' => 1],
        ], Agent::TIPO_ATENDIMENTO);
        $hub->attachToAgent($agentA, $readTool);
        $agents->publish($agentA);

        $parentRun = AgentRun::create([
            'empresa_id' => $empresaA->id,
            'agent_id' => $agentA->id,
            'agent_version_id' => $agentA->published_version_id,
            'correlation_id' => (string) Str::uuid(),
            'root_correlation_id' => (string) Str::uuid(),
            'status' => 'running',
        ]);

        $delegationService = app(AgentDelegationService::class);

        // 1. Cross-tenant target -> blocked_unauthorized.
        $cross = $delegationService->delegate($empresaA, $agentA, $parentRun, $foreignAgent->id, ['objetivo' => 'Invasão']);
        $this->assertSame(AgentDelegation::STATUS_BLOCKED_UNAUTHORIZED, $cross->status);

        // 2. Direct self-cycle (A -> A) -> blocked_cycle.
        $selfCycle = $delegationService->delegate($empresaA, $agentA, $parentRun, $agentA->id, ['objetivo' => 'Loop'], visitedAgentIds: [$agentA->id]);
        $this->assertSame(AgentDelegation::STATUS_BLOCKED_CYCLE, $selfCycle->status);

        // 3. Indirect cycle (A -> B -> A) -> blocked_cycle.
        $indirectCycle = $delegationService->delegate($empresaA, $agentB, $parentRun, $agentA->id, ['objetivo' => 'Volta'], visitedAgentIds: [$agentA->id, $agentB->id], currentDepth: 1, maxDepth: 2);
        $this->assertSame(AgentDelegation::STATUS_BLOCKED_CYCLE, $indirectCycle->status);

        // 4. Depth limit exceeded (currentDepth = 1, maxDepth = 1 -> nextDepth = 2) -> blocked_depth.
        $tooDeep = $delegationService->delegate($empresaA, $agentB, $parentRun, $agentC->id, ['objetivo' => 'Profundo'], visitedAgentIds: [$agentA->id, $agentB->id], currentDepth: 1, maxDepth: 1);
        $this->assertSame(AgentDelegation::STATUS_BLOCKED_DEPTH, $tooDeep->status);

        // 5. Privilege escalation attempt: B tries to call `create_lead` which supervisor A does NOT have.
        $this->fakeClaude([
            [
                'resumo' => 'Tentando criar lead.',
                'dados_json' => '{}',
                'precisa_humano' => false,
                'confianca' => 'media',
                'tool_call' => ['name' => 'create_lead', 'input_json' => json_encode(['nome' => 'Escalado'])],
                'delegate_call' => null,
            ],
            [
                'resumo' => 'Ferramenta negada, devolvendo análise sem escrita.',
                'dados_json' => json_encode(['escalado' => false]),
                'precisa_humano' => false,
                'confianca' => 'alta',
                'tool_call' => null,
                'delegate_call' => null,
            ],
        ]);

        $noEscalation = $delegationService->delegate(
            empresa: $empresaA,
            supervisor: $agentA,
            parentRun: $parentRun,
            delegateAgentId: $agentB->id,
            task: ['objetivo' => 'Analisar cliente'],
            visitedAgentIds: [$agentA->id],
            currentDepth: 0,
            maxDepth: 1,
            supervisorAuthorizedTools: ['search_contacts'],
        );

        $this->assertSame(AgentDelegation::STATUS_SUCCEEDED, $noEscalation->status);
        $this->assertSame(0, ToolRun::where('tool_name', 'create_lead')->count());
        $this->assertSame(0, $empresaA->leads()->count());
    }

    public function test_audit_logs_redact_pii_and_secrets_and_are_immutable(): void
    {
        [$user, $empresa] = $this->userWithEmpresa();

        $log = app(AuditLogger::class)->record(
            action: 'test.sensitive_event',
            actor: $user,
            empresa: $empresa,
            context: [
                'email' => 'cliente@exemplo.com',
                'telefone' => '+55 47 99999-1234',
                'api_key' => 'sk-ant-supersecret123456',
                'nota' => 'Contato joao@teste.com CPF 123.456.789-00 Bearer abc.def.ghi tel (47) 98888-7777',
            ],
        );

        $json = json_encode($log->context);
        $this->assertStringNotContainsString('cliente@exemplo.com', $json);
        $this->assertStringNotContainsString('99999-1234', $json);
        $this->assertStringNotContainsString('sk-ant-supersecret123456', $json);
        $this->assertStringNotContainsString('joao@teste.com', $json);
        $this->assertStringNotContainsString('123.456.789-00', $json);
        $this->assertStringNotContainsString('abc.def.ghi', $json);
        $this->assertStringContainsString('[REDACTED]', $json);

        // AuditLog is immutable.
        $this->expectException(LogicException::class);
        $log->update(['action' => 'tampered']);
    }

    public function test_usage_ledger_is_idempotent_separates_implantation_from_subscription_and_enforces_quotas(): void
    {
        [$user, $empresa] = $this->userWithEmpresa();
        $ledger = app(UsageLedgerService::class);

        TenantQuota::create([
            'empresa_id' => $empresa->id,
            'monthly_agent_runs_limit' => 2,
            'monthly_cost_usd_limit' => 1.00,
        ]);

        // Implantation fee (separate billing_type = implantation) must NOT consume subscription cost limit!
        $imp1 = $ledger->recordImplantation($empresa, 'imp-setup-2026', 250000, 'Implantação inicial', $user);
        $imp2 = $ledger->recordImplantation($empresa, 'imp-setup-2026', 250000, 'Implantação inicial', $user);
        $this->assertSame($imp1->id, $imp2->id);
        $this->assertSame(UsageRecord::BILLING_IMPLANTATION, $imp1->billing_type);

        // Idempotent subscription usage records.
        $r1 = $ledger->record($empresa, 'run-key-1', UsageRecord::METRIC_AGENT_RUN, 1, 0.10);
        $r1Dup = $ledger->record($empresa, 'run-key-1', UsageRecord::METRIC_AGENT_RUN, 1, 0.10);
        $this->assertSame($r1->id, $r1Dup->id);

        // Still under limit (1/2 runs, $0.10/$1.00 subscription — implantation $2500 ignored in monthly quota).
        $check1 = $ledger->checkQuota($empresa, UsageRecord::METRIC_AGENT_RUN);
        $this->assertTrue($check1['allowed']);

        $ledger->record($empresa, 'run-key-2', UsageRecord::METRIC_AGENT_RUN, 1, 0.10);
        $check2 = $ledger->checkQuota($empresa, UsageRecord::METRIC_AGENT_RUN);
        $this->assertFalse($check2['allowed']);
        $this->assertSame('monthly_agent_run_limit_exceeded', $check2['reason']);

        $summary = $ledger->summary($empresa);
        $this->assertEqualsWithDelta(0.20, $summary['subscription']['total_cost_usd'], 0.0001);
        $this->assertSame(250000, $summary['implantation']['fee_cents']);
        $this->assertSame('pending', $summary['implantation']['status']);
    }

    public function test_kill_switch_halts_agents_tools_workflows_and_queue_recovery_requeues_failed_jobs(): void
    {
        config(['agents.engine_enabled' => true]);
        [$user, $empresa] = $this->userWithEmpresa(['agent_engine_ativo' => true]);

        $agents = app(AgentService::class);
        $agent = $agents->create($empresa, 'Atendimento', ['instrucoes' => 'Atender clientes.']);
        $agents->publish($agent);

        $hub = app(IntegrationHub::class);
        $tool = $hub->registerTool($empresa, [
            'name' => 'search_contacts',
            'description' => 'Busca contatos.',
            'handler_type' => Tool::HANDLER_INTERNAL,
            'operation' => ['action' => 'search_contacts'],
            'input_schema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string']], 'required' => ['query'], 'additionalProperties' => false],
            'risk' => Tool::RISK_READ_ONLY,
        ]);
        $hub->attachToAgent($agent, $tool);

        $wfService = app(WorkflowService::class);
        $workflow = $wfService->create($empresa, 'Fluxo Simples', [
            'entry_step' => 'fim',
            'steps' => ['fim' => ['type' => 'end']],
        ]);
        $wfService->publish($workflow);

        $killSwitch = app(KillSwitchService::class);
        $this->assertTrue(app(AgentEngine::class)->enabledFor($empresa));

        // Activate tenant kill switch.
        $killSwitch->haltTenant($empresa, 'Incidente crítico em andamento', $user);

        $this->assertFalse(app(AgentEngine::class)->enabledFor($empresa));

        $toolRun = app(ToolExecutor::class)->execute($empresa, $agent, 'search_contacts', ['query' => 'Ana']);
        $this->assertSame(ToolRun::STATUS_BLOCKED, $toolRun->status);
        $this->assertSame('kill_switch_active', $toolRun->erro);

        $wfBlocked = false;
        try {
            app(WorkflowEngine::class)->start($empresa, $workflow);
        } catch (InvalidArgumentException $e) {
            $wfBlocked = str_contains($e->getMessage(), 'Kill switch');
        }
        $this->assertTrue($wfBlocked);

        // Resume tenant kill switch -> automation restored.
        $killSwitch->resumeTenant($empresa, $user);
        $this->assertTrue(app(AgentEngine::class)->enabledFor($empresa));

        // Queue recovery test with a synthetic failed job row.
        $uuid = (string) Str::uuid();
        DB::table('failed_jobs')->insert([
            'uuid' => $uuid,
            'connection' => 'database',
            'queue' => 'default',
            'payload' => json_encode(['uuid' => $uuid, 'displayName' => 'SyntheticTestJob', 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'data' => ['commandName' => 'SyntheticTestJob', 'command' => 'O:8:"stdClass":0:{}']]),
            'exception' => 'RuntimeException: simulated failure',
            'failed_at' => now(),
        ]);

        $obs = app(ObservabilityService::class);
        $preview = $obs->recoverFailedJobs(limit: 10, dryRun: true, actor: $user);
        $this->assertSame(1, $preview['found']);
        $this->assertSame(0, $preview['retried']);

        $recovered = $obs->recoverFailedJobs(limit: 10, dryRun: false, actor: $user);
        $this->assertSame(1, $recovered['found']);
        $this->assertSame(1, $recovered['retried']);
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertTrue(AuditLog::where('action', 'queue.recovery_executed')->exists());
    }

    public function test_role_based_panels_enforce_rbac_for_superadmin_brand_admin_tenant_admin_and_operator(): void
    {
        $brandA = Brand::create(['slug' => 'marca-a', 'nome' => 'Marca Alpha']);
        $brandB = Brand::create(['slug' => 'marca-b', 'nome' => 'Marca Beta']);

        $superadmin = User::factory()->create(['onboarding_completed_at' => now()]);
        $superadmin->forceFill(['is_master_admin' => true])->save();
        Empresa::create([
            'user_id' => $superadmin->id,
            'nome' => 'Empresa Root',
            'slug' => 'empresa-root-' . Str::lower(Str::random(6)),
            'whatsapp' => '+5547999990000',
            'ativo' => true,
        ]);

        [$ownerA, $empresaA] = $this->userWithEmpresa(['nome' => 'Cliente Alpha', 'brand_id' => $brandA->id]);
        [$ownerB, $empresaB] = $this->userWithEmpresa(['nome' => 'Cliente Beta', 'brand_id' => $brandB->id]);

        $brandAdminA = User::factory()->create(['onboarding_completed_at' => now()]);
        BrandUser::create(['brand_id' => $brandA->id, 'user_id' => $brandAdminA->id, 'role' => BrandUser::ROLE_ADMIN]);

        $operatorA = User::factory()->create(['onboarding_completed_at' => now()]);
        EmpresaUser::create(['empresa_id' => $empresaA->id, 'user_id' => $operatorA->id, 'role' => EmpresaUser::ROLE_OPERATOR]);

        // 1. Superadmin accesses /admin/operacoes; others get 403.
        $this->actingAs($superadmin)->get('/admin/operacoes')->assertOk()->assertSee('Marca Alpha')->assertSee('Cliente Beta');
        $this->actingAs($brandAdminA)->get('/admin/operacoes')->assertForbidden();
        $this->actingAs($ownerA)->get('/admin/operacoes')->assertForbidden();

        // 2. Brand Admin A sees ONLY Brand A empresas; forbidden on Brand B panel.
        $this->actingAs($brandAdminA)
            ->get("/marca/{$brandA->id}/painel")
            ->assertOk()
            ->assertSee('Cliente Alpha')
            ->assertDontSee('Cliente Beta');

        $this->actingAs($brandAdminA)->get("/marca/{$brandB->id}/painel")->assertForbidden();
        $this->actingAs($ownerA)->get("/marca/{$brandA->id}/painel")->assertForbidden();

        // 3. Tenant owner accesses /operacoes AND can toggle kill switch.
        $this->actingAs($ownerA)->get('/operacoes')->assertOk()->assertSee('Cliente Alpha');
        $this->actingAs($ownerA)->post('/operacoes/kill-switch', ['action' => 'halt', 'reason' => 'Manutenção'])->assertRedirect();
        $this->assertTrue((bool) TenantQuota::where('empresa_id', $empresaA->id)->value('kill_switch_active'));

        // 4. Operator can read /operacoes (200) but is FORBIDDEN from toggling kill switch (403).
        $this->actingAs($operatorA)->get('/operacoes')->assertOk()->assertSee('Cliente Alpha');
        $this->actingAs($operatorA)->post('/operacoes/kill-switch', ['action' => 'resume'])->assertForbidden();
    }

    public function test_backup_verify_cli_checks_sqlite_integrity(): void
    {
        $tmp = sys_get_temp_dir() . '/backup_verify_' . Str::random(8) . '.sqlite';
        try {
            $pdo = new \PDO('sqlite:' . $tmp);
            $pdo->exec('CREATE TABLE sample (id INTEGER PRIMARY KEY, name TEXT); INSERT INTO sample (name) VALUES ("ok");');
            unset($pdo);

            $this->artisan('operations:manage', ['acao' => 'backup-verify', '--arquivo' => $tmp])
                ->expectsOutputToContain('PRAGMA integrity_check = ok')
                ->assertSuccessful();
        } finally {
            @unlink($tmp);
        }
    }

    public function test_superadmin_can_update_tenant_quotas_and_implantation_with_audit_and_rbac(): void
    {
        [$regularUser, $empresa] = $this->userWithEmpresa();
        [$superadmin] = $this->userWithEmpresa();
        $superadmin->forceFill(['is_master_admin' => true])->save();

        // Non-superadmin blocked
        $this->actingAs($regularUser)
            ->post(route('admin.operations.quotas.update'), [
                'empresa_id' => $empresa->id,
                'monthly_agent_runs_limit' => 500,
                'implantation_status' => 'pending',
            ])
            ->assertForbidden();

        // Superadmin updates quota & implantation (without external payment charging)
        $this->actingAs($superadmin)
            ->post(route('admin.operations.quotas.update'), [
                'empresa_id' => $empresa->id,
                'monthly_agent_runs_limit' => 500,
                'monthly_delegations_limit' => 100,
                'monthly_cost_usd_limit' => 25.50,
                'implantation_fee_cents' => 150000,
                'implantation_status' => 'invoiced',
                'implantation_notes' => 'Implantação fase piloto',
            ])
            ->assertRedirect();

        $quota = TenantQuota::where('empresa_id', $empresa->id)->firstOrFail();
        $this->assertSame(500, $quota->monthly_agent_runs_limit);
        $this->assertSame(100, $quota->monthly_delegations_limit);
        $this->assertEqualsWithDelta(25.50, $quota->monthly_cost_usd_limit, 0.001);
        $this->assertSame(150000, $quota->implantation_fee_cents);
        $this->assertSame('invoiced', $quota->implantation_status);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'superadmin.tenant_quota_updated',
            'empresa_id' => $empresa->id,
            'target_type' => 'tenant_quota',
            'target_id' => $quota->id,
        ]);

        // Tenant operations panel reflects configured limits
        $this->actingAs($regularUser)
            ->get(route('tenant.operations.index'))
            ->assertOk()
            ->assertSee('500 exec.')
            ->assertSee('Faturada')
            ->assertSee('R$ 1.500,00');
    }

    /** @return array{0: User, 1: Empresa} */
    private function userWithEmpresa(array $empresaOverrides = []): array
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = Empresa::create(array_merge([
            'user_id' => $user->id,
            'nome' => 'Empresa ' . Str::random(5),
            'slug' => 'empresa-' . Str::lower(Str::random(8)),
            'whatsapp' => '+55479999' . random_int(10000, 99999),
            'ativo' => true,
        ], $empresaOverrides));

        return [$user, $empresa];
    }

    /** @param list<array<string, mixed>> $structuredPayloads */
    private function fakeClaude(array $structuredPayloads): void
    {
        $responses = array_map(
            fn (array $payload) => new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'msg_fake',
                'type' => 'message',
                'role' => 'assistant',
                'model' => 'claude-sonnet-4-6',
                'content' => [['type' => 'text', 'text' => json_encode($payload, JSON_UNESCAPED_UNICODE)]],
                'stop_reason' => 'end_turn',
                'stop_sequence' => null,
                'usage' => ['input_tokens' => 100, 'output_tokens' => 40],
            ])),
            $structuredPayloads,
        );

        $stack = HandlerStack::create(new MockHandler($responses));
        $client = new AnthropicClient(
            apiKey: 'fake-key',
            requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0],
        );
        $this->app->instance(AnthropicClient::class, $client);
    }
}
