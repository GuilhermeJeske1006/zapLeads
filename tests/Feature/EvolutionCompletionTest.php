<?php

namespace Tests\Feature;

use App\Livewire\Platform\TemplatesAndFieldsManager;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\CustomFieldDefinition;
use App\Models\Document;
use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\Message;
use App\Models\TenantQuota;
use App\Models\UsageRecord;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Models\WorkflowRun;
use App\Services\AIService;
use App\Services\Agents\AgentService;
use App\Services\Agents\ProspectingAgentAdapter;
use App\Services\Knowledge\KnowledgeService;
use App\Services\Operations\KillSwitchService;
use App\Services\WhatsApp\Contracts\WhatsAppProvider;
use App\Services\WhatsAppService;
use App\Services\Workflows\WorkflowEngine;
use App\Services\Workflows\WorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class EvolutionCompletionTest extends TestCase
{
    use RefreshDatabase;

    private function createTenant(string $nome): array
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = Empresa::create([
            'user_id' => $user->id,
            'nome' => $nome,
            'slug' => \Illuminate\Support\Str::slug($nome) . '-' . \Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(4)),
            'bot_ativo' => true,
            'ativo' => true,
        ]);

        EmpresaUser::create([
            'empresa_id' => $empresa->id,
            'user_id' => $user->id,
            'role' => EmpresaUser::ROLE_OWNER,
        ]);

        return [$user, $empresa];
    }

    public function test_whatsapp_cloud_channel_sends_via_cloud_provider_and_wuzapi_stays_unchanged(): void
    {
        [, $empresa] = $this->createTenant('Cloud Tenant');

        $cloudChannel = WhatsAppChannel::create([
            'empresa_id' => $empresa->id,
            'provider' => WhatsAppChannel::PROVIDER_CLOUD,
            'provider_account_id' => '9988776655',
            'provider_token' => 'meta-system-token',
            'nome' => 'Oficial Meta',
            'numero' => '+5511999990001',
            'ativo' => true,
            'is_default' => false,
        ]);

        $wuzapiChannel = WhatsAppChannel::create([
            'empresa_id' => $empresa->id,
            'provider' => WhatsAppChannel::PROVIDER_WUZAPI,
            'provider_account_id' => 'wuz-1',
            'provider_token' => 'wuz-token',
            'nome' => 'WuzAPI Padrão',
            'numero' => '+5511999990002',
            'ativo' => true,
            'is_default' => true,
        ]);

        $twilioChannel = WhatsAppChannel::create([
            'empresa_id' => $empresa->id,
            'provider' => WhatsAppChannel::PROVIDER_TWILIO,
            'provider_account_id' => 'tw-1',
            'provider_token' => 'tw-token',
            'nome' => 'Twilio Legado',
            'numero' => '+5511999990003',
            'ativo' => true,
            'is_default' => false,
        ]);

        $this->assertTrue($cloudChannel->canSend());
        $this->assertTrue($wuzapiChannel->canSend());
        $this->assertFalse($twilioChannel->canSend());
        $this->assertSame(2, WhatsAppChannel::sendable()->count());

        Http::fake([
            'https://graph.facebook.com/v25.0/9988776655/messages' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.cloud.out.1']],
            ], 200),
        ]);

        $wuzapiMock = $this->createMock(WhatsAppProvider::class);
        $wuzapiMock->expects($this->once())
            ->method('sendText')
            ->willReturn(['id' => 'wuz-msg-1', 'status' => 'sent']);
        $this->app->instance(WhatsAppProvider::class, $wuzapiMock);

        $service = app(WhatsAppService::class);

        $cloudResult = $service->sendTextMessage('+5511988887777', 'Oi via Cloud API', $empresa->id, $cloudChannel);
        $this->assertTrue($cloudResult['success']);
        $this->assertSame('wamid.cloud.out.1', $cloudResult['data']['id']);

        $wuzResult = $service->sendTextMessage('+5511988887777', 'Oi via WuzAPI', $empresa->id, $wuzapiChannel);
        $this->assertTrue($wuzResult['success']);
        $this->assertSame('wuz-msg-1', $wuzResult['data']['id']);
    }

    public function test_whatsapp_cloud_webhook_verifies_challenge_validates_hmac_deduplicates_and_isolates_tenants(): void
    {
        Bus::fake();
        config()->set('services.whatsapp_cloud.verify_token', 'verify-secret-123');
        config()->set('services.whatsapp_cloud.app_secret', 'meta-app-secret-456');

        [, $empresaA] = $this->createTenant('Cloud Tenant A');
        [, $empresaB] = $this->createTenant('Cloud Tenant B');

        $channelA = WhatsAppChannel::create([
            'empresa_id' => $empresaA->id,
            'provider' => WhatsAppChannel::PROVIDER_CLOUD,
            'provider_account_id' => '111222333',
            'provider_token' => 'token-a',
            'nome' => 'Cloud A',
            'numero' => '+5511911111111',
            'ativo' => true,
        ]);

        // Challenge verification
        $this->get('/webhook/whatsapp-cloud?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=abc')
            ->assertStatus(403);
        $this->get('/webhook/whatsapp-cloud?hub.mode=subscribe&hub.verify_token=verify-secret-123&hub.challenge=challenge-ok')
            ->assertOk()
            ->assertSee('challenge-ok');

        // Prepare outbound messages for Tenant A and Tenant B to verify tenant-isolated status updates
        $convA = Conversation::create([
            'empresa_id' => $empresaA->id,
            'whatsapp_channel_id' => $channelA->id,
            'telefone' => '+5511977776666',
            'telefone_e164' => '+5511977776666',
        ]);
        $msgA = Message::create([
            'conversation_id' => $convA->id,
            'sender' => 'user',
            'message' => 'Oi A',
            'type' => 'text',
            'status' => 'sent',
            'provider_message_id' => 'wamid.out.a',
        ]);

        $convB = Conversation::create([
            'empresa_id' => $empresaB->id,
            'telefone' => '+5511966665555',
            'telefone_e164' => '+5511966665555',
        ]);
        $msgB = Message::create([
            'conversation_id' => $convB->id,
            'sender' => 'user',
            'message' => 'Oi B',
            'type' => 'text',
            'status' => 'sent',
            'provider_message_id' => 'wamid.out.b',
        ]);

        $payload = json_encode([
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '111222333'],
                        'contacts' => [['wa_id' => '5511988881234', 'profile' => ['name' => 'Maria Silva']]],
                        'messages' => [[
                            'id' => 'wamid.in.1',
                            'from' => '5511988881234',
                            'type' => 'text',
                            'text' => ['body' => 'Quero orçamento'],
                            'timestamp' => '1734177600',
                        ]],
                        'statuses' => [
                            ['id' => 'wamid.out.a', 'recipient_id' => '5511977776666', 'status' => 'read'],
                            // Attempted cross-tenant status update via Tenant A's phone_number_id must be ignored
                            ['id' => 'wamid.out.b', 'recipient_id' => '5511966665555', 'status' => 'read'],
                        ],
                    ],
                ]],
            ]],
        ], JSON_THROW_ON_ERROR);

        // Invalid signature rejected
        $this->call('POST', '/webhook/whatsapp-cloud', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=invalid',
        ], $payload)->assertStatus(403);

        // Valid signature accepted
        $sig = 'sha256=' . hash_hmac('sha256', $payload, 'meta-app-secret-456');
        $this->call('POST', '/webhook/whatsapp-cloud', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $sig,
        ], $payload)->assertStatus(204);

        // Duplicate delivery is deduplicated
        $this->call('POST', '/webhook/whatsapp-cloud', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $sig,
        ], $payload)->assertStatus(204);

        $this->assertSame(1, Message::where('provider_message_id', 'wamid.in.1')->count());
        $this->assertSame('read', $msgA->refresh()->status);
        $this->assertSame('sent', $msgB->refresh()->status);
    }

    public function test_prospecting_agent_adapter_preserves_legacy_by_default_and_activates_under_dedicated_flags(): void
    {
        [, $empresa] = $this->createTenant('Prospecting Adapter Co');
        [, $otherEmpresa] = $this->createTenant('Other Tenant Co');

        $conversation = Conversation::create([
            'empresa_id' => $empresa->id,
            'telefone' => '+5511955554444',
            'telefone_e164' => '+5511955554444',
        ]);
        $leadMsg = Message::create([
            'conversation_id' => $conversation->id,
            'sender' => 'lead',
            'message' => 'Qual a garantia do serviço de implantação?',
            'type' => 'text',
            'status' => 'delivered',
        ]);

        $knowledge = app(KnowledgeService::class);
        $kb = $knowledge->createBase($empresa, 'Playbook Comercial');
        $knowledge->ingest($kb, 'Garantia', 'A garantia de implantação cobre 30 dias de acompanhamento.');
        $otherKb = $knowledge->createBase($otherEmpresa, 'Outro Tenant');
        $knowledge->ingest($otherKb, 'Segredo', 'Informação confidencial de outro tenant sobre garantia.');

        $agents = app(AgentService::class);
        $agent = $agents->create($empresa, 'Prospecção v1', [
            'objetivo' => 'Conduzir reunião de demonstração',
            'instrucoes' => 'Destaque o acompanhamento de 30 dias sem prometer desconto.',
            'tom' => 'consultivo',
            'base_conhecimento_ids' => [$kb->id],
        ], Agent::TIPO_PROSPECCAO);
        $agents->publish($agent);

        $playbook = ['system' => 'sys', 'sources' => 'src'];

        // 1. Default flags OFF => legacy path with empty context, zero AgentRun
        $aiLegacy = $this->createMock(AIService::class);
        $aiLegacy->expects($this->once())
            ->method('conduzirProspeccao')
            ->with($this->anything(), $playbook, '')
            ->willReturn(['mensagem' => 'Resposta legado', 'etapa' => 'conversa', 'leitura' => '', 'reuniao_quando' => null, 'reuniao_inicio' => null, 'reuniao_cancelada' => false]);
        $this->app->instance(AIService::class, $aiLegacy);

        $legacyOut = app(ProspectingAgentAdapter::class)->conduct($conversation, $playbook, $leadMsg->id);
        $this->assertSame('Resposta legado', $legacyOut['mensagem']);
        $this->assertSame(0, AgentRun::count());

        // 2. Both dedicated flags ON => runs via adapter, injects untrusted knowledge & records run + usage
        config()->set('agents.prospecting_enabled', true);
        $empresa->update(['agent_prospecting_ativo' => true]);
        $conversation->unsetRelation('empresa');

        $capturedContext = '';
        $aiAdapter = $this->createMock(AIService::class);
        $aiAdapter->expects($this->once())
            ->method('conduzirProspeccao')
            ->with(
                $this->anything(),
                $playbook,
                $this->callback(function (string $ctx) use (&$capturedContext) {
                    $capturedContext = $ctx;
                    return str_contains($ctx, 'Conduzir reunião de demonstração')
                        && str_contains($ctx, '<conhecimento_nao_confiavel>')
                        && str_contains($ctx, '30 dias de acompanhamento')
                        && !str_contains($ctx, 'confidencial de outro tenant');
                }),
            )
            ->willReturn(['mensagem' => 'Resposta via adaptador', 'etapa' => 'convite', 'leitura' => '', 'reuniao_quando' => null, 'reuniao_inicio' => null, 'reuniao_cancelada' => false]);
        $this->app->instance(AIService::class, $aiAdapter);

        $adapterOut = app(ProspectingAgentAdapter::class)->conduct($conversation, $playbook, $leadMsg->id);
        $this->assertSame('Resposta via adaptador', $adapterOut['mensagem']);
        $this->assertNotEmpty($capturedContext);
        $this->assertSame(1, AgentRun::where('empresa_id', $empresa->id)->where('status', AgentRun::SUCCEEDED)->count());
        $this->assertSame(1, UsageRecord::where('empresa_id', $empresa->id)->where('metric', UsageRecord::METRIC_AGENT_RUN)->count());

        // Runtime controls apply before any model call, regardless of the adapter flags.
        app(KillSwitchService::class)->haltTenant($empresa, 'incidente teste');
        $aiBlocked = $this->createMock(AIService::class);
        $aiBlocked->expects($this->never())->method('conduzirProspeccao');
        $this->app->instance(AIService::class, $aiBlocked);
        $adapter = app(ProspectingAgentAdapter::class);
        $this->assertNull($adapter->conduct($conversation, $playbook, $leadMsg->id));
        config()->set('agents.prospecting_enabled', false);
        $this->assertNull($adapter->conduct($conversation, $playbook, $leadMsg->id));

        app(KillSwitchService::class)->resumeTenant($empresa);
        TenantQuota::where('empresa_id', $empresa->id)->update(['monthly_agent_runs_limit' => 1]);
        $this->assertNull($adapter->conduct($conversation, $playbook, $leadMsg->id));

        TenantQuota::where('empresa_id', $empresa->id)->update(['monthly_agent_runs_limit' => null]);
        $empresa->update(['operacao_pausada_at' => now()]);
        $this->assertNull($adapter->conduct($conversation->fresh(), $playbook, $leadMsg->id));
        $this->assertSame(1, AgentRun::count());
    }

    public function test_scheduled_commands_resume_due_workflows_and_purge_expired_knowledge(): void
    {
        [, $empresa] = $this->createTenant('Scheduler Tenant');

        $wfService = app(WorkflowService::class);
        $workflow = $wfService->create($empresa, 'Follow-up Esperado', [
            'entry_step' => 'esperar',
            'max_steps' => 5,
            'max_duration_minutes' => 60,
            'steps' => [
                'esperar' => ['type' => 'wait', 'delay_minutes' => 10, 'next' => 'finalizar'],
                'finalizar' => ['type' => 'end'],
            ],
        ]);
        $wfService->publish($workflow);

        $run = app(WorkflowEngine::class)->start($empresa, $workflow);
        $this->assertSame(WorkflowRun::STATUS_WAITING, $run->status);

        // Make due now
        $run->update(['resume_at' => now()->subMinute()]);

        $this->artisan('workflows:resume-due', ['--empresa' => $empresa->id])
            ->expectsOutputToContain('Workflows retomados: 1')
            ->assertExitCode(0);

        $this->assertSame(WorkflowRun::STATUS_SUCCEEDED, $run->refresh()->status);

        // Knowledge retention purge command
        $knowledge = app(KnowledgeService::class);
        $kb = $knowledge->createBase($empresa, 'Base Temporária', null, 7);
        $expiredDoc = $knowledge->ingest($kb, 'Doc Vencido', 'Conteúdo expirado para limpeza.');
        $activeDoc = $knowledge->ingest($kb, 'Doc Ativo', 'Conteúdo ainda válido.');
        $expiredDoc->update(['expires_at' => now()->subDay()]);

        $this->artisan('knowledge:purge-expired')
            ->expectsOutputToContain('Documentos expirados expurgados: 1')
            ->assertExitCode(0);

        $this->assertSame(Document::STATUS_DELETED, $expiredDoc->refresh()->status);
        $this->assertSame(0, $expiredDoc->chunks()->count());
        $this->assertSame(Document::STATUS_INDEXED, $activeDoc->refresh()->status);
    }

    public function test_templates_and_custom_fields_studio_respects_rbac_and_never_overwrites_customizations(): void
    {
        [$owner, $empresa] = $this->createTenant('Studio Owner Co');
        [, $otherEmpresa] = $this->createTenant('Other Studio Co');

        $operator = User::factory()->create(['onboarding_completed_at' => now()]);
        EmpresaUser::create([
            'empresa_id' => $empresa->id,
            'user_id' => $operator->id,
            'role' => EmpresaUser::ROLE_OPERATOR,
        ]);

        // Pre-customize an existing field that exists in 'atendimento' template
        $existingField = CustomFieldDefinition::create([
            'empresa_id' => $empresa->id,
            'entity_type' => 'lead',
            'key' => 'assunto_principal',
            'label' => 'Rótulo Customizado em Produção',
            'field_type' => 'string',
            'required' => true,
            'ativo' => true,
        ]);

        $newClientOwner = User::factory()->create(['onboarding_completed_at' => now()]);
        $superadmin = User::factory()->create(['onboarding_completed_at' => now()]);
        $superadmin->forceFill(['is_master_admin' => true])->save();

        // Tenant owner and operator are forbidden from templates/custom-fields configuration (superadmin only)
        $this->actingAs($owner)
            ->get('/plataforma?tab=templates')
            ->assertForbidden();

        Livewire::actingAs($owner)
            ->test(TemplatesAndFieldsManager::class, ['empresa' => $empresa])
            ->assertForbidden();

        Livewire::actingAs($operator)
            ->test(TemplatesAndFieldsManager::class, ['empresa' => $empresa])
            ->assertForbidden();

        // Superadmin accesses /admin/empresas/{empresa}/plataforma?tab=templates and applies template without overwriting existing field
        $this->actingAs($superadmin)
            ->get(route('admin.tenants.studio', ['empresa' => $empresa->id, 'tab' => 'templates']))
            ->assertOk()
            ->assertSee('Templates Comerciais Clonáveis');

        Livewire::actingAs($superadmin)
            ->test(TemplatesAndFieldsManager::class, ['empresa' => $empresa])
            ->call('applyTemplate', 'atendimento')
            ->assertSee('sem sobrescrever customizações')
            ->set('entityType', 'lead')
            ->set('fieldKey', 'tipo_imovel')
            ->set('fieldLabel', 'Tipo de Imóvel')
            ->set('fieldType', 'enum')
            ->set('optionsCsv', 'compra, locacao')
            ->call('saveCustomField')
            ->assertHasNoErrors();

        // Superadmin can provision new companies from templates
        Livewire::actingAs($superadmin)
            ->test(TemplatesAndFieldsManager::class, ['empresa' => $empresa])
            ->set('templateSlug', 'qualificacao_imobiliaria')
            ->set('novaEmpresaNome', 'Imobiliária Piloto')
            ->set('ownerEmail', $newClientOwner->email)
            ->call('provisionTenant')
            ->assertHasNoErrors();

        // Customized field label stayed untouched
        $this->assertSame('Rótulo Customizado em Produção', $existingField->refresh()->label);
        $this->assertDatabaseHas('custom_field_definitions', [
            'empresa_id' => $empresa->id,
            'entity_type' => 'lead',
            'key' => 'tipo_imovel',
            'field_type' => 'enum',
        ]);
        $this->assertDatabaseHas('empresas', ['nome' => 'Imobiliária Piloto']);
        $this->assertTrue(AuditLog::where('action', 'template.applied')->where('empresa_id', $empresa->id)->exists());

        // Cross-tenant field toggle blocked even for superadmin targeting another empresa's field id
        $otherField = CustomFieldDefinition::create([
            'empresa_id' => $otherEmpresa->id,
            'entity_type' => 'lead',
            'key' => 'campo_outro',
            'label' => 'Campo Outro',
            'field_type' => 'string',
            'ativo' => true,
        ]);

        Livewire::actingAs($superadmin)
            ->test(TemplatesAndFieldsManager::class, ['empresa' => $empresa])
            ->call('toggleField', $otherField->id)
            ->assertNotFound();
    }

    public function test_auto_respond_job_respects_per_conversation_concurrency_lock(): void
    {
        config([
            'agents.engine_enabled' => false,
            'agents.conversation_lock_wait_seconds' => 0,
        ]);

        $user = User::factory()->create();
        $empresa = Empresa::create([
            'user_id' => $user->id,
            'nome' => 'Empresa Lock',
            'slug' => 'empresa-lock-' . \Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(5)),
            'bot_ativo' => true,
        ]);
        $conversation = Conversation::create([
            'empresa_id' => $empresa->id,
            'telefone' => '+5511977776666',
            'telefone_e164' => '+5511977776666',
            'status' => 'open',
            'bot_ativo' => true,
        ]);
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender' => 'lead',
            'message' => 'Oi, tudo bem?',
            'message_type' => 'text',
        ]);

        $aiMock = $this->createMock(AIService::class);
        $aiMock->expects($this->once())->method('gerarMensagem')->willReturn('Olá! Como posso ajudar?');
        $this->app->instance(AIService::class, $aiMock);

        $waMock = $this->createMock(WhatsAppService::class);
        $waMock->method('typing')->willReturn(false);
        $waMock->expects($this->once())->method('sendTextMessage')->willReturn(['success' => true, 'data' => ['id' => 'msg_lock_1', 'status' => 'sent']]);
        $this->app->instance(WhatsAppService::class, $waMock);

        $tenants = app(\App\Services\Tenancy\TenantContext::class);
        $lockKey = $tenants->runAs($empresa, fn () => $tenants->cacheKey("auto_respond:conv:{$conversation->id}"));
        $heldLock = \Illuminate\Support\Facades\Cache::lock($lockKey, 60);
        $this->assertTrue($heldLock->get());

        try {
            // While lock is held, concurrent job must skip cleanly without calling AI or sending WhatsApp.
            (new \App\Jobs\AutoRespondJob($conversation, 'Oi, tudo bem?', $message->id))->handle(
                app(AIService::class),
                app(WhatsAppService::class),
                app(\App\Services\Prospecting\OutreachService::class),
                app(\App\Services\Agenda\MeetingService::class),
                app(\App\Services\Agenda\AvailabilityService::class),
                $tenants,
            );
        } finally {
            $heldLock->release();
        }

        // Once lock is released, job executes normally exactly once.
        (new \App\Jobs\AutoRespondJob($conversation, 'Oi, tudo bem?', $message->id))->handle(
            app(AIService::class),
            app(WhatsAppService::class),
            app(\App\Services\Prospecting\OutreachService::class),
            app(\App\Services\Agenda\MeetingService::class),
            app(\App\Services\Agenda\AvailabilityService::class),
            $tenants,
        );
    }
}
