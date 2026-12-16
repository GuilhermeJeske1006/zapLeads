<?php

namespace Tests\Feature;

use Anthropic\Client as AnthropicClient;
use App\Models\Conversation;
use App\Models\Document;
use App\Models\DocumentChunk;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\SolutionTemplate;
use App\Models\User;
use App\Models\WorkflowRun;
use App\Services\Agents\AgentEngine;
use App\Services\Agents\AgentService;
use App\Services\Knowledge\KnowledgeService;
use App\Services\Templates\CustomFieldService;
use App\Services\Templates\TenantProvisioner;
use App\Services\Workflows\WorkflowEngine;
use App\Services\Workflows\WorkflowService;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

class WorkflowsKnowledgeTemplatesTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $sent = [];

    public function test_provision_tenant_from_template_customize_brand_agent_workflow_and_template_updates_never_overwrite(): void
    {
        $owner = User::factory()->create(['onboarding_completed_at' => now()]);
        $provisioner = app(TenantProvisioner::class);

        $created = $provisioner->provisionFromTemplate($owner, 'qualificacao_imobiliaria', [
            'empresa_nome' => 'Imobiliária Horizonte',
            'brand' => ['slug' => 'horizonte', 'nome' => 'Horizonte Imóveis', 'cor_primaria' => '#0284c7'],
            'agent_engine_ativo' => true,
            'create_knowledge_base' => true,
        ]);

        $empresa = $created['empresa'];
        $brand = $created['brand'];
        $agent = $created['agent'];
        $workflow = $created['workflow'];
        $kb = $created['knowledge_base'];

        $this->assertNotNull($brand);
        $this->assertNotNull($agent);
        $this->assertNotNull($workflow);
        $this->assertNotNull($kb);
        $this->assertSame(['dashboard', 'leads', 'chat', 'agenda', 'empresa'], $empresa->modulos_habilitados);
        $this->assertTrue($owner->belongsToEmpresa($empresa));

        // Customize tenant's agent (v2) and workflow (v2) without any deploy.
        $agentService = app(AgentService::class);
        $agentService->saveDraft($agent, [
            'instrucoes' => 'Instrução customizada da Horizonte Imóveis.',
            'base_conhecimento_ids' => [$kb->id],
        ]);
        $agentService->publish($agent);

        $workflowService = app(WorkflowService::class);
        $customDef = $workflow->publishedVersion()->definition;
        $customDef['steps']['checar_orcamento']['value'] = 500000;
        $workflowService->saveDraft($workflow, $customDef);
        $workflowService->publish($workflow);

        // Now update the global SolutionTemplate -> must NOT overwrite the live tenant!
        $template = SolutionTemplate::where('slug', 'qualificacao_imobiliaria')->firstOrFail();
        $tplCfg = $template->config;
        $tplCfg['agent']['config']['instrucoes'] = 'NOVA INSTRUÇÃO GLOBAL DO TEMPLATE';
        $template->update(['versao' => 2, 'config' => $tplCfg]);

        $this->assertSame('Instrução customizada da Horizonte Imóveis.', $agent->fresh()->publishedVersion()->config['instrucoes']);
        $this->assertSame(500000, $workflow->fresh()->publishedVersion()->definition['steps']['checar_orcamento']['value']);
        $this->assertSame('#0284c7', $brand->fresh()->cor_primaria);
    }

    public function test_qualification_workflow_passes_through_condition_wait_resume_and_handoff(): void
    {
        $owner = User::factory()->create(['onboarding_completed_at' => now()]);
        $created = app(TenantProvisioner::class)->provisionFromTemplate($owner, 'qualificacao_imobiliaria', [
            'empresa_nome' => 'Imob Sul',
        ]);
        $empresa = $created['empresa'];
        $workflow = $created['workflow'];
        $conversation = Conversation::create(['empresa_id' => $empresa->id, 'telefone' => '+5547999995555', 'status' => 'active']);
        $lead = Lead::create(['empresa_id' => $empresa->id, 'nome' => 'Carlos', 'telefone' => '+5547999995555']);

        $engine = app(WorkflowEngine::class);

        // High-budget lead -> condition true -> set_state -> wait (30 min).
        $run = $engine->start($empresa, $workflow, ['orcamento' => 450000], $conversation, $lead);
        $this->assertSame(WorkflowRun::STATUS_WAITING, $run->status);
        $this->assertSame('alta', $run->state['prioridade']);
        $this->assertSame('encaminhar_corretor', $run->current_step_id);
        $this->assertNotNull($run->resume_at);
        $this->assertCount(3, $run->checkpoints);

        // Before wait expires, resumeDueRuns does nothing.
        $this->assertSame(0, $engine->resumeDueRuns($empresa));

        // Travel past wait window -> resumes and performs handoff!
        $this->travel(31)->minutes();
        $this->assertSame(1, $engine->resumeDueRuns($empresa));

        $run->refresh();
        $this->assertSame(WorkflowRun::STATUS_WAITING_HUMAN, $run->status);
        $this->assertSame('awaiting_human', $conversation->fresh()->automation_mode);
        $this->assertCount(4, $run->checkpoints);

        // Low-budget lead -> condition false -> set_state padrao -> end.
        $lowRun = $engine->start($empresa, $workflow, ['orcamento' => 120000], $conversation, $lead);
        $this->assertSame(WorkflowRun::STATUS_SUCCEEDED, $lowRun->status);
        $this->assertSame('padrao', $lowRun->state['prioridade']);
    }

    public function test_workflow_loop_limit_approval_cancel_ai_decision_and_immutable_versions(): void
    {
        [, $empresa] = $this->userWithEmpresa();
        $wfService = app(WorkflowService::class);
        $engine = app(WorkflowEngine::class);

        // 1. Infinite loop is halted deterministically at max_steps.
        $loopWf = $wfService->create($empresa, 'Loop Guard', [
            'entry_step' => 'a',
            'max_steps' => 4,
            'steps' => [
                'a' => ['type' => 'action', 'action' => 'log_note', 'params' => ['note' => 'tick'], 'next' => 'b'],
                'b' => ['type' => 'action', 'action' => 'log_note', 'params' => ['note' => 'tock'], 'next' => 'a'],
            ],
        ]);
        $v1 = $wfService->publish($loopWf);

        // Published version is immutable.
        try {
            $v1->update(['definition' => ['entry_step' => 'x']]);
            $this->fail('Expected LogicException when editing published workflow version.');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        $loopRun = $engine->start($empresa, $loopWf);
        $this->assertSame(WorkflowRun::STATUS_FAILED, $loopRun->status);
        $this->assertSame('max_steps_exceeded', $loopRun->erro);
        $this->assertSame(4, $loopRun->steps_executed);

        // 2. Approval pause, resume, cancellation and AI structured decision.
        $this->fakeClaude([
            $this->answer(['choice' => 'vip', 'reason' => 'Cliente pediu urgência']),
            $this->answer(['choice' => 'vip', 'reason' => 'VIP 2']),
        ]);
        $engine = app(WorkflowEngine::class);

        $flowWf = $wfService->create($empresa, 'Triagem IA', [
            'entry_step' => 'classificar',
            'steps' => [
                'classificar' => [
                    'type' => 'ai_decision',
                    'prompt' => 'Classifique em vip ou normal.',
                    'routes' => ['vip' => 'aprovar', 'normal' => 'fim'],
                    'fallback_step' => 'fim',
                ],
                'aprovar' => ['type' => 'approval', 'prompt' => 'Aprovar atendimento VIP?', 'next' => 'fim'],
                'fim' => ['type' => 'end'],
            ],
        ]);
        $wfService->publish($flowWf);

        $approvalRun = $engine->start($empresa, $flowWf, ['texto' => 'Preciso urgente']);
        $this->assertSame(WorkflowRun::STATUS_WAITING_APPROVAL, $approvalRun->status);
        $this->assertSame('fim', $approvalRun->current_step_id);

        $resumed = $engine->resume($approvalRun, ['aprovado' => true]);
        $this->assertSame(WorkflowRun::STATUS_SUCCEEDED, $resumed->status);

        // Cancel a waiting run.
        $cancelRun = $engine->start($empresa, $flowWf, ['texto' => 'VIP 2']);
        $cancelled = $engine->cancel($cancelRun, 'Cancelado pelo operador');
        $this->assertSame(WorkflowRun::STATUS_CANCELLED, $cancelled->status);
    }

    public function test_workflow_passes_one_agents_decision_to_another_and_falls_back_when_agent_is_unavailable(): void
    {
        [, $empresa] = $this->userWithEmpresa();
        $agents = app(AgentService::class);
        $triagem = $agents->create($empresa, 'Triagem', ['instrucoes' => 'Identifique o interesse inicial.', 'tier' => 'fast']);
        $vendas = $agents->create($empresa, 'Vendas', ['instrucoes' => 'Qualifique o interesse comercial.', 'tier' => 'fast']);
        $agents->publish($triagem);
        $agents->publish($vendas);

        $workflows = app(WorkflowService::class);
        $workflow = $workflows->create($empresa, 'Triagem e vendas', [
            'entry_step' => 'triagem',
            'layout' => ['triagem' => ['x' => 60, 'y' => 120]],
            'steps' => [
                'triagem' => [
                    'type' => 'ai_decision', 'agent_id' => $triagem->id, 'prompt' => 'Qual é a intenção?',
                    'routes' => ['comprar' => 'vendas'], 'fallback_step' => 'fim', 'save_to' => 'triagem',
                ],
                'vendas' => [
                    'type' => 'ai_decision', 'agent_id' => $vendas->id, 'prompt' => 'O lead está qualificado?',
                    'routes' => ['sim' => 'fim'], 'fallback_step' => 'fim', 'save_to' => 'vendas',
                ],
                'fim' => ['type' => 'end'],
            ],
        ]);
        $version = $workflows->publish($workflow);
        $this->assertSame(['x' => 60, 'y' => 120], $version->definition['layout']['triagem']);

        $this->fakeClaude([
            $this->answer(['choice' => 'comprar', 'reason' => 'Pediu orçamento']),
            $this->answer(['choice' => 'sim', 'reason' => 'Tem intenção de compra']),
        ]);
        $engine = app(WorkflowEngine::class);
        $run = $engine->start($empresa, $workflow, ['message' => 'Quero um orçamento.']);

        $this->assertSame(WorkflowRun::STATUS_SUCCEEDED, $run->status);
        $this->assertSame('comprar', $run->state['triagem']['choice']);
        $this->assertSame('sim', $run->state['vendas']['choice']);
        $this->assertStringContainsString('Qualifique o interesse comercial.', json_encode($this->sentBody(1)['system']));
        $this->assertStringContainsString('Pediu orçamento', json_encode($this->sentBody(1)['messages'], JSON_UNESCAPED_UNICODE));

        $triagem->update(['ativo' => false]);
        $fallback = $engine->start($empresa, $workflow);
        $this->assertSame(['triagem', 'fim'], array_column($fallback->checkpoints, 'step'));
        $this->assertNull($fallback->state['triagem']);
        $this->assertCount(2, $this->sent);

        [, $outraEmpresa] = $this->userWithEmpresa();
        $this->expectExceptionMessage('Selecione agentes cadastrados nesta empresa.');
        $workflows->create($outraEmpresa, 'Cópia', $version->definition);
    }

    public function test_knowledge_search_never_leaks_cross_tenant_enforces_retention_and_wraps_untrusted_context(): void
    {
        config(['agents.engine_enabled' => true]);

        [, $empresaA] = $this->userWithEmpresa(['agent_engine_ativo' => true]);
        [, $empresaB] = $this->userWithEmpresa();

        $knowledge = app(KnowledgeService::class);
        $baseA = $knowledge->createBase($empresaA, 'FAQ A', 'Políticas da empresa A', retentionDays: 7);
        $baseB = $knowledge->createBase($empresaB, 'FAQ B', 'Segredos da empresa B');

        $docA = $knowledge->ingest($baseA, 'Política de Garantia', str_repeat('Garantia de 12 meses para instalação residencial. ', 15), 'manual-garantia.pdf');
        $knowledge->ingest($baseB, 'Contrato Confidencial B', 'Garantia secreta exclusiva do tenant B com código X999.', 'segredo-b.pdf');

        // Chunking created multiple chunks with source_ref.
        $this->assertGreaterThanOrEqual(2, $docA->chunks()->count());

        // Searching Tenant A while deliberately passing BOTH baseA and baseB IDs returns ONLY Tenant A!
        $hits = $knowledge->search($empresaA, 'garantia segredo X999', [$baseA->id, $baseB->id]);
        $this->assertNotEmpty($hits);
        foreach ($hits as $hit) {
            $this->assertSame($baseA->id, $hit['knowledge_base_id']);
            $this->assertStringNotContainsString('X999', $hit['content']);
            $this->assertSame('manual-garantia.pdf', $hit['source_ref']);
        }

        // Agent cannot be configured with another tenant's knowledge base.
        $agentService = app(AgentService::class);
        try {
            $agentService->create($empresaA, 'Agente', ['instrucoes' => 'Oi', 'base_conhecimento_ids' => [$baseB->id]]);
            $this->fail('Expected InvalidArgumentException for cross-tenant knowledge base.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // AgentEngine injects retrieved knowledge wrapped as untrusted data.
        $agentA = $agentService->create($empresaA, 'Suporte FAQ', [
            'instrucoes' => 'Responda dúvidas usando a base de conhecimento.',
            'base_conhecimento_ids' => [$baseA->id],
        ]);
        $agentService->publish($agentA);

        $this->fakeClaude([$this->answer(['mensagem' => 'A garantia de instalação residencial é de 12 meses.', 'precisa_humano' => false])]);
        $convA = Conversation::create(['empresa_id' => $empresaA->id, 'telefone' => '+5547999994444', 'status' => 'active']);
        $convA->messages()->create(['sender' => 'lead', 'message' => 'Qual é a garantia?', 'type' => 'text', 'status' => 'delivered']);

        $reply = app(AgentEngine::class)->reply($convA, 'Qual é a garantia?');
        $this->assertSame('A garantia de instalação residencial é de 12 meses.', $reply['mensagem']);
        $systemPrompt = $this->sentBody()['system'];
        $this->assertStringContainsString('<conhecimento_nao_confiavel>', $systemPrompt);
        $this->assertStringContainsString('manual-garantia.pdf', $systemPrompt);
        $this->assertStringNotContainsString('X999', $systemPrompt);

        // Reindex updates chunks; retention purge removes expired documents.
        $knowledge->reindex($docA, 'Política atualizada: garantia de 24 meses.');
        $updatedHits = $knowledge->search($empresaA, '24 meses garantia', [$baseA->id]);
        $this->assertStringContainsString('24 meses', $updatedHits[0]['content']);

        $docA->update(['expires_at' => now()->subMinute()]);
        $this->assertSame(1, $knowledge->purgeExpired());
        $this->assertSame(Document::STATUS_DELETED, $docA->fresh()->status);
        $this->assertSame(0, DocumentChunk::where('document_id', $docA->id)->count());
        $this->assertSame([], $knowledge->search($empresaA, '24 meses garantia', [$baseA->id]));
    }

    public function test_typed_custom_fields_validate_types_and_work_in_workflow_actions(): void
    {
        [, $empresa] = $this->userWithEmpresa();
        $lead = Lead::create(['empresa_id' => $empresa->id, 'nome' => 'Maria', 'telefone' => '+5547999993333']);
        $fields = app(CustomFieldService::class);

        $fields->define($empresa, 'lead', 'tipo_imovel', 'Tipo de imóvel', 'enum', ['casa', 'apartamento']);
        $fields->define($empresa, 'lead', 'orcamento', 'Orçamento', 'number');

        $fields->set($empresa, 'lead', $lead->id, 'tipo_imovel', 'apartamento');
        $fields->set($empresa, 'lead', $lead->id, 'orcamento', 350000);
        $this->assertEquals(['tipo_imovel' => 'apartamento', 'orcamento' => 350000], $fields->allFor($empresa, 'lead', $lead->id));

        // Invalid enum value and invalid number type rejected.
        foreach ([['tipo_imovel', 'castelo'], ['orcamento', 'muito dinheiro']] as [$k, $v]) {
            try {
                $fields->set($empresa, 'lead', $lead->id, $k, $v);
                $this->fail("Expected InvalidArgumentException for {$k}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // Workflow action writes typed custom field from workflow state.
        $wf = app(WorkflowService::class)->create($empresa, 'Salvar Imóvel', [
            'entry_step' => 'gravar',
            'steps' => [
                'gravar' => [
                    'type' => 'action',
                    'action' => 'set_custom_field',
                    'params' => ['entity_type' => 'lead', 'key' => 'tipo_imovel', 'from_state' => 'imovel_escolhido'],
                    'next' => 'fim',
                ],
                'fim' => ['type' => 'end'],
            ],
        ]);
        app(WorkflowService::class)->publish($wf);

        $run = app(WorkflowEngine::class)->start($empresa, $wf, ['imovel_escolhido' => 'casa'], null, $lead);
        $this->assertSame(WorkflowRun::STATUS_SUCCEEDED, $run->status);
        $this->assertSame('casa', $fields->allFor($empresa, 'lead', $lead->id)['tipo_imovel']);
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
        $this->sent = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));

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

    private function sentBody(int $index = 0): array
    {
        return json_decode((string) $this->sent[$index]['request']->getBody(), true);
    }
}
