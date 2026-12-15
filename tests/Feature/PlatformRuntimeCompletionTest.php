<?php

namespace Tests\Feature;

use App\Jobs\AutoRespondJob;
use App\Livewire\Platform\AgentsManager;
use App\Livewire\Platform\IntegrationsManager;
use App\Livewire\Platform\KnowledgeManager;
use App\Livewire\Platform\WorkflowsManager;
use App\Models\AgentRun;
use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Document;
use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\Integration;
use App\Models\Lead;
use App\Models\Message;
use App\Models\Tool;
use App\Models\ToolRun;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Services\AIService;
use App\Services\Agents\AgentEngine;
use App\Services\Agents\AgentService;
use App\Services\Knowledge\KnowledgeService;
use App\Services\Tools\ApprovalService;
use App\Services\Tools\IntegrationHub;
use App\Services\Tools\ToolExecutor;
use App\Services\WhatsAppService;
use App\Services\Workflows\WorkflowEngine;
use App\Services\Workflows\WorkflowService;
use App\Support\Net\DnsResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class PlatformRuntimeCompletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(DnsResolver::class, new class extends DnsResolver {
            public function resolve(string $host): array
            {
                if (filter_var($host, FILTER_VALIDATE_IP)) {
                    return [$host];
                }

                return match (strtolower($host)) {
                    'api.cliente.example' => ['93.184.216.34'],
                    default => [],
                };
            }
        });
    }

    private function createTenant(string $nome, array $empresaOverrides = []): array
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = Empresa::create(array_merge([
            'user_id' => $user->id,
            'nome' => $nome,
            'slug' => Str::slug($nome) . '-' . Str::lower(Str::random(4)),
            'bot_ativo' => true,
            'ativo' => true,
        ], $empresaOverrides));

        EmpresaUser::create([
            'empresa_id' => $empresa->id,
            'user_id' => $user->id,
            'role' => EmpresaUser::ROLE_OWNER,
        ]);

        return [$user, $empresa];
    }

    public function test_agent_shadow_simulation_tests_draft_without_external_side_effects_and_blocks_cross_tenant(): void
    {
        [$userA, $empresaA] = $this->createTenant('Shadow A');
        [, $empresaB] = $this->createTenant('Shadow B');

        $kb = app(KnowledgeService::class)->createBase($empresaA, 'FAQ Trocas');
        app(KnowledgeService::class)->ingest($kb, 'Política de Troca', 'Trocas são aceitas em até 30 dias com nota fiscal.', 'trocas.md');

        $hub = app(IntegrationHub::class);
        $tool = $hub->registerTool($empresaA, [
            'name' => 'criar_lead_crm',
            'description' => 'Cria lead interno',
            'handler_type' => Tool::HANDLER_INTERNAL,
            'operation' => ['action' => 'create_lead'],
            'input_schema' => [
                'type' => 'object',
                'properties' => ['nome' => ['type' => 'string']],
                'required' => ['nome'],
                'additionalProperties' => false,
            ],
            'risk' => Tool::RISK_WRITE_SAFE,
        ]);

        $agent = app(AgentService::class)->create($empresaA, 'Atendente Shadow', [
            'instrucoes' => 'Responda dúvidas de troca com base no FAQ.',
            'base_conhecimento_ids' => [$kb->id],
            'ferramentas' => ['criar_lead_crm'],
            'limites' => ['max_steps' => 2, 'max_tool_calls' => 1],
        ]);
        $hub->attachToAgent($agent, $tool);

        // Save a draft (still unpublished) so shadow mode proves draft testing before publishing.
        $draft = $agent->versions()->orderByDesc('versao')->first();

        $aiMock = $this->createMock(AIService::class);
        $aiMock->expects($this->exactly(2))
            ->method('structured')
            ->willReturn([
                'mensagem' => 'Aceitamos trocas em até 30 dias com nota fiscal.',
                'precisa_humano' => false,
                'tool_call' => [
                    'name' => 'criar_lead_crm',
                    'input_json' => '{"nome":"Teste Shadow"}',
                ],
            ]);
        $this->app->instance(AIService::class, $aiMock);

        $result = app(AgentEngine::class)->simulate($empresaA, $agent, 'Qual o prazo de troca?', [], $draft->id);

        $this->assertTrue($result['ok']);
        $this->assertSame('Aceitamos trocas em até 30 dias com nota fiscal.', $result['mensagem']);
        $this->assertSame($draft->versao, $result['versao']);
        $this->assertSame('draft', $result['versao_status']);
        $this->assertCount(1, $result['knowledge_hits']);
        $this->assertSame('criar_lead_crm', $result['tool_requested']['name']);

        // Shadow mode MUST NOT persist conversations, AgentRuns, ToolRuns or Leads.
        $this->assertSame(0, Conversation::count());
        $this->assertSame(0, AgentRun::count());
        $this->assertSame(0, ToolRun::count());
        $this->assertSame(0, Lead::count());

        // Livewire UI shadow simulator works for superadmin (and is blocked for tenant user).
        $superadmin = User::factory()->create(['onboarding_completed_at' => now()]);
        $superadmin->forceFill(['is_master_admin' => true])->save();

        Livewire::actingAs($userA)
            ->test(AgentsManager::class, ['empresa' => $empresaA])
            ->assertForbidden();

        $this->actingAs($superadmin);
        Livewire::test(AgentsManager::class, ['empresa' => $empresaA])
            ->set('simMensagem', 'Qual o prazo de troca?')
            ->call('simulateSelected')
            ->assertSet('simResultado.ok', true)
            ->assertSee('Aceitamos trocas em até 30 dias com nota fiscal.')
            ->assertSee('não executada em shadow');

        // Cross-tenant simulation is strictly blocked.
        $this->expectException(InvalidArgumentException::class);
        app(AgentEngine::class)->simulate($empresaB, $agent, 'Oi');
    }

    public function test_workflows_dispatch_in_auto_respond_under_opt_in_flag_and_handoff_halts_bot_reply(): void
    {
        [, $empresa] = $this->createTenant('Workflow Runtime');

        $wf = app(WorkflowService::class)->create($empresa, 'Triagem Urgente', [
            'entry_step' => 'check_urgencia',
            'steps' => [
                'check_urgencia' => [
                    'type' => 'condition',
                    'field' => 'message',
                    'op' => 'contains',
                    'value' => 'cancelar',
                    'then' => 'pedir_humano',
                    'else' => 'fim',
                ],
                'pedir_humano' => [
                    'type' => 'handoff',
                    'motivo' => 'Pedido de cancelamento',
                ],
                'fim' => ['type' => 'end'],
            ],
        ], 'message.received');
        app(WorkflowService::class)->publish($wf);

        $conv = Conversation::create([
            'empresa_id' => $empresa->id,
            'telefone' => '+5511988887777',
            'telefone_e164' => '+5511988887777',
            'status' => 'active',
        ]);
        $msg = Message::create([
            'conversation_id' => $conv->id,
            'sender' => 'lead',
            'message' => 'Quero cancelar meu pedido agora',
            'type' => 'text',
            'status' => 'delivered',
        ]);

        // 1. Default flag OFF -> workflow does NOT run.
        config(['agents.workflows_enabled' => false]);
        $noop = app(WorkflowEngine::class)->dispatchForMessage($empresa, $conv, $msg->message);
        $this->assertSame(0, $noop['executed']);
        $this->assertFalse($noop['handoff']);
        $this->assertSame(0, WorkflowRun::count());

        // 2. Flag ON -> AutoRespondJob runs workflow, triggers handoff, and does NOT call AI or WhatsApp.
        config(['agents.workflows_enabled' => true, 'services.bot.typing_max_seconds' => 0]);

        $aiMock = $this->createMock(AIService::class);
        $aiMock->expects($this->never())->method('gerarMensagem');
        $aiMock->expects($this->never())->method('structured');
        $this->app->instance(AIService::class, $aiMock);

        $whatsAppMock = $this->createMock(WhatsAppService::class);
        $whatsAppMock->expects($this->never())->method('sendTextMessage');
        $this->app->instance(WhatsAppService::class, $whatsAppMock);

        (new AutoRespondJob($conv, $msg->message, $msg->id))->handle(
            app(AIService::class),
            app(WhatsAppService::class),
            app(\App\Services\Prospecting\OutreachService::class),
            app(\App\Services\Agenda\MeetingService::class),
            app(\App\Services\Agenda\AvailabilityService::class),
            app(\App\Services\Tenancy\TenantContext::class),
        );

        $this->assertSame(1, WorkflowRun::count());
        $run = WorkflowRun::firstOrFail();
        $this->assertSame(WorkflowRun::STATUS_WAITING_HUMAN, $run->status);
        $this->assertFalse($conv->fresh()->botMayReply());

        // 3. Second message while run is still open does NOT spawn a duplicate run of the same workflow.
        $second = app(WorkflowEngine::class)->dispatchForMessage($empresa, $conv, 'Alô?');
        $this->assertSame(0, $second['executed']);
        $this->assertSame(1, WorkflowRun::count());
    }

    public function test_workflows_manager_manual_run_and_human_approval_flow(): void
    {
        [$user, $empresa] = $this->createTenant('WF Panel');

        $wf = app(WorkflowService::class)->create($empresa, 'Aprovação Comercial', [
            'entry_step' => 'aguardar_aprovacao',
            'steps' => [
                'aguardar_aprovacao' => [
                    'type' => 'approval',
                    'prompt' => 'Aprovar desconto especial?',
                    'next' => 'marcar_nota',
                ],
                'marcar_nota' => [
                    'type' => 'action',
                    'action' => 'log_note',
                    'params' => ['note' => 'Desconto aprovado'],
                    'next' => 'fim',
                ],
                'fim' => ['type' => 'end'],
            ],
        ], 'manual');
        app(WorkflowService::class)->publish($wf);

        $superadmin = User::factory()->create(['onboarding_completed_at' => now()]);
        $superadmin->forceFill(['is_master_admin' => true])->save();

        Livewire::actingAs($user)
            ->test(WorkflowsManager::class, ['empresa' => $empresa])
            ->assertForbidden();

        $this->actingAs($superadmin);

        Livewire::test(WorkflowsManager::class, ['empresa' => $empresa])
            ->set('manualStateJson', '{"cliente":"ACME"}')
            ->call('startManualRun')
            ->assertSee('waiting_approval');

        $run = WorkflowRun::where('empresa_id', $empresa->id)->firstOrFail();
        $this->assertSame(WorkflowRun::STATUS_WAITING_APPROVAL, $run->status);

        Livewire::test(WorkflowsManager::class, ['empresa' => $empresa])
            ->call('approveRun', $run->id)
            ->assertSee('aprovada e retomada');

        $run->refresh();
        $this->assertSame(WorkflowRun::STATUS_SUCCEEDED, $run->status);
        $this->assertSame(['Desconto aprovado'], $run->state['notes']);
        $this->assertTrue(AuditLog::where('empresa_id', $empresa->id)->where('action', 'workflow.run_approved')->exists());
    }

    public function test_tool_post_approval_execution_and_ambiguous_reconciliation(): void
    {
        [$owner, $empresa] = $this->createTenant('Tools Panel');
        [$otherUser] = $this->createTenant('Other Tenant');

        Http::fake([
            'https://api.cliente.example/orders' => Http::response(['order_id' => 'ORD-99'], 200),
        ]);

        $hub = app(IntegrationHub::class);
        $integration = $hub->createIntegration($empresa, [
            'nome' => 'ERP Pedidos',
            'base_url' => 'https://api.cliente.example',
            'auth_type' => Integration::AUTH_BEARER,
            'credentials' => ['token' => 'secret-erp-123'],
        ]);

        $agent = app(AgentService::class)->create($empresa, 'Vendedor', ['instrucoes' => 'Ajudar clientes.']);

        // Register HTTP tool via Livewire UI as superadmin (ensuring HTTP fields work).
        $superadmin = User::factory()->create(['onboarding_completed_at' => now()]);
        $superadmin->forceFill(['is_master_admin' => true])->save();

        Livewire::actingAs($owner)
            ->test(IntegrationsManager::class, ['empresa' => $empresa])
            ->assertForbidden();

        $this->actingAs($superadmin);
        Livewire::test(IntegrationsManager::class, ['empresa' => $empresa])
            ->set('toolName', 'criar_pedido')
            ->set('toolDescription', 'Cria pedido crítico no ERP')
            ->set('toolHandlerType', Tool::HANDLER_HTTP)
            ->set('toolIntegrationId', $integration->id)
            ->set('toolHttpMethod', 'POST')
            ->set('toolHttpPath', '/orders')
            ->set('toolRisk', Tool::RISK_WRITE_CRITICAL)
            ->set('toolInputSchemaJson', '{"type":"object","properties":{"sku":{"type":"string"}},"required":["sku"],"additionalProperties":false}')
            ->call('registerTool')
            ->assertSee("Ferramenta 'criar_pedido' registrada.");

        $tool = Tool::where('empresa_id', $empresa->id)->where('name', 'criar_pedido')->firstOrFail();
        $this->assertSame($integration->id, $tool->integration_id);
        $this->assertSame('POST', $tool->operation['method']);
        $this->assertSame('/orders', $tool->operation['path']);

        $hub->attachToAgent($agent, $tool);

        // Execute critical tool -> creates pending ApprovalRequest.
        $waiting = app(ToolExecutor::class)->execute($empresa, $agent, 'criar_pedido', ['sku' => 'ABC-1'], idempotencyKey: 'req-1');
        $this->assertSame(ToolRun::STATUS_WAITING_APPROVAL, $waiting->status);
        $approval = ApprovalRequest::where('tool_run_id', $waiting->id)->firstOrFail();

        // Approve then execute via IntegrationsManager UI.
        Livewire::test(IntegrationsManager::class, ['empresa' => $empresa])
            ->call('approveRequest', $approval->id)
            ->call('executeApprovedRequest', $approval->id)
            ->assertSee('executada');

        $approval->refresh();
        $this->assertSame(ApprovalRequest::STATUS_EXECUTED, $approval->status);
        $this->assertTrue(AuditLog::where('empresa_id', $empresa->id)->where('action', 'approval.executed')->exists());

        // Ambiguous write ToolRun blocks retries until reconciled; reconciling as failed frees idempotency_key.
        $ambiguousRun = ToolRun::create([
            'empresa_id' => $empresa->id,
            'agent_id' => $agent->id,
            'tool_id' => $tool->id,
            'tool_name' => $tool->name,
            'idempotency_key' => 'idem-amb-1',
            'payload_hash' => ToolExecutor::hashPayload(['sku' => 'XYZ-9']),
            'input_redacted' => ['sku' => 'XYZ-9'],
            'status' => ToolRun::STATUS_AMBIGUOUS,
            'erro' => 'timeout',
        ]);

        // Cross-tenant reconciliation must fail.
        try {
            app(ToolExecutor::class)->reconcileAmbiguous($ambiguousRun, ToolRun::STATUS_FAILED, $otherUser);
            $this->fail('Cross-tenant reconciliation should throw.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        Livewire::test(IntegrationsManager::class, ['empresa' => $empresa])
            ->assertSee('Execuções Ambíguas')
            ->call('reconcileToolRun', $ambiguousRun->id, ToolRun::STATUS_FAILED)
            ->assertSee('reconciliado como failed');

        $ambiguousRun->refresh();
        $this->assertSame(ToolRun::STATUS_FAILED, $ambiguousRun->status);
        $this->assertNull($ambiguousRun->idempotency_key);
        $this->assertTrue(AuditLog::where('empresa_id', $empresa->id)->where('action', 'tool_run.reconciled')->exists());
    }

    public function test_knowledge_manager_accepts_safe_text_uploads_and_rejects_disallowed_extensions(): void
    {
        [$user, $empresa] = $this->createTenant('KB Upload');
        $base = app(KnowledgeService::class)->createBase($empresa, 'Manuais');

        $this->actingAs($user);

        // Disallowed extension (.php) is rejected.
        $badFile = UploadedFile::fake()->createWithContent('shell.php', '<?php echo 1;');
        Livewire::test(KnowledgeManager::class, ['empresa' => $empresa])
            ->set('docArquivo', $badFile)
            ->call('ingestDocument')
            ->assertHasErrors(['docArquivo']);
        $this->assertSame(0, Document::count());

        // Valid Markdown upload extracts content, defaults title/source_ref and indexes chunks.
        $goodFile = UploadedFile::fake()->createWithContent('politica-garantia.md', "# Garantia\nGarantia total de 12 meses contra defeitos de fabricação.");
        Livewire::test(KnowledgeManager::class, ['empresa' => $empresa])
            ->set('docArquivo', $goodFile)
            ->call('ingestDocument')
            ->assertHasNoErrors()
            ->assertSee('indexado');

        $doc = Document::where('empresa_id', $empresa->id)->firstOrFail();
        $this->assertSame('politica-garantia', $doc->titulo);
        $this->assertSame('politica-garantia.md', $doc->source_ref);
        $this->assertGreaterThan(0, $doc->chunks()->count());

        // Purge expired & delete base work cleanly.
        Livewire::test(KnowledgeManager::class, ['empresa' => $empresa])
            ->call('purgeExpired')
            ->assertSee('Nenhum documento expirado')
            ->call('deleteBase', $base->id)
            ->assertSee('excluída');
        $this->assertSame(0, \App\Models\KnowledgeBase::where('empresa_id', $empresa->id)->count());
    }

    public function test_ux_audit_flows_custom_fields_in_lead_and_chat_cloud_channel_ui_and_operations_tab(): void
    {
        [$owner, $empresa] = $this->createTenant('UX Flows', ['agent_engine_ativo' => true]);
        $owner->forceFill(['is_master_admin' => true])->save();

        // 1. Custom fields visible & editable in LeadDossier and ChatPanel.
        $cfs = app(\App\Services\Templates\CustomFieldService::class);
        $cfs->define($empresa, 'lead', 'tipo_imovel', 'Tipo de imóvel', 'enum', ['compra', 'locacao']);
        $cfs->define($empresa, 'conversation', 'prioridade', 'Prioridade', 'string');

        $lead = Lead::create([
            'empresa_id' => $empresa->id,
            'nome' => 'Lead UX',
            'telefone' => '+5511977776666',
            'telefone_e164' => '+5511977776666',
            'status' => 'novo',
        ]);
        $conv = Conversation::create([
            'empresa_id' => $empresa->id,
            'lead_id' => $lead->id,
            'telefone' => '+5511977776666',
            'telefone_e164' => '+5511977776666',
            'status' => 'active',
        ]);

        $this->actingAs($owner);

        Livewire::test(\App\Livewire\Leads\LeadDossier::class, ['empresa' => $empresa])
            ->call('abrir', $lead->id)
            ->set('customFieldValues.tipo_imovel', 'compra')
            ->call('saveCustomFields')
            ->assertHasNoErrors();
        $this->assertSame('compra', $cfs->allFor($empresa, 'lead', $lead->id)['tipo_imovel']);

        Livewire::test(\App\Livewire\Chat\ChatPanel::class)
            ->call('selectConversation', $conv->id)
            ->set('customFieldValues.prioridade', 'alta')
            ->call('saveCustomFields')
            ->assertHasNoErrors();
        $this->assertSame('alta', $cfs->allFor($empresa, 'conversation', $conv->id)['prioridade']);

        // 2. WhatsApp Cloud API channel creation and removal via UI without calling WuzAPI.
        \Illuminate\Support\Facades\Http::fake(['https://graph.facebook.com/*' => \Illuminate\Support\Facades\Http::response(['display_phone_number' => '+55 11 96666-5555'])]);
        Livewire::test(\App\Livewire\WhatsAppChannels::class, ['empresaId' => $empresa->id])
            ->call('abrirConexaoCloud')
            ->set('nome', 'Meta Oficial')
            ->set('cloudNumero', '+5511966665555')
            ->set('cloudPhoneNumberId', '99887766')
            ->set('cloudAccessToken', 'EAA-test-token')
            ->call('conectarCloud')
            ->assertHasNoErrors()
            ->assertSee('Cloud API Oficial');

        $cloudChannel = \App\Models\WhatsAppChannel::where('empresa_id', $empresa->id)
            ->where('provider', \App\Models\WhatsAppChannel::PROVIDER_CLOUD)
            ->firstOrFail();
        Livewire::test(\App\Livewire\WhatsAppChannels::class, ['empresaId' => $empresa->id])
            ->call('remover', $cloudChannel->id);
        $this->assertDatabaseMissing('whatsapp_channels', ['id' => $cloudChannel->id]);

        // 3. Consolidated /plataforma?tab=operacoes works and billing nav is hidden by default.
        $resp = $this->get('/plataforma?tab=operacoes');
        $resp->assertOk()
            ->assertSee('Status de Automação')
            ->assertDontSee(route('admin.subscriptions.index'))
            ->assertDontSee(route('billing.index'));

        // 4. Tenant /empresa page no longer exposes AI persona or AgentEngine configuration links.
        $this->get('/empresa')
            ->assertOk()
            ->assertDontSee('Motor de Agentes Configuráveis')
            ->assertDontSee('ai_persona');

        // 5. Brand edit & assignment in DomainsManager.
        Livewire::test(\App\Livewire\Platform\DomainsManager::class)
            ->set('brandSlug', 'marca-ux')
            ->set('brandNome', 'Marca UX')
            ->call('createBrand')
            ->assertHasNoErrors();
        $brand = \App\Models\Brand::where('slug', 'marca-ux')->firstOrFail();

        Livewire::test(\App\Livewire\Platform\DomainsManager::class)
            ->call('editBrand', $brand->id)
            ->set('brandNome', 'Marca UX Editada')
            ->set('brandCorPrimaria', '#0ea5e9')
            ->call('createBrand')
            ->set('assignEmpresaId', $empresa->id)
            ->set('assignBrandId', $brand->id)
            ->call('assignBrandToEmpresa')
            ->assertSee('vinculada à marca');

        $this->assertSame('Marca UX Editada', $brand->fresh()->nome);
        $this->assertSame($brand->id, $empresa->fresh()->brand_id);
    }
}
