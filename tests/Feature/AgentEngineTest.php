<?php

namespace Tests\Feature;

use Anthropic\Client as AnthropicClient;
use App\Jobs\AutoRespondJob;
use App\Livewire\Chat\ChatPanel;
use App\Livewire\WhatsAppChannels;
use App\Models\AgencyProject;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\AgentVersion;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\OutreachDraft;
use App\Models\Produto;
use App\Models\TenantQuota;
use App\Models\UsageRecord;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\Agency\ProjectDeployment;
use App\Services\Agents\AgentConfig;
use App\Services\Agents\AgentEngine;
use App\Services\Agents\AgentService;
use App\Services\Autopilot\OperationHealth;
use App\Services\InboundMessageService;
use App\Services\Operations\KillSwitchService;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class AgentEngineTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $sent = [];

    public function test_legacy_bot_runs_by_default_and_when_global_kill_switch_is_off(): void
    {
        $this->fakeWuzapi();
        $this->fakeClaude([
            $this->answer('Resposta legada 1'),
            $this->answer('Resposta legada 2'),
        ]);

        [$empresa, $conversation] = $this->customerConversation();
        $service = app(AgentService::class);
        $agent = $service->create($empresa, 'Suporte', ['instrucoes' => 'Instruções customizadas de suporte.']);
        $service->publish($agent);

        // Flags off: legacy bot responds.
        config(['agents.engine_enabled' => false]);
        AutoRespondJob::dispatchSync($conversation, 'Oi');

        // Per-tenant flag on, global kill switch still off: legacy bot still responds.
        $empresa->update(['agent_engine_ativo' => true]);
        AutoRespondJob::dispatchSync($conversation->fresh(), 'Tudo bem?');

        $this->assertSame(0, AgentRun::count());
        $this->assertCount(2, $this->sent);
        $this->assertStringNotContainsString('Instruções customizadas de suporte.', $this->sentBody(0)['system']);
        $this->assertStringNotContainsString('Instruções customizadas de suporte.', $this->sentBody(1)['system']);
    }

    public function test_exhausted_monthly_cost_quota_blocks_legacy_ai_even_with_the_engine_off(): void
    {
        config(['agents.engine_enabled' => false]);
        $this->fakeClaude([$this->answer('Resposta legada')]);
        [$empresa, $conversation] = $this->customerConversation();
        TenantQuota::create(['empresa_id' => $empresa->id, 'monthly_cost_usd_limit' => 0]);

        $answer = app(AgentEngine::class)->reply($conversation, 'Oi');

        $this->assertCount(0, $this->sent);
        $this->assertTrue($answer['handoff']);
        $this->assertDatabaseHas('audit_logs', ['empresa_id' => $empresa->id, 'action' => 'agent.reply_blocked']);
    }

    public function test_suspending_agent_runtime_blocks_legacy_ai(): void
    {
        config(['agents.engine_enabled' => true]);
        $this->fakeClaude([$this->answer('Resposta legada')]);
        [$empresa, $conversation] = $this->customerConversation(['agent_engine_ativo' => true]);
        app(KillSwitchService::class)->haltTenant($empresa, 'Suspensão de teste');

        $answer = app(AgentEngine::class)->reply($conversation, 'Oi');

        $this->assertCount(0, $this->sent);
        $this->assertTrue($answer['handoff']);
    }

    public function test_monthly_budget_reserves_the_request_before_sending_it(): void
    {
        config(['agents.engine_enabled' => false]);
        $this->fakeClaude([$this->answer('A chamada não deve ocorrer.')]);
        [$empresa, $conversation] = $this->customerConversation();
        TenantQuota::create(['empresa_id' => $empresa->id, 'monthly_cost_usd_limit' => 0.0005]);

        $answer = app(AgentEngine::class)->reply($conversation, 'Oi');

        $this->assertSame('blocked', $answer['engine']);
        $this->assertCount(0, $this->sent);
        $this->assertDatabaseCount('api_usages', 0);
        $this->assertDatabaseCount('api_budget_reservations', 0);
    }

    public function test_daily_budget_denial_does_not_try_a_second_model(): void
    {
        config(['agents.engine_enabled' => true]);
        $this->fakeClaude([]);
        [$empresa, $conversation] = $this->customerConversation([
            'agent_engine_ativo' => true,
            'piloto_ativo' => true,
            'piloto_atendimento_dia_usd' => 0,
        ]);
        $service = app(AgentService::class);
        $agent = $service->create($empresa, 'Atendimento', ['instrucoes' => 'Atenda com clareza.']);
        $service->publish($agent);

        $answer = app(AgentEngine::class)->reply($conversation, 'Oi');

        $this->assertCount(0, $this->sent);
        $this->assertSame('blocked', $answer['engine']);
        $this->assertTrue($answer['handoff']);
        $this->assertSame('daily_budget_denied', AgentRun::sole()->erro);
        $this->assertDatabaseCount('api_usages', 0);
        $this->assertDatabaseMissing('usage_records', ['metric' => UsageRecord::METRIC_LEGACY_REPLY]);
    }

    public function test_sandbox_pilot_webhook_reaches_chat_panel_delivers_and_sends_once(): void
    {
        config(['agents.engine_enabled' => true]);
        $this->fakeWuzapi();
        $this->fakeClaude([$this->answer(['mensagem' => 'Retorno do agente sandbox.', 'precisa_humano' => false])]);
        [$empresa, $conversation] = $this->customerConversation(['bot_ativo' => false]);
        $channel = $conversation->whatsappChannel;
        $channel->update(['webhook_hmac_key' => 'hmac-key', 'status' => 'ready']);
        $service = app(AgentService::class);
        $agent = $service->create($empresa, 'Atendimento', ['instrucoes' => 'Atenda com clareza.']);
        $version = $service->publish($agent);
        $operator = User::factory()->create();
        $operator->forceFill(['is_master_admin' => true])->save();
        $deployment = app(ProjectDeployment::class);
        $project = $deployment->start($empresa, $operator);
        $deployment->advance($empresa, $operator, AgencyProject::DRAFT);
        $deployment->advance($empresa, $operator, AgencyProject::REVIEW, $version->id, $deployment->fingerprint($version));
        $deployment->advance($empresa, $operator, AgencyProject::TESTED);
        $health = app(OperationHealth::class);
        foreach (['scheduler', 'self-test', ...array_map(fn ($queue) => "worker:{$queue}", config('operations.heartbeat_queues'))] as $name) {
            $health->beat($name);
        }
        $deployment->advance($empresa, $operator, AgencyProject::READY, channelId: $channel->id,
            phone: $conversation->telefone, operationalChecks: true);

        $sender = ltrim($conversation->telefone, '+') . '@s.whatsapp.net';
        $body = json_encode(['userID' => $channel->provider_account_id, 'type' => 'Message', 'event' => [
            'Info' => [
                'ID' => '3EB0AGENCY', 'Chat' => $sender, 'Sender' => $sender,
                'IsFromMe' => false, 'IsGroup' => false, 'PushName' => 'Cliente Sandbox', 'Timestamp' => now()->toIso8601String(),
            ],
            'Message' => ['conversation' => 'Pergunta do sandbox'],
        ]], JSON_THROW_ON_ERROR);
        for ($delivery = 0; $delivery < 2; $delivery++) {
            $this->call('POST', '/webhook/wuzapi', server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HMAC_SIGNATURE' => hash_hmac('sha256', $body, 'hmac-key'),
            ], content: $body)->assertSuccessful();
        }

        $inbound = $conversation->messages()->where('sender', 'lead')->sole();
        AutoRespondJob::dispatchSync($conversation->fresh(), $inbound->message, $inbound->id);

        $this->assertSame($agent->id, $conversation->fresh()->agent_id);
        $this->assertSame($agent->id, AgentRun::sole()->agent_id);
        $this->assertSame(1, $this->sentTextCount());
        $this->assertCount(1, $this->sent);
        Livewire::actingAs($empresa->user)->test(ChatPanel::class)
            ->call('selectConversation', $conversation->id)
            ->assertSee('Pergunta do sandbox')
            ->assertSee('Retorno do agente sandbox.');

        $reply = $conversation->messages()->where('reply_to_message_id', $inbound->id)->sole();
        $receipt = json_encode(['userID' => $channel->provider_account_id, 'type' => 'ReadReceipt', 'state' => 'Delivered', 'event' => [
            'Chat' => $sender, 'Sender' => $sender, 'IsFromMe' => false, 'MessageIDs' => [$reply->provider_message_id],
            'Timestamp' => now()->toIso8601String(), 'Type' => '',
        ]], JSON_THROW_ON_ERROR);
        $this->call('POST', '/webhook/wuzapi', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HMAC_SIGNATURE' => hash_hmac('sha256', $receipt, 'hmac-key'),
        ], content: $receipt)->assertNoContent();
        $this->assertSame('delivered', $reply->fresh()->status);
        $deployment->advance($empresa, $operator, AgencyProject::PILOT, operationalChecks: true);
        $this->assertSame(AgencyProject::ACTIVE, $project->fresh()->status);
    }

    public function test_configured_agent_answers_non_prospect_uses_config_and_records_run(): void
    {
        config(['agents.engine_enabled' => true]);
        $this->fakeWuzapi();
        $this->fakeClaude([$this->answer(['mensagem' => 'Olá! Temos o Plano Pro disponível no catálogo.', 'precisa_humano' => false])]);

        [$empresa, $conversation] = $this->customerConversation(['agent_engine_ativo' => true, 'slug' => 'loja-demo']);
        Produto::create(['empresa_id' => $empresa->id, 'nome' => 'Plano Pro', 'preco' => 199.90, 'ativo' => true]);

        $service = app(AgentService::class);
        $agent = $service->create($empresa, 'Consultor', [
            'objetivo' => 'Ajudar clientes a escolher um plano.',
            'instrucoes' => 'Seja direto e cite o catálogo quando perguntarem de planos.',
            'tom' => 'cordial e objetivo',
            'tier' => 'fast',
            'max_caracteres' => 180,
            'catalogo' => true,
            'handoff' => true,
        ]);
        $version = $service->publish($agent);

        $inbound = $conversation->messages()->create(['sender' => 'lead', 'message' => 'Quais planos vocês têm?', 'type' => 'text', 'status' => 'delivered']);
        AutoRespondJob::dispatchSync($conversation, 'Quais planos vocês têm?', $inbound->id);

        $body = $this->sentBody();
        $this->assertSame('claude-haiku-4-5-20251001', $body['model']);
        $this->assertArrayNotHasKey('effort', $body['output_config']);
        $this->assertStringContainsString('Ajudar clientes a escolher um plano.', $body['system']);
        $this->assertStringContainsString('Seja direto e cite o catálogo', $body['system']);
        $this->assertStringContainsString('cordial e objetivo', $body['system']);
        $this->assertStringContainsString('Plano Pro', $body['system']);
        $this->assertStringContainsString('máximo 180 caracteres', $body['messages'][0]['content']);

        $run = AgentRun::firstOrFail();
        $this->assertSame($empresa->id, $run->empresa_id);
        $this->assertSame($agent->id, $run->agent_id);
        $this->assertSame($version->id, $run->agent_version_id);
        $this->assertSame($conversation->id, $run->conversation_id);
        $this->assertSame($inbound->id, $run->message_id);
        $this->assertSame('succeeded', $run->status);
        $this->assertFalse($run->handoff);
        $this->assertNotEmpty($run->correlation_id);

        $reply = $conversation->messages()->where('sender', 'user')->firstOrFail();
        $this->assertSame('Olá! Temos o Plano Pro disponível no catálogo.', $reply->message);
        $this->assertSame('reply', $reply->automation_purpose);
        $this->assertSame(1, $this->sentTextCount());
    }

    public function test_an_agent_left_without_a_reply_falls_back_to_the_legacy_bot(): void
    {
        config(['agents.engine_enabled' => true]);
        $this->fakeWuzapi();
        $this->fakeClaude([
            $this->answer(['mensagem' => '', 'precisa_humano' => false]),
            $this->answer('Resposta legada'),
        ]);

        [$empresa, $conversation] = $this->customerConversation(['agent_engine_ativo' => true]);
        $service = app(AgentService::class);
        $service->publish($service->create($empresa, 'Suporte', ['instrucoes' => 'Ajude.', 'handoff' => false]));

        AutoRespondJob::dispatchSync($conversation, 'Oi');

        $this->assertSame('fallback', AgentRun::firstOrFail()->status);
        $this->assertSame('Resposta legada', $conversation->messages()->where('sender', 'user')->firstOrFail()->message);
    }

    public function test_prospecting_conversation_keeps_legacy_flow_even_with_agent_engine_on(): void
    {
        config(['agents.engine_enabled' => true]);
        $this->fakeWuzapi();
        $this->fakeClaude([$this->answer([
            'leitura' => 'Curioso.',
            'etapa' => 'descoberta',
            'mensagem' => 'Como vocês organizam os agendamentos hoje?',
            'reuniao_quando' => null,
            'reuniao_inicio' => null,
            'reuniao_cancelada' => false,
            'material_id' => null,
            'retorno' => ['acao' => 'nenhuma', 'quando' => null, 'outro_contato' => false, 'telefone' => null, 'nome' => null],
        ])]);

        [$empresa, $conversation] = $this->customerConversation(['agent_engine_ativo' => true]);
        $lead = Lead::create(['empresa_id' => $empresa->id, 'nome' => 'Studio Bella', 'telefone' => $conversation->telefone]);
        OutreachDraft::create([
            'empresa_id' => $empresa->id, 'lead_id' => $lead->id, 'status' => 'sent', 'etapa' => 0,
            'texto_final' => 'Oi! Tudo bem?',
        ]);

        $service = app(AgentService::class);
        $agent = $service->create($empresa, 'Atendimento', ['instrucoes' => 'INSTRUCAO_NAO_USADA_EM_PROSPECCAO']);
        $service->publish($agent);

        $conversation->messages()->create(['sender' => 'lead', 'message' => 'Me explica melhor', 'type' => 'text', 'status' => 'delivered']);
        AutoRespondJob::dispatchSync($conversation->fresh(), 'Me explica melhor');

        $this->assertSame(0, AgentRun::count());
        $this->assertStringContainsString('CONTEXTO DE PROSPECÇÃO', $this->sentBody()['system']);
        $this->assertStringNotContainsString('INSTRUCAO_NAO_USADA_EM_PROSPECCAO', $this->sentBody()['system']);
    }

    public function test_company_persona_is_sent_once_in_legacy_and_cloned_agent_prompts(): void
    {
        $persona = 'Use frases bem curtas.';
        $this->fakeClaude([
            $this->answer('Resposta legada'),
            $this->answer(['mensagem' => 'Resposta do agente', 'precisa_humano' => false]),
        ]);
        [$empresa, $conversation] = $this->customerConversation(['ai_persona' => $persona]);
        config(['agents.engine_enabled' => false]);
        AutoRespondJob::dispatchSync($conversation, 'Oi');
        $this->assertSame(1, substr_count($this->sentBody(0)['system'], $persona));

        config(['agents.engine_enabled' => true]);
        $empresa->update(['agent_engine_ativo' => true]);
        $service = app(AgentService::class);
        $service->publish($service->create($empresa, 'Atendimento', ['instrucoes' => $persona]));
        app(AgentEngine::class)->reply($conversation->fresh(), 'Tudo bem?');
        $this->assertSame(1, substr_count($this->sentBody(1)['system'], $persona));
    }

    public function test_versioning_is_immutable_and_rollback_is_reversible(): void
    {
        config(['agents.engine_enabled' => true]);
        $this->fakeClaude([
            $this->answer(['mensagem' => 'Resposta v1', 'precisa_humano' => false]),
            $this->answer(['mensagem' => 'Resposta v2', 'precisa_humano' => false]),
            $this->answer(['mensagem' => 'Resposta v1 de novo', 'precisa_humano' => false]),
        ]);

        [$empresa, $conversation] = $this->customerConversation(['agent_engine_ativo' => true]);
        $service = app(AgentService::class);

        $agent = $service->create($empresa, 'Atendimento', ['instrucoes' => 'Instrução V1']);
        $v1 = $service->publish($agent);

        // Published version is immutable.
        try {
            $v1->update(['config' => ['instrucoes' => 'Alteração ilegal']]);
            $this->fail('Expected LogicException when mutating a published version.');
        } catch (LogicException) {
            $this->assertSame('Instrução V1', $v1->fresh()->config['instrucoes']);
        }

        // Run against v1.
        $engine = app(AgentEngine::class);
        $engine->reply($conversation, 'Oi');
        $this->assertStringContainsString('Instrução V1', $this->sentBody(0)['system']);

        // Create and publish v2 -> v1 is archived.
        $service->saveDraft($agent, ['instrucoes' => 'Instrução V2']);
        $v2 = $service->publish($agent);
        $this->assertSame(AgentVersion::ARCHIVED, $v1->fresh()->status);
        $this->assertSame(AgentVersion::PUBLISHED, $v2->status);

        $engine->reply($conversation, 'Oi');
        $this->assertStringContainsString('Instrução V2', $this->sentBody(1)['system']);

        // Rollback to v1 -> v2 archived, v1 live again.
        $restored = $service->rollback($agent, 1);
        $this->assertSame($v1->id, $restored->id);
        $this->assertSame(AgentVersion::PUBLISHED, $v1->fresh()->status);
        $this->assertSame(AgentVersion::ARCHIVED, $v2->fresh()->status);

        $engine->reply($conversation, 'Oi');
        $this->assertStringContainsString('Instrução V1', $this->sentBody(2)['system']);
        $this->assertSame([$v1->id, $v2->id, $v1->id], AgentRun::orderBy('id')->pluck('agent_version_id')->all());
    }

    public function test_failure_falls_back_to_legacy_without_duplicate_sending(): void
    {
        config(['agents.engine_enabled' => true]);
        $this->fakeWuzapi();
        $this->fakeClaude([
            new Response(500, [], 'provider error'),
            $this->answer('Resposta de fallback legado'),
        ]);

        [$empresa, $conversation] = $this->customerConversation(['agent_engine_ativo' => true]);
        $service = app(AgentService::class);
        $agent = $service->create($empresa, 'Atendimento', ['instrucoes' => 'Instrução custom']);
        $service->publish($agent);

        AutoRespondJob::dispatchSync($conversation, 'Preciso de ajuda');

        $run = AgentRun::firstOrFail();
        $this->assertSame('fallback', $run->status);
        $this->assertSame('no_answer', $run->erro);

        $sentMessages = $conversation->messages()->where('sender', 'user')->get();
        $this->assertCount(1, $sentMessages);
        $this->assertSame('Resposta de fallback legado', $sentMessages[0]->message);
        $this->assertSame(1, $this->sentTextCount());
        $fallbackUsage = UsageRecord::where('metric', UsageRecord::METRIC_LEGACY_REPLY)->sole();
        $this->assertSame($run->correlation_id, $fallbackUsage->correlation_id);
        $this->assertSame('no_answer', $fallbackUsage->metadata['fallback_reason']);
        $this->assertGreaterThan(0, $fallbackUsage->total_cost_usd);
    }

    public function test_handoff_pauses_bot_after_sending_handover_message(): void
    {
        config(['agents.engine_enabled' => true]);
        $this->fakeWuzapi();
        $this->fakeClaude([
            $this->answer(['mensagem' => 'Vou chamar alguém da equipe para continuar com você.', 'precisa_humano' => true]),
        ]);

        [$empresa, $conversation] = $this->customerConversation(['agent_engine_ativo' => true]);
        $service = app(AgentService::class);
        $agent = $service->create($empresa, 'Atendimento', ['instrucoes' => 'Passe para humano se pedir desconto.', 'handoff' => true]);
        $service->publish($agent);

        AutoRespondJob::dispatchSync($conversation, 'Quero falar com o gerente');

        $conversation->refresh();
        $this->assertSame('awaiting_human', $conversation->automation_mode);
        $this->assertNotNull($conversation->human_requested_at);
        $this->assertFalse($conversation->botMayReply());

        $run = AgentRun::firstOrFail();
        $this->assertTrue($run->handoff);
        $this->assertSame('succeeded', $run->status);

        $msg = $conversation->messages()->where('sender', 'user')->firstOrFail();
        $this->assertSame('handover', $msg->automation_purpose);
        $this->assertSame(1, $this->sentTextCount());

        // Next inbound message must NOT be answered automatically while waiting for human.
        AutoRespondJob::dispatchSync($conversation, 'Alô?');
        $this->assertSame(1, AgentRun::count());
        $this->assertSame(1, $this->sentTextCount());
    }

    public function test_reply_over_max_caracteres_retries_once_and_hands_over_if_still_too_long(): void
    {
        config(['agents.engine_enabled' => true]);
        $this->fakeClaude([
            $this->answer(['mensagem' => str_repeat('a', 150), 'precisa_humano' => false]),
            $this->answer(['mensagem' => str_repeat('b', 150), 'precisa_humano' => false]),
        ]);

        [$empresa, $conversation] = $this->customerConversation(['agent_engine_ativo' => true]);
        $service = app(AgentService::class);
        $agent = $service->create($empresa, 'Atendimento', ['instrucoes' => 'Responda curto.', 'max_caracteres' => 100, 'handoff' => true]);
        $service->publish($agent);

        $result = app(AgentEngine::class)->reply($conversation, 'Explica tudo');

        $this->assertSame('', $result['mensagem']);
        $this->assertTrue($result['handoff']);
        $this->assertCount(2, $this->sent);
        $this->assertStringContainsString('passou de 100 caracteres', $this->sentBody(1)['messages'][0]['content']);
        $this->assertSame('too_long', AgentRun::firstOrFail()->erro);
    }

    public function test_agent_resolution_is_strictly_tenant_isolated(): void
    {
        config(['agents.engine_enabled' => true]);
        $this->fakeClaude([$this->answer('Fallback legado tenant B')]);

        [$empresaA] = $this->customerConversation(['agent_engine_ativo' => true]);
        [$empresaB, $convB] = $this->customerConversation(['agent_engine_ativo' => true]);

        $service = app(AgentService::class);
        $agentA = $service->create($empresaA, 'Agente A', ['instrucoes' => 'SEGREDO_TENANT_A']);
        $versionA = $service->publish($agentA);

        // Even if someone tampered with an agent in B pointing at A's published_version_id, publishedVersion() rejects it.
        $agentB = Agent::create(['empresa_id' => $empresaB->id, 'nome' => 'Agente B', 'published_version_id' => $versionA->id]);
        $this->assertNull($agentB->publishedVersion());

        $result = app(AgentEngine::class)->reply($convB, 'Oi');
        $this->assertSame('legacy', $result['engine']);
        $this->assertStringNotContainsString('SEGREDO_TENANT_A', $this->sentBody()['system']);
    }

    public function test_department_numbers_route_independent_threads_and_send_a_validated_redirect(): void
    {
        config(['agents.engine_enabled' => true]);
        $this->fakeWuzapi();
        Bus::fake([\App\Jobs\ProcessInboundMessageJob::class]);
        [$empresa, $legacy] = $this->customerConversation(['agent_engine_ativo' => true, 'locale' => 'pt_BR']);
        [$otherEmpresa, $otherConversation] = $this->customerConversation();
        $service = app(AgentService::class);

        $sales = $service->create($empresa, 'Vendas', ['instrucoes' => 'Cuide das vendas.']);
        $support = $service->create($empresa, 'Suporte', ['instrucoes' => 'Cuide do suporte.']);
        $unrelated = $service->create($otherEmpresa, 'Outra empresa', ['instrucoes' => 'Atendimento externo.']);
        foreach ([$sales, $support, $unrelated] as $agent) {
            $service->publish($agent);
        }

        $salesChannel = $legacy->whatsappChannel;
        $supportChannel = $empresa->whatsappChannels()->create([
            'nome' => 'Suporte', 'numero' => '+5547999991111', 'ativo' => true,
            'provider_account_id' => 'support', 'provider_token' => 'support-token',
        ]);
        $otherChannel = $otherConversation->whatsappChannel;
        $otherChannel->update(['agent_id' => $unrelated->id]);

        Livewire::actingAs($empresa->user)->test(WhatsAppChannels::class, ['empresaId' => $empresa->id])
            ->call('editar', $salesChannel->id)
            ->set('agentId', $unrelated->id)->call('salvar')->assertHasErrors('agentId')
            ->set('agentId', $sales->id)->call('salvar')->assertHasNoErrors();
        $salesChannel->refresh();
        $supportChannel->update(['agent_id' => $support->id]);

        $inbound = app(InboundMessageService::class);
        $salesMessage = $inbound->store($salesChannel, $legacy->telefone, 'Preciso de suporte', 'sales-in', null);
        $supportMessage = $inbound->store($supportChannel, $legacy->telefone, 'Meu acesso travou', 'support-in', null);
        $this->assertNotSame($salesMessage->conversation_id, $supportMessage->conversation_id);
        $this->assertNotSame($legacy->id, $salesMessage->conversation_id);
        $this->assertSame($salesMessage->id, $inbound->store($salesChannel, $legacy->telefone, 'Preciso de suporte', 'sales-in', null)->id);

        $this->fakeClaude([
            $this->answer(['mensagem' => '', 'precisa_humano' => false, 'whatsapp_destino_id' => $supportChannel->id]),
            $this->answer(['mensagem' => 'Posso ajudar com seu acesso.', 'precisa_humano' => false, 'whatsapp_destino_id' => $otherChannel->id]),
        ]);
        AutoRespondJob::dispatchSync($salesMessage->conversation, $salesMessage->message, $salesMessage->id);
        AutoRespondJob::dispatchSync($supportMessage->conversation, $supportMessage->message, $supportMessage->id);

        $this->assertStringContainsString('Cuide das vendas.', $this->sentBody(0)['system']);
        $this->assertStringContainsString('Cuide do suporte.', $this->sentBody(1)['system']);
        $this->assertStringNotContainsString('Outra empresa', $this->sentBody(0)['system']);
        $this->assertSame($sales->id, $salesMessage->conversation->fresh()->agent_id);
        $this->assertSame($support->id, $supportMessage->conversation->fresh()->agent_id);
        Http::assertSent(fn ($request) => $request->hasHeader('Token', $salesChannel->provider_token)
            && str_contains($request['Body'] ?? '', 'https://wa.me/5547999991111'));
        Http::assertSent(fn ($request) => $request->hasHeader('Token', $supportChannel->provider_token)
            && ($request['Body'] ?? '') === 'Posso ajudar com seu acesso.');

        $chat = Livewire::actingAs($empresa->user)->test(ChatPanel::class)
            ->call('selectConversation', $salesMessage->conversation_id)
            ->call('changeChannel', $supportChannel->id)
            ->call('prepareChannelRedirect', $supportChannel->id)
            ->assertSet('newMessage', 'Continue o atendimento com Suporte por este WhatsApp: https://wa.me/5547999991111');
        $this->assertSame($salesChannel->id, $salesMessage->conversation->fresh()->whatsapp_channel_id);

        $supportChannel->update(['ativo' => false]);
        $chat->set('newMessage', '')->call('prepareChannelRedirect', $supportChannel->id)->assertSet('newMessage', '');
    }

    public function test_multiple_attendant_numbers_share_one_agent_without_redirecting_each_other_and_route_channel_handoff(): void
    {
        config(['agents.engine_enabled' => true]);
        $this->fakeWuzapi();
        Bus::fake([\App\Jobs\ProcessInboundMessageJob::class]);
        [$empresa, $legacy] = $this->customerConversation([
            'agent_engine_ativo' => true,
            'locale' => 'pt_BR',
            'whatsapp' => '+5547900009999',
            'notificar_dono_whatsapp' => false,
        ]);
        [$otherEmpresa, $otherConversation] = $this->customerConversation();
        $service = app(AgentService::class);

        $shared = $service->create($empresa, 'Atendimento Padrão', ['instrucoes' => 'Fluxo compartilhado.']);
        $finance = $service->create($empresa, 'Financeiro', ['instrucoes' => 'Boletos e notas.']);
        foreach ([$shared, $finance] as $agent) {
            $service->publish($agent);
        }

        $anaChannel = $legacy->whatsappChannel;
        $anaChannel->update([
            'nome' => 'Atendente Ana',
            'numero' => '+5547991110001',
            'agent_id' => $shared->id,
            'handoff_whatsapp' => '+5547981112222',
        ]);
        $brunoChannel = $empresa->whatsappChannels()->create([
            'nome' => 'Atendente Bruno',
            'numero' => '+5547991110002',
            'ativo' => true,
            'agent_id' => $shared->id,
            'provider_account_id' => 'bruno',
            'provider_token' => 'bruno-token',
        ]);
        $financeChannel = $empresa->whatsappChannels()->create([
            'nome' => 'Financeiro',
            'numero' => '+5547991110003',
            'ativo' => true,
            'agent_id' => $finance->id,
            'provider_account_id' => 'finance',
            'provider_token' => 'finance-token',
        ]);

        $inbound = app(InboundMessageService::class);
        $anaMsg = $inbound->store($anaChannel, '+5547995550001', 'Quero falar com humano', 'ana-in-1', 'Cliente Ana');
        $brunoMsg = $inbound->store($brunoChannel, '+5547995550002', 'Oi Bruno', 'bruno-in-1', 'Cliente Bruno');

        // Sibling channel sharing the same agent is excluded from redirect directory; different agent stays available.
        $destinations = app(\App\Services\WhatsApp\ChannelDirectory::class)->destinations($anaMsg->conversation);
        $this->assertArrayNotHasKey($brunoChannel->id, $destinations);
        $this->assertArrayHasKey($financeChannel->id, $destinations);

        // ChatPanel filters conversations by channel and ignores foreign tenant channel IDs.
        Livewire::actingAs($empresa->user)->test(ChatPanel::class)
            ->assertSee('Cliente Ana')
            ->assertSee('Cliente Bruno')
            ->set('channelFilterId', (string) $anaChannel->id)
            ->assertSee('Cliente Ana')
            ->assertDontSee('Cliente Bruno')
            ->set('channelFilterId', (string) $otherConversation->whatsapp_channel_id)
            ->assertSee('Cliente Ana')
            ->assertSee('Cliente Bruno');

        // Channel handoff alerts go to the channel's own handoff_whatsapp even when owner-wide notifications are off.
        $this->fakeClaude([
            $this->answer(['mensagem' => 'Vou chamar a Ana.', 'precisa_humano' => true, 'whatsapp_destino_id' => null]),
        ]);
        AutoRespondJob::dispatchSync($anaMsg->conversation, $anaMsg->message, $anaMsg->id);

        Http::assertSent(fn ($request) => ($request['Phone'] ?? '') === '5547981112222'
            && str_contains($request['Body'] ?? '', 'Atendimento precisa de humano'));
        Http::assertNotSent(fn ($request) => ($request['Phone'] ?? '') === '5547900009999');

        // Channel without handoff_whatsapp falls back to the owner WhatsApp when notificar_dono_whatsapp is enabled.
        $empresa->update(['notificar_dono_whatsapp' => true]);
        $this->fakeClaude([
            $this->answer(['mensagem' => 'Vou chamar o responsável.', 'precisa_humano' => true, 'whatsapp_destino_id' => null]),
        ]);
        AutoRespondJob::dispatchSync($brunoMsg->conversation, $brunoMsg->message, $brunoMsg->id);

        Http::assertSent(fn ($request) => ($request['Phone'] ?? '') === '5547900009999'
            && str_contains($request['Body'] ?? '', 'Atendimento precisa de humano'));
    }

    public function test_agent_config_validation_rejects_invalid_and_unregistered_fields(): void
    {
        foreach ([
            [],
            ['instrucoes' => '   '],
            ['instrucoes' => 'Ok', 'api_key' => 'secret'],
            ['instrucoes' => 'Ok', 'tier' => 'ultra'],
            ['instrucoes' => 'Ok', 'idioma' => 'fr'],
            ['instrucoes' => 'Ok', 'ferramentas' => ['exec_sql']],
            ['instrucoes' => 'Ok', 'base_conhecimento_ids' => [1]],
        ] as $invalid) {
            try {
                AgentConfig::normalize($invalid);
                $this->fail('Expected InvalidArgumentException for ' . json_encode($invalid));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_agents_manage_artisan_command_lifecycle(): void
    {
        [$empresa] = $this->customerConversation(['ai_persona' => 'Atendente da Clínica Sol.']);

        $this->artisan('agents:manage', ['acao' => 'criar', 'empresa' => $empresa->id])->assertSuccessful();
        $agent = Agent::where('empresa_id', $empresa->id)->firstOrFail();
        $this->assertSame('Atendente da Clínica Sol.', $agent->versions()->firstOrFail()->config['instrucoes']);

        $this->artisan('agents:manage', ['acao' => 'publicar', 'empresa' => $empresa->id])->assertSuccessful();
        $this->assertNotNull($agent->fresh()->published_version_id);

        $tmpFile = tempnam(sys_get_temp_dir(), 'agent_cfg_');
        file_put_contents($tmpFile, json_encode(['instrucoes' => 'Versão 2 via CLI', 'tier' => 'fast']));
        try {
            $this->artisan('agents:manage', ['acao' => 'rascunho', 'empresa' => $empresa->id, '--arquivo' => $tmpFile])->assertSuccessful();
        } finally {
            @unlink($tmpFile);
        }

        $this->artisan('agents:manage', ['acao' => 'publicar', 'empresa' => $empresa->id])->assertSuccessful();
        $this->assertSame(2, $agent->fresh()->publishedVersion()->versao);

        $this->artisan('agents:manage', ['acao' => 'rollback', 'empresa' => $empresa->id, '--versao' => 1])->assertSuccessful();
        $this->assertSame(1, $agent->fresh()->publishedVersion()->versao);

        $this->artisan('agents:manage', ['acao' => 'ativar', 'empresa' => $empresa->id])->assertSuccessful();
        $this->assertTrue($empresa->fresh()->agent_engine_ativo);

        $this->artisan('agents:manage', ['acao' => 'desativar', 'empresa' => $empresa->id])->assertSuccessful();
        $this->assertFalse($empresa->fresh()->agent_engine_ativo);
    }

    /** @return array{Empresa, Conversation} */
    private function customerConversation(array $empresaOverrides = []): array
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = Empresa::create(array_merge([
            'user_id' => $user->id,
            'nome' => 'Empresa ' . $user->id,
            'bot_ativo' => true,
        ], $empresaOverrides));

        $channel = WhatsAppChannel::create([
            'empresa_id' => $empresa->id,
            'provider_account_id' => 'inst_' . $empresa->id,
            'provider_token' => 'tok_' . $empresa->id,
            'nome' => 'Principal',
            'numero' => '+554790000' . str_pad((string) $empresa->id, 4, '0', STR_PAD_LEFT),
            'is_default' => true,
            'ativo' => true,
        ]);

        $conversation = Conversation::create([
            'empresa_id' => $empresa->id,
            'whatsapp_channel_id' => $channel->id,
            'telefone' => '+5547988887777',
            'status' => 'active',
        ]);

        return [$empresa, $conversation];
    }

    /** @param array<int, Response> $responses */
    private function fakeClaude(array $responses): void
    {
        $this->sent = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));

        $this->app->instance(AnthropicClient::class, new AnthropicClient(
            apiKey: 'test-key',
            requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0],
        ));
    }

    private function answer(array|string $content): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_' . uniqid(), 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-4-5-20251001',
            'content' => [['type' => 'text', 'text' => is_array($content) ? json_encode($content) : $content]],
            'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
        ]));
    }

    private function sentBody(int $index = 0): array
    {
        return json_decode((string) $this->sent[$index]['request']->getBody(), true);
    }

    private function sentTextCount(): int
    {
        return Http::recorded(fn ($request) => str_contains($request->url(), '/chat/send/text'))->count();
    }
}
