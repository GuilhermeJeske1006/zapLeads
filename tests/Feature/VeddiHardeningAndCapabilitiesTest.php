<?php

namespace Tests\Feature;

use Anthropic\Client as AnthropicClient;
use App\Jobs\AutoRespondJob;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\ApprovalRequest;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\OutreachDraft;
use App\Models\Tool;
use App\Models\ToolRun;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Models\WorkflowRun;
use App\Notifications\ProspectNeedsYou;
use App\Services\Agents\AgentEngine;
use App\Services\Agents\AgentService;
use App\Services\Enrichment\WebsiteContactExtractor;
use App\Services\Knowledge\KnowledgeService;
use App\Services\Prospecting\ApproachProfile;
use App\Services\Prospecting\OutreachScheduler;
use App\Services\Prospecting\ReplyPlaybook;
use App\Services\Templates\CustomFieldService;
use App\Services\Tools\ApprovalService;
use App\Services\Tools\IntegrationHub;
use App\Services\Tools\ToolExecutor;
use App\Services\Workflows\WorkflowEngine;
use App\Services\Workflows\WorkflowService;
use Carbon\Carbon;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class VeddiHardeningAndCapabilitiesTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $sent = [];

    public function test_converted_lead_bypasses_cold_prospecting_and_routes_to_post_sale_workflow_and_agent(): void
    {
        Notification::fake();
        $this->fakeWuzapi();
        config(['agents.engine_enabled' => true, 'agents.workflows_enabled' => true, 'services.bot.typing_max_seconds' => 0]);

        [$empresa, $channel, $lead, $conversation] = $this->prospectedConversation();

        // While still in prospecting, ReplyPlaybook captures the conversation.
        $this->assertNotNull(ReplyPlaybook::for($conversation));

        // Once converted, ReplyPlaybook MUST return null so post-sale workflow & agent handle it.
        $lead->update(['status' => 'convertido']);
        $this->assertNull(ReplyPlaybook::for($conversation->fresh()));

        // Publish critical triage workflow with whole-word check and acknowledgement message.
        $wfService = app(WorkflowService::class);
        $wf = $wfService->create($empresa, 'Triagem Crítica', [
            'entry_step' => 'check_fora',
            'steps' => [
                'check_fora' => [
                    'type' => 'condition',
                    'field' => 'message',
                    'op' => 'contains_word',
                    'value' => 'fora do ar',
                    'then' => 'escalar',
                    'else' => 'fim',
                ],
                'escalar' => [
                    'type' => 'handoff',
                    'motivo' => 'Operação parada',
                    'mensagem' => 'Recebi seu alerta com prioridade. Nossa equipe já foi acionada para te atender por aqui.',
                ],
                'fim' => ['type' => 'end'],
            ],
        ], 'message.received');
        $wfService->publish($wf);

        AutoRespondJob::dispatchSync($conversation->fresh(), 'Socorro, sistema fora do ar!');

        $conversation->refresh();
        $this->assertSame('awaiting_human', $conversation->automation_mode);
        $this->assertSame(1, $this->sentTextCount());
        // The committed case's protocol follows the workflow's own handover text.
        $case = \App\Models\HandoffCase::sole();
        $this->assertSame(['operacao_parada', 'alta', $case->id], [$case->motivo, $case->gravidade, $conversation->handoff_case_id]);
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'sender' => 'user',
            'automation_purpose' => 'handover',
            'message' => "Recebi seu alerta com prioridade. Nossa equipe já foi acionada para te atender por aqui.\n\nRegistrei o contexto no protocolo {$case->protocolo}.",
        ]);
        Notification::assertSentTo($empresa->user, ProspectNeedsYou::class);
    }

    public function test_workflow_contains_word_prevents_false_positives_and_timer_wait_is_not_woken_by_unrelated_message(): void
    {
        $this->fakeWuzapi();
        config(['agents.workflows_enabled' => true]);

        [$empresa, , $lead, $conversation] = $this->prospectedConversation();
        $lead->update(['status' => 'convertido']);

        $wfService = app(WorkflowService::class);
        $triage = $wfService->create($empresa, 'Triagem Palavra Exata', [
            'entry_step' => 'check_parado',
            'steps' => [
                'check_parado' => [
                    'type' => 'condition',
                    'field' => 'message',
                    'op' => 'contains_word',
                    'value' => 'parado',
                    'then' => 'escalar',
                    'else' => 'fim',
                ],
                'escalar' => ['type' => 'handoff', 'motivo' => 'Parado'],
                'fim' => ['type' => 'end'],
            ],
        ], 'message.received');
        $wfService->publish($triage);

        // Create a manual timer workflow waiting 7 days tied to this conversation.
        $cadence = $wfService->create($empresa, 'Cadência D7', [
            'entry_step' => 'wait_d7',
            'max_duration_minutes' => 43200,
            'steps' => [
                'wait_d7' => ['type' => 'wait', 'minutes' => 10080, 'next' => 'nota'],
                'nota' => ['type' => 'action', 'action' => 'log_note', 'params' => ['note' => 'D7'], 'next' => 'fim'],
                'fim' => ['type' => 'end'],
            ],
        ], 'manual');
        $wfService->publish($cadence);
        $cadenceRun = app(WorkflowEngine::class)->start($empresa, $cadence, [], $conversation, $lead);
        $this->assertSame(WorkflowRun::STATUS_WAITING, $cadenceRun->status);

        // "preparado" and "separado" MUST NOT match contains_word("parado"), and D7 wait MUST stay waiting.
        $res = app(WorkflowEngine::class)->dispatchForMessage($empresa, $conversation, 'Estou preparado com cardápio separado', $lead);
        $this->assertFalse($res['handoff']);
        $this->assertSame(WorkflowRun::STATUS_WAITING, $cadenceRun->fresh()->status);

        // Exact word "parado" DOES trigger handoff.
        $res2 = app(WorkflowEngine::class)->dispatchForMessage($empresa, $conversation, 'Meu PDV está parado', $lead);
        $this->assertTrue($res2['handoff']);
    }

    public function test_agent_engine_injects_custom_fields_propagates_handoff_tool_and_survives_inactive_kb(): void
    {
        Notification::fake();
        $this->fakeWuzapi();
        config(['agents.engine_enabled' => true, 'services.bot.typing_max_seconds' => 0]);

        [$empresa, , $lead, $conversation] = $this->prospectedConversation();
        $empresa->update(['agent_engine_ativo' => true]);
        $lead->update(['status' => 'convertido']);

        $cf = app(CustomFieldService::class);
        $cf->define($empresa, 'lead', 'modulos_contratados', 'Módulos', 'string');
        $cf->set($empresa, 'lead', $lead->id, 'modulos_contratados', 'Plano Base + PDV');

        $kbService = app(KnowledgeService::class);
        $kb = $kbService->createBase($empresa, 'KB Temporária');

        $hub = app(IntegrationHub::class);
        $handoffTool = $hub->registerTool($empresa, [
            'name' => 'handoff',
            'description' => 'Transfere para humano',
            'handler_type' => Tool::HANDLER_INTERNAL,
            'operation' => ['action' => 'handoff'],
            'input_schema' => ['type' => 'object', 'properties' => ['motivo' => ['type' => 'string']], 'additionalProperties' => false],
            'risk' => Tool::RISK_WRITE_SAFE,
        ]);

        $agentService = app(AgentService::class);
        $agent = $agentService->create($empresa, 'Atendimento', [
            'instrucoes' => 'Atenda conforme os módulos contratados.',
            'handoff' => true,
            'base_conhecimento_ids' => [$kb->id],
            'limites' => ['max_steps' => 3, 'max_tool_calls' => 2, 'timeout_seconds' => 30],
        ]);
        $hub->attachToAgent($agent, $handoffTool);
        $agentService->saveDraft($agent, [
            'instrucoes' => 'Atenda conforme os módulos contratados.',
            'handoff' => true,
            'ferramentas' => ['handoff'],
            'base_conhecimento_ids' => [$kb->id],
            'limites' => ['max_steps' => 3, 'max_tool_calls' => 2, 'timeout_seconds' => 30],
        ]);
        $agentService->publish($agent);

        // Deactivating the KB afterwards MUST NOT crash the published agent into legacy fallback.
        $kb->update(['ativo' => false]);

        $this->fakeClaude([
            $this->answer([
                'mensagem' => '',
                'precisa_humano' => false,
                'tool_call' => ['name' => 'handoff', 'input_json' => json_encode(['motivo' => 'Pedido de suporte'])],
            ]),
            // LLM returns precisa_humano=false after calling handoff tool; engine must still preserve handoff=true so farewell is sent!
            $this->answer([
                'mensagem' => 'Certo, já transferi seu caso do PDV para nossa equipe humana.',
                'precisa_humano' => false,
                'tool_call' => null,
            ]),
        ]);

        AutoRespondJob::dispatchSync($conversation->fresh(), 'Preciso de ajuda no PDV');

        $this->assertStringContainsString('Plano Base + PDV', $this->sentBody(0)['system']);
        $this->assertSame(1, $this->sentTextCount());
        $this->assertSame('awaiting_human', $conversation->fresh()->automation_mode);
        $this->assertTrue(AgentRun::latest('id')->first()->handoff);
        Notification::assertSentTo($empresa->user, ProspectNeedsYou::class);
    }

    public function test_prospecting_agent_adapter_allows_kb_facts_through_validator_and_meters_cost(): void
    {
        $this->fakeWuzapi();
        config(['agents.prospecting_enabled' => true, 'services.bot.typing_max_seconds' => 0]);

        [$empresa, , $lead, $conversation] = $this->prospectedConversation();
        $empresa->update(['agent_prospecting_ativo' => true]);

        $kbService = app(KnowledgeService::class);
        $kb = $kbService->createBase($empresa, 'Comercial');
        $kbService->ingest($kb, 'Combo Estoque', 'O módulo Fiscal custa R$149 e o Estoque Geral fica incluso com PDV + Fiscal.');

        $agentService = app(AgentService::class);
        $agent = $agentService->create($empresa, 'Prospecção', [
            'instrucoes' => 'Responda com base na KB comercial.',
            'base_conhecimento_ids' => [$kb->id],
        ], Agent::TIPO_PROSPECCAO);
        $agentService->publish($agent);

        Message::create([
            'conversation_id' => $conversation->id,
            'sender' => 'lead',
            'message' => 'Quanto custa o módulo fiscal?',
            'type' => 'text',
            'status' => 'received',
        ]);

        // Reply cites 149 sourced ONLY from KB (not in empresa fields) — must pass OutreachMessageValidator!
        $this->fakeClaude([
            $this->answer([
                'leitura' => 'Curioso sobre preço do módulo fiscal',
                'mensagem' => 'O adicional Fiscal fica R$149 por filial, e com PDV ativo o Estoque Geral entra incluso. Vocês já emitem NFC-e hoje?',
                'etapa' => 'diagnostico',
                'reuniao_quando' => null,
                'reuniao_inicio' => null,
                'reuniao_cancelada' => false,
                'papel_declarado' => null,
                'material_id' => null,
                'retorno' => ['acao' => 'nenhuma', 'quando' => null, 'quem' => null, 'telefone' => null, 'outro_contato' => false],
            ]),
        ]);

        AutoRespondJob::dispatchSync($conversation->fresh(), 'Quanto custa o módulo fiscal?');

        $this->assertSame(1, $this->sentTextCount());
        $run = AgentRun::latest('id')->first();
        $this->assertNotNull($run);
        $this->assertSame(AgentRun::SUCCEEDED, $run->status);
        $this->assertGreaterThan(0.0, (float) $run->custo_usd);
    }

    public function test_tool_approval_with_sensitive_key_redacts_snapshot_and_executes_without_hash_mismatch(): void
    {
        [$empresa, , $lead, $conversation] = $this->prospectedConversation();
        $hub = app(IntegrationHub::class);
        $tool = $hub->registerTool($empresa, [
            'name' => 'create_lead',
            'description' => 'Cria lead',
            'handler_type' => Tool::HANDLER_INTERNAL,
            'operation' => ['action' => 'create_lead'],
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'nome' => ['type' => 'string'],
                    'cpf' => ['type' => 'string'],
                ],
                'required' => ['nome'],
                'additionalProperties' => false,
            ],
            'risk' => Tool::RISK_WRITE_CRITICAL,
            'requires_approval' => true,
        ]);

        $agent = app(AgentService::class)->create($empresa, 'Comercial', ['instrucoes' => 'Teste']);
        $hub->attachToAgent($agent, $tool);

        $executor = app(ToolExecutor::class);
        $pending = $executor->execute($empresa, $agent, 'create_lead', ['nome' => 'Restaurante Sul', 'cpf' => '12345678901'], $conversation, idempotencyKey: 'sens-1');
        $this->assertSame(ToolRun::STATUS_WAITING_APPROVAL, $pending->status);

        $approval = ApprovalRequest::where('tool_run_id', $pending->id)->firstOrFail();
        $this->assertSame('[REDACTED]', $approval->payload_snapshot['cpf']);

        app(ApprovalService::class)->approve($approval, $empresa->user, 'Aprovado');
        $executed = $executor->executeApproved($approval->fresh(), $empresa->user);

        $this->assertSame(ToolRun::STATUS_SUCCEEDED, $executed->status);
        $this->assertNull($executed->erro);
    }

    public function test_knowledge_service_handles_ptbr_stopwords_synonyms_and_markdown_sections(): void
    {
        [$empresa] = $this->prospectedConversation();
        $kbService = app(KnowledgeService::class);
        $kb = $kbService->createBase($empresa, 'Guias Técnicos');
        $kbService->ingest($kb, 'Impressão QZ Tray', "## Configuração\nInstale o QZ Tray no computador do caixa para impressão térmica USB ou IP.\n\n## Maquininha ConnectTEF\nUse Smart POS compatível com ConnectTEF integrado ao PDV.");

        // Colloquial query "como eu faco com a impressora" should match QZ Tray via synonym + stopword removal.
        $hitsPrinter = $kbService->search($empresa, 'oi como eu faço para configurar a impressora?', [$kb->id], 2);
        $this->assertNotEmpty($hitsPrinter);
        $this->assertStringContainsString('QZ Tray', $hitsPrinter[0]['content']);

        // Colloquial query "maquininha" should match ConnectTEF / Smart POS via synonym.
        $hitsPos = $kbService->search($empresa, 'qual maquininha funciona?', [$kb->id], 2);
        $this->assertNotEmpty($hitsPos);
        $this->assertStringContainsString('ConnectTEF', $hitsPos[0]['content']);
    }

    public function test_new_internal_tools_read_and_update_context_and_check_agenda(): void
    {
        [$empresa, , $lead, $conversation] = $this->prospectedConversation();
        $empresa->update(['agenda_ativa' => true, 'agenda_dias' => [1, 2, 3, 4, 5], 'agenda_inicio' => '09:00', 'agenda_fim' => '18:00', 'agenda_duracao' => 30]);

        $cf = app(CustomFieldService::class);
        $cf->define($empresa, 'conversation', 'horario_preferido', 'Horário preferido', 'string');

        $hub = app(IntegrationHub::class);
        $agent = app(AgentService::class)->create($empresa, 'Atendimento', ['instrucoes' => 'Teste']);

        foreach ([
            ['get_lead_context', Tool::RISK_READ_ONLY, ['type' => 'object', 'properties' => [], 'additionalProperties' => false]],
            ['update_custom_field', Tool::RISK_WRITE_SAFE, ['type' => 'object', 'properties' => ['entity_type' => ['type' => 'string'], 'key' => ['type' => 'string'], 'value' => ['type' => 'string']], 'required' => ['entity_type', 'key', 'value'], 'additionalProperties' => false]],
            ['check_availability', Tool::RISK_READ_ONLY, ['type' => 'object', 'properties' => ['limit' => ['type' => 'integer']], 'additionalProperties' => false]],
        ] as [$name, $risk, $schema]) {
            $t = $hub->registerTool($empresa, [
                'name' => $name,
                'description' => "Tool {$name}",
                'handler_type' => Tool::HANDLER_INTERNAL,
                'operation' => ['action' => $name],
                'input_schema' => $schema,
                'risk' => $risk,
            ]);
            $hub->attachToAgent($agent, $t);
        }

        $executor = app(ToolExecutor::class);
        $upd = $executor->execute($empresa, $agent, 'update_custom_field', ['entity_type' => 'conversation', 'key' => 'horario_preferido', 'value' => 'tarde após 15h'], $conversation, idempotencyKey: 'upd-1');
        $this->assertSame(ToolRun::STATUS_SUCCEEDED, $upd->status);

        $ctx = $executor->execute($empresa, $agent, 'get_lead_context', [], $conversation);
        $this->assertSame(ToolRun::STATUS_SUCCEEDED, $ctx->status);
        $this->assertSame('tarde após 15h', $ctx->output_redacted['conversa_campos']['horario_preferido']);

        $avail = $executor->execute($empresa, $agent, 'check_availability', ['limit' => 3], $conversation);
        $this->assertSame(ToolRun::STATUS_SUCCEEDED, $avail->status);
        $this->assertTrue($avail->output_redacted['agenda_ativa']);
        $this->assertNotEmpty($avail->output_redacted['slots']);
    }

    public function test_platform_detector_and_lunch_peak_blackout_for_food_service_leads(): void
    {
        $html = '<a href="https://www.ifood.com.br/delivery/maringa/pizza-boa">Peça no iFood</a> <a href="https://pedido.anota.ai/loja/pizza-boa">Cardápio</a>';
        $detected = WebsiteContactExtractor::detectPlatforms($html);
        $this->assertEqualsCanonicalizing(['iFood', 'Anota AI'], $detected);

        [$empresa, $channel, $lead] = $this->prospectedConversation();
        $lead->update(['nome' => 'Açaíteria e Sushi Bom Sabor', 'dossie' => ['segmento' => 'acaiteria']]);

        $avoid = ApproachProfile::avoidWindows($lead);
        $this->assertSame([['11:00', '14:00']], $avoid);

        // At Tuesday 11:30 America/Sao_Paulo, food service lead must skip 11:00-14:00 lunch rush and schedule >= 14:00.
        Carbon::setTestNow(Carbon::parse('2026-12-15 11:30:00', 'America/Sao_Paulo'));
        try {
            $slot = app(OutreachScheduler::class)->nextSlot($channel, null, null, $avoid)->setTimezone('America/Sao_Paulo');
            $this->assertGreaterThanOrEqual('14:00', $slot->format('H:i'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_workflow_notify_team_and_lead_created_trigger_work_without_duplicate_runs(): void
    {
        Notification::fake();
        config(['agents.workflows_enabled' => true]);

        [$empresa] = $this->prospectedConversation();
        $wfService = app(WorkflowService::class);
        $wf = $wfService->create($empresa, 'Boas-Vindas Novo Lead', [
            'entry_step' => 'avisar_time',
            'steps' => [
                'avisar_time' => [
                    'type' => 'action',
                    'action' => 'notify_team',
                    'params' => ['message' => 'Novo lead capturado para acompanhamento inicial.'],
                    'next' => 'fim',
                ],
                'fim' => ['type' => 'end'],
            ],
        ], 'lead.created');
        $wfService->publish($wf);

        $hub = app(IntegrationHub::class);
        $tool = $hub->registerTool($empresa, [
            'name' => 'create_lead',
            'description' => 'Cria lead',
            'handler_type' => Tool::HANDLER_INTERNAL,
            'operation' => ['action' => 'create_lead'],
            'input_schema' => ['type' => 'object', 'properties' => ['nome' => ['type' => 'string'], 'telefone' => ['type' => 'string']], 'required' => ['nome'], 'additionalProperties' => false],
            'risk' => Tool::RISK_WRITE_SAFE,
        ]);
        $agent = app(AgentService::class)->create($empresa, 'Atendimento', ['instrucoes' => 'Teste']);
        $hub->attachToAgent($agent, $tool);

        $res = app(ToolExecutor::class)->execute($empresa, $agent, 'create_lead', ['nome' => 'Hamburgueria Maringá', 'telefone' => '+5544998887766'], idempotencyKey: 'lead-1');
        $this->assertSame(ToolRun::STATUS_SUCCEEDED, $res->status);

        $createdLead = Lead::findOrFail($res->output_redacted['lead_id']);
        $runs = WorkflowRun::where('workflow_id', $wf->id)->where('lead_id', $createdLead->id)->get();
        $this->assertCount(1, $runs);
        $this->assertSame(WorkflowRun::STATUS_SUCCEEDED, $runs[0]->status);
        $this->assertSame('Novo lead capturado para acompanhamento inicial.', $runs[0]->state['team_notifications'][0]['message']);
        Notification::assertSentTo($empresa->user, ProspectNeedsYou::class);

        // Calling dispatchForLeadCreated again for the same lead must NOT duplicate the run.
        $second = app(WorkflowEngine::class)->dispatchForLeadCreated($empresa, $createdLead);
        $this->assertSame(0, $second['executed']);
    }

    /** @return array{Empresa, WhatsAppChannel, Lead, Conversation} */
    private function prospectedConversation(): array
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = Empresa::create([
            'user_id' => $user->id,
            'nome' => 'Veddi Teste',
            'bot_ativo' => true,
            'timezone' => 'America/Sao_Paulo',
        ]);

        $channel = WhatsAppChannel::create([
            'empresa_id' => $empresa->id,
            'provider_account_id' => 'inst_' . $empresa->id,
            'provider_token' => 'tok_' . $empresa->id,
            'nome' => 'Principal',
            'numero' => '+5544991886565',
            'is_default' => true,
            'ativo' => true,
            'limite_diario_prospeccao' => 20,
        ]);

        $lead = Lead::create([
            'empresa_id' => $empresa->id,
            'nome' => 'Pizzaria Central',
            'telefone' => '+5544999990001',
            'cidade' => 'Maringá',
            'source' => 'internet',
            'status' => 'abordado',
        ]);

        OutreachDraft::create([
            'empresa_id' => $empresa->id,
            'lead_id' => $lead->id,
            'whatsapp_channel_id' => $channel->id,
            'etapa' => 0,
            'status' => 'sent',
            'angulo' => 'dor_do_segmento',
            'texto_final' => 'Oi! Tudo bem? Como vocês recebem pedidos hoje?',
            'sent_at' => now()->subDay(),
        ]);

        $conversation = Conversation::create([
            'empresa_id' => $empresa->id,
            'lead_id' => $lead->id,
            'whatsapp_channel_id' => $channel->id,
            'telefone' => $lead->telefone,
            'status' => 'active',
        ]);

        return [$empresa, $channel, $lead, $conversation];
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
            'id' => 'msg_' . uniqid(),
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-haiku-4-5-20251001',
            'content' => [['type' => 'text', 'text' => is_array($content) ? json_encode($content) : $content]],
            'stop_reason' => 'end_turn',
            'stop_sequence' => null,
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
