<?php

namespace Tests\Feature;

use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\EmpresaUser;
use App\Models\Message;
use App\Models\TenantQuota;
use App\Models\UsageRecord;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\AIService;
use App\Services\Agents\AgentService;
use App\Services\Agents\ProspectingAgentAdapter;
use App\Services\Knowledge\KnowledgeService;
use App\Services\Operations\KillSwitchService;
use App\Services\WhatsApp\Contracts\WhatsAppProvider;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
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

        // Outside prospecting nobody is answered by the bot: the job hands the contact to a person.
        $waMock = $this->createMock(WhatsAppService::class);
        $waMock->expects($this->never())->method('sendTextMessage');
        $this->app->instance(WhatsAppService::class, $waMock);

        $tenants = app(\App\Services\Tenancy\TenantContext::class);
        $lockKey = $tenants->runAs($empresa, fn () => $tenants->cacheKey("auto_respond:conv:{$conversation->id}"));
        $heldLock = \Illuminate\Support\Facades\Cache::lock($lockKey, 60);
        $this->assertTrue($heldLock->get());

        try {
            // While the lock is held, a concurrent job must skip cleanly.
            (new \App\Jobs\AutoRespondJob($conversation, 'Oi, tudo bem?', $message->id))->handle(
                app(AIService::class),
                app(WhatsAppService::class),
                app(\App\Services\Prospecting\OutreachService::class),
                $tenants,
            );
        } finally {
            $this->assertSame(0, \App\Models\HandoffCase::count());
            $heldLock->release();
        }

        // Once the lock is released, the job runs.
        (new \App\Jobs\AutoRespondJob($conversation, 'Oi, tudo bem?', $message->id))->handle(
            app(AIService::class),
            app(WhatsAppService::class),
            app(\App\Services\Prospecting\OutreachService::class),
            $tenants,
        );

        $this->assertSame(1, \App\Models\HandoffCase::count());
    }
}
