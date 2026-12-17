<?php

namespace Tests\Feature;

use Anthropic\Client as AnthropicClient;
use App\Jobs\GenerateTenantBriefingPreview;
use App\Livewire\Admin\CreateTenantWizard;
use App\Livewire\Platform\AgentsManager;
use App\Livewire\Platform\IntegrationsManager;
use App\Livewire\Platform\KnowledgeManager;
use App\Livewire\Platform\TemplatesAndFieldsManager;
use App\Livewire\Platform\WorkflowsManager;
use App\Models\AgencyProject;
use App\Models\Agent;
use App\Models\ApiUsage;
use App\Models\AuditLog;
use App\Models\CustomFieldDefinition;
use App\Models\Document;
use App\Models\Domain;
use App\Models\Empresa;
use App\Models\Integration;
use App\Models\TenantQuota;
use App\Models\Tool;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Services\Admin\AiAutoSetupService;
use App\Services\Costs\UsageMeter;
use App\Services\Tools\IntegrationHub;
use App\Services\Workflows\WorkflowEngine;
use App\Services\Workflows\WorkflowService;
use App\Support\Net\DnsResolver;
use App\Support\Net\SafeHttp;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class AiAutoSetupAndRecommendedImprovementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_reviewed_ai_briefing_creates_inactive_tenant_with_agent_and_workflow_drafts(): void
    {
        $superadmin = $this->createSuperadmin();
        $requests = [];

        $this->fakeClaude([[
            'resumo_executivo' => 'Cria a Clínica Sorriso com atendente odontológico, base de convênios, triagem de urgência e subdomínio.',
            'empresa_nome' => 'Clínica Sorriso Total',
            'country' => 'BR',
            'cidade' => 'Joinville - SC',
            'whatsapp' => '+5547999112233',
            'descricao_empresa' => 'Clínica odontológica completa.',
            'template_slug' => 'atendimento',
            'modulos' => ['dashboard', 'leads', 'chat', 'agenda', 'empresa'],
            'owner_name' => 'Dr. Marcos Silva',
            'owner_email' => 'marcos@sorrisototal.example',
            'domain_hostname' => 'sorriso.plataforma.example',
            'domain_tipo' => Domain::TYPE_TENANT_SUBDOMAIN,
            'monthly_cost_usd_limit' => 30.0,
            'implantation_fee_brl' => 1200.0,
            'agent' => [
                'nome' => 'Recepcionista Sorriso',
                'tipo' => Agent::TIPO_ATENDIMENTO,
                'objetivo' => 'Agendar consultas odontológicas e tirar dúvidas de convênios.',
                'tom' => 'acolhedor e claro',
                'instrucoes' => 'Atenda pacientes da Clínica Sorriso Total com educação. Informe convênios da base de conhecimento e agende avaliações.',
                'tier' => 'quality',
                'catalogo' => false,
                'handoff' => true,
            ],
            'knowledge_documents' => [
                ['titulo' => 'Convênios Aceitos', 'conteudo' => 'Aceitamos Unimed, Bradesco Dental e atendimento particular.'],
                ['titulo' => 'Horário de Funcionamento', 'conteudo' => 'Segunda a sexta das 8h às 18h.'],
            ],
            'custom_fields' => [
                ['key' => 'plano_saude', 'label' => 'Plano de Saúde', 'field_type' => 'string'],
            ],
            'workflow_handoff_keyword' => 'emergencia',
        ]], requests: $requests);

        $wizard = Livewire::actingAs($superadmin)
            ->test(CreateTenantWizard::class)
            ->call('openAiMode')
            ->assertSet('aiMode', true)
            ->set('aiBriefing', 'Cria a Clínica Sorriso Total em Joinville, dono Dr. Marcos marcos@sorrisototal.example, aceita Unimed e Bradesco, subdomínio sorriso.plataforma.example, se falar emergencia transfere para humano.')
            ->call('confirmAiPlan')->assertHasErrors('aiBriefing')
            ->call('analyzeBriefing')
            ->call('refreshAiPreview')
            ->assertHasNoErrors()
            ->assertSet('aiPlanPreview.empresa_nome', 'Clínica Sorriso Total');
        $body = json_decode((string) $requests[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(12288, $body['max_tokens']);

        $this->assertDatabaseMissing('empresas', ['nome' => 'Clínica Sorriso Total']);

        $wizard->set('aiPlanPreview.empresa_nome', 'Clínica Sorriso Total Revisada')
            ->call('confirmAiPlan')
            ->assertHasNoErrors()
            ->assertSee('Projeto criado em rascunho')
            ->assertSee('Checklist de homologação')
            ->assertSee('Clínica Sorriso Total Revisada')
            ->assertSee('sorriso.plataforma.example')
            ->assertSee('TXT');

        $empresa = Empresa::where('nome', 'Clínica Sorriso Total Revisada')->firstOrFail();
        $owner = User::where('email', 'marcos@sorrisototal.example')->firstOrFail();
        $this->assertSame($owner->id, (int) $empresa->user_id);
        $this->assertFalse((bool) $empresa->bot_ativo);
        $this->assertFalse($empresa->agent_engine_ativo);
        $this->assertDatabaseHas('agency_projects', [
            'empresa_id' => $empresa->id, 'status' => 'draft', 'template_slug' => 'atendimento', 'domain_required' => true,
        ]);

        $agent = Agent::where('empresa_id', $empresa->id)->sole();
        $this->assertSame('Recepcionista Sorriso', $agent->nome);
        $this->assertNull($agent->published_version_id);
        $this->assertStringContainsString('Clínica Sorriso Total', $agent->versions()->where('status', 'draft')->sole()->config['instrucoes']);

        $this->assertSame(2, Document::where('empresa_id', $empresa->id)->count());
        $this->assertTrue(CustomFieldDefinition::where('empresa_id', $empresa->id)->where('key', 'plano_saude')->exists());

        $workflow = Workflow::where('empresa_id', $empresa->id)->sole();
        $this->assertNull($workflow->published_version_id);
        $this->assertSame('draft', $workflow->versions()->sole()->status);

        $domain = Domain::where('empresa_id', $empresa->id)->where('hostname', 'sorriso.plataforma.example')->firstOrFail();
        $this->assertSame(Domain::STATUS_PENDING, $domain->status);

        $quota = TenantQuota::where('empresa_id', $empresa->id)->sole();
        $this->assertEqualsWithDelta(30.0, (float) $quota->monthly_cost_usd_limit, 0.001);
        $this->assertSame(120000, $quota->implantation_fee_cents);

        // Anthropic setup call is metered under origem = setup_ia.
        $this->assertTrue(ApiUsage::where('servico', 'anthropic')->where('origem', 'setup_ia')->exists());
        $this->assertTrue(AuditLog::where('action', 'superadmin.tenant_auto_created_by_ai')->where('empresa_id', $empresa->id)->exists());
    }

    public function test_project_briefing_creates_reviewed_agents_and_wired_workflows_with_homologation_notes(): void
    {
        Storage::fake('public');
        $primary = [
            'nome' => 'Recepção Aurora', 'tipo' => Agent::TIPO_ATENDIMENTO,
            'objetivo' => 'Triar o atendimento', 'tom' => 'Claro', 'instrucoes' => 'Identifique o veículo e o serviço.',
            'tier' => 'quality', 'catalogo' => false, 'handoff' => true,
        ];
        $triage = json_encode([
            'entry_step' => 'classificar',
            'steps' => [
                'classificar' => ['type' => 'ai_decision', 'agent_key' => 'garantia', 'prompt' => 'Classifique a solicitação de garantia.',
                    'routes' => ['garantia' => 'encaminhar', 'outro' => 'fim'], 'fallback_step' => 'fim'],
                'encaminhar' => ['type' => 'handoff', 'motivo' => 'Avaliar garantia com a oficina.'],
                'fim' => ['type' => 'end'],
            ],
        ], JSON_THROW_ON_ERROR);
        $this->fakeClaude([[
            'empresa_nome' => 'Oficina Aurora', 'template_slug' => 'atendimento', 'agent' => $primary,
            'project_json' => json_encode([
                'company_profile' => [
                    'nome_vendedor' => 'Equipe Aurora',
                    'tipo_cliente_alvo' => 'Oficinas e frotistas',
                    'oferta_principal' => 'Revisão de veículos',
                    'diferencial' => 'Diagnóstico documentado',
                    'provas_sociais' => ['Portfólio disponível no site institucional.'],
                    'contexto_comercial' => ['decisor_alvo' => 'Gestor de frota', 'modulos' => 'Diagnóstico e revisão'],
                    'abordagens_segmento' => [['segmentos' => 'Frotas', 'foco' => 'Pergunte sobre paradas.']],
                    'agenda' => ['agenda_dias' => [1, 3], 'agenda_inicio' => '10:00', 'agenda_duracao' => 45, 'agenda_antecedencia_horas' => 0],
                ],
                'additional_agents' => [
                    ['key' => 'garantia', 'nome' => 'Analista de garantia', 'tipo' => Agent::TIPO_ESPECIALISTA,
                        'ferramentas' => ['transferir_atendimento'],
                        'instrucoes' => 'Pergunte a data do serviço e encaminhe à oficina.'] + $primary,
                    ['key' => 'orcamento', 'nome' => 'Consultor de orçamento', 'tipo' => Agent::TIPO_ESPECIALISTA,
                        'instrucoes' => 'Colete modelo, ano e sintoma.'] + $primary,
                ],
                'workflows' => [
                    ['nome' => 'Triagem de garantia', 'objetivo' => 'Encaminhar pedidos de garantia.', 'trigger_type' => 'message.received',
                        'definition' => json_decode($triage, true, flags: JSON_THROW_ON_ERROR)],
                    ['nome' => 'Recepção de novo lead', 'objetivo' => 'Registrar a entrada.', 'trigger_type' => 'lead.created',
                        'definition' => [
                            'entry_step' => 'registrar',
                            'steps' => [
                                'registrar' => ['type' => 'action', 'action' => 'log_note', 'params' => ['note' => 'Novo contato'], 'next' => 'fim'],
                                'fim' => ['type' => 'end'],
                            ],
                        ]],
                ],
                'suggestions' => [['titulo' => 'Integrar agenda da oficina', 'uso' => 'Consultar janelas de revisão.', 'requisitos' => 'Conectar a agenda autorizada.']],
                'test_scenarios' => [['mensagem' => 'Voltei porque a peça falhou.', 'resultado' => 'Transferir para a equipe.']],
            ], JSON_THROW_ON_ERROR),
        ]]);

        $wizard = Livewire::actingAs($this->createSuperadmin())->test(CreateTenantWizard::class)
            ->call('openAiMode')
            ->set('aiBriefing', 'Oficina Aurora, com especialistas em orçamento e garantia. Encaminhe garantias para a equipe.')
            ->call('analyzeBriefing')->call('refreshAiPreview')->assertHasNoErrors()
            ->assertSee('Integrar agenda da oficina')->assertSee('Cenários de homologação')
            ->assertSee('Consultor de orçamento')->assertSee('Recepção de novo lead')
            ->assertSet('aiPlanPreview.company_profile.diferencial', 'Diagnóstico documentado');
        $this->assertDatabaseMissing('empresas', ['nome' => 'Oficina Aurora']);

        $wizard->set('aiPlanPreview.workflows.0.definition_json', str_replace('"garantia","prompt"', '"externo","prompt"', $triage))
            ->call('confirmAiPlan')->assertHasErrors('aiBriefing')
            ->assertSee('Selecione um agente deste projeto');
        $this->assertDatabaseMissing('empresas', ['nome' => 'Oficina Aurora']);

        $wizard->set('aiPlanPreview.workflows.0.definition_json', $triage)
            ->set('aiPlanPreview.workflows.0.nome', 'Garantia revisada')
            ->set('aiPlanPreview.additional_agents.0.instrucoes', 'Colete a ordem de serviço antes de transferir.')
            ->set('aiPlanPreview.company_profile.diferencial', 'Diagnóstico com laudo')
            ->set('aiPlanPreview.agent.ferramentas', ['consultar_agenda', 'agendar_reuniao'])
            ->set('aiPlanPreview.modulos', ['agenda', 'empresa', 'prospeccao', 'simulador'])
            ->set('companyLogo', UploadedFile::fake()->image('logo.png'))
            ->call('addSalesMaterial')
            ->set('salesMaterials.0.title', 'Laudo de diagnóstico')
            ->set('salesMaterials.0.description', 'Amostra aprovada para atendimento.')
            ->set('salesMaterials.0.file', UploadedFile::fake()->image('laudo.jpg'))
            ->call('confirmAiPlan')->assertHasNoErrors()->assertSee('Garantia revisada');

        $empresa = Empresa::where('nome', 'Oficina Aurora')->sole();
        $this->assertFalse((bool) $empresa->bot_ativo);
        $this->assertFalse($empresa->agent_engine_ativo);
        $this->assertFalse($empresa->agenda_ativa);
        $this->assertSame([1, 3], $empresa->agenda_dias);
        $this->assertSame(45, $empresa->agenda_duracao);
        $this->assertSame(0, $empresa->agenda_antecedencia_horas);
        $this->assertSame('Diagnóstico com laudo', $empresa->diferencial);
        $this->assertSame(['Portfólio disponível no site institucional.'], $empresa->provas_sociais);
        $this->assertSame('Gestor de frota', $empresa->contexto_comercial['decisor_alvo']);
        $this->assertSame('Frotas', $empresa->abordagens_segmento[0]['segmentos']);
        $this->assertEqualsCanonicalizing(['dashboard', 'agenda', 'empresa', 'prospeccao', 'simulador'], $empresa->modulos_habilitados);
        Storage::disk('public')->assertExists($empresa->logo);
        $material = $empresa->salesMaterials()->sole();
        $this->assertSame('Laudo de diagnóstico', $material->titulo);
        Storage::disk('public')->assertExists($material->path);
        $knowledge = Document::where('empresa_id', $empresa->id)->where('titulo', 'Perfil comercial do briefing')->sole();
        $this->assertStringContainsString('Diagnóstico com laudo', $knowledge->content);
        $agents = Agent::where('empresa_id', $empresa->id)->get()->keyBy('nome');
        $this->assertCount(3, $agents);
        $this->assertSame([null, null, null], $agents->pluck('published_version_id')->all());
        $specialist = $agents['Analista de garantia'];
        $this->assertSame(['transferir_atendimento'], $specialist->tools()->pluck('name')->all());
        $this->assertEqualsCanonicalizing(
            ['consultar_agenda', 'agendar_reuniao'],
            $agents['Recepção Aurora']->tools()->pluck('name')->all(),
        );
        $this->assertSame(2, $agents['Recepção Aurora']->versions()->where('status', 'draft')->sole()->config['limites']['max_tool_calls']);
        $this->assertTrue((bool) $empresa->tools()->where('name', 'agendar_reuniao')->sole()->requires_approval);
        $this->assertSame([$knowledge->knowledge_base_id], $specialist->versions()->sole()->config['base_conhecimento_ids']);
        $this->assertSame('Colete a ordem de serviço antes de transferir.', $specialist->versions()->sole()->config['instrucoes']);
        $this->assertEqualsCanonicalizing(
            [$specialist->id, $agents['Consultor de orçamento']->id],
            $agents['Recepção Aurora']->versions()->where('status', 'draft')->sole()->config['delegados_permitidos'],
        );

        $flows = Workflow::where('empresa_id', $empresa->id)->get()->keyBy('nome');
        $this->assertCount(2, $flows);
        $this->assertSame([null, null], $flows->pluck('published_version_id')->all());
        $this->assertSame('Encaminhar pedidos de garantia.', $flows['Garantia revisada']->descricao);
        $this->assertSame($specialist->id, $flows['Garantia revisada']->versions()->sole()->definition['steps']['classificar']['agent_id']);
        $this->assertSame('lead.created', $flows['Recepção de novo lead']->trigger_type);

        $project = AgencyProject::where('empresa_id', $empresa->id)->sole();
        $this->assertSame(AgencyProject::DRAFT, $project->status);
        $this->assertSame('Integrar agenda da oficina', $project->briefing_notes['suggestions'][0]['titulo']);
        $this->assertSame('Transferir para a equipe.', $project->briefing_notes['test_scenarios'][0]['resultado']);
    }

    public function test_truncated_tenant_briefing_keeps_input_and_reports_incomplete_response(): void
    {
        config(['services.anthropic.key' => 'test-key']);
        $this->fakeClaude([['empresa_nome' => 'Parcial']], stopReason: 'max_tokens');
        $briefing = 'Crie a empresa Oficina Exemplo e um agente que recebe pedidos de revisão.';

        Livewire::actingAs($this->createSuperadmin())
            ->test(CreateTenantWizard::class)
            ->call('openAiMode')
            ->set('aiBriefing', $briefing)
            ->call('analyzeBriefing')
            ->call('refreshAiPreview')
            ->assertHasErrors('aiBriefing')
            ->assertSet('aiBriefing', $briefing)
            ->assertSet('aiPlanPreview', null)
            ->assertSee('A Anthropic não retornou uma prévia completa.');
        $this->assertDatabaseMissing('empresas', ['nome' => 'Parcial']);
    }

    public function test_long_briefing_is_queued_and_delivered_without_losing_the_end(): void
    {
        Queue::fake([GenerateTenantBriefingPreview::class]);
        $requests = [];
        $this->fakeClaude([['empresa_nome' => 'Oficina Longa']], requests: $requests);
        $limit = AiAutoSetupService::TENANT_BRIEFING_LIMIT;
        $lastRequirement = ' Encaminhe os pedidos de garantia ao supervisor.';
        $briefing = 'Oficina Longa. ' . str_repeat('á', $limit - mb_strlen('Oficina Longa. ' . $lastRequirement)) . $lastRequirement;

        $wizard = Livewire::actingAs($this->createSuperadmin())->test(CreateTenantWizard::class)
            ->call('openAiMode')
            ->set('aiBriefing', $briefing . '!')
            ->call('analyzeBriefing')->assertHasErrors('aiBriefing')->assertSee('50.000 caracteres');
        Queue::assertNothingPushed();

        $wizard->set('aiBriefing', $briefing)
            ->call('analyzeBriefing')->assertHasNoErrors()
            ->assertSee('Gerando prévia...')
            ->call('refreshAiPreview')
            ->assertSet('aiPlanPreview', null);
        $this->assertSame([], $requests);
        $job = Queue::pushed(GenerateTenantBriefingPreview::class)->sole();
        $job->handle(app(AiAutoSetupService::class));

        $wizard->call('refreshAiPreview')->assertHasNoErrors()
            ->assertSet('aiPreviewRequest', null)
            ->assertSet('aiPlanPreview.empresa_nome', 'Oficina Longa')
            ->assertSee('Prévia Pronta');
        $body = json_decode((string) $requests[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertStringEndsWith($lastRequirement, $body['messages'][0]['content']);
        $this->assertDatabaseMissing('empresas', ['nome' => 'Oficina Longa']);
    }

    public function test_ai_revision_preserves_manual_edits_and_rejects_an_invalid_graph_before_confirmation(): void
    {
        $requests = [];
        $workflow = [
            'nome' => 'Triagem da oficina',
            'objetivo' => 'Receber pedidos de garantia',
            'trigger_type' => 'manual',
            'definition' => [
                'entry_step' => 'fim',
                'steps' => ['fim' => ['type' => 'end']],
            ],
        ];
        $invalidWorkflow = array_replace_recursive($workflow, [
            'definition' => [
                'entry_step' => 'classificar',
                'steps' => ['classificar' => ['type' => 'ai_decision', 'agent_key' => 'inexistente']],
            ],
        ]);
        $revisedWorkflow = array_replace($workflow, ['nome' => 'Triagem supervisionada']);
        $this->fakeClaude([
            [
                'empresa_nome' => 'Oficina Aurora', 'template_slug' => 'atendimento',
                'agent' => [
                    'nome' => 'Bia', 'tipo' => Agent::TIPO_ATENDIMENTO, 'tom' => 'Cordial',
                    'instrucoes' => 'Peça o modelo e o ano do veículo.',
                ],
                'project_json' => json_encode([
                    'additional_agents' => [], 'workflows' => [$workflow],
                    'suggestions' => [['titulo' => 'Agenda', 'uso' => 'Consultar horários.', 'requisitos' => 'Conectar a agenda.']],
                    'test_scenarios' => [],
                ], JSON_THROW_ON_ERROR),
            ],
            ['changes_json' => json_encode(['workflows' => [$invalidWorkflow]], JSON_THROW_ON_ERROR)],
            ['changes_json' => json_encode([
                'agent' => ['tom' => 'Direto e calmo'],
                'company_profile' => ['contexto_comercial' => ['decisor_alvo' => 'Gestor da frota']],
                'workflows' => [$revisedWorkflow],
            ], JSON_THROW_ON_ERROR)],
        ], requests: $requests);

        $wizard = Livewire::actingAs($this->createSuperadmin())->test(CreateTenantWizard::class)
            ->call('openAiMode')
            ->set('aiBriefing', 'A Oficina Aurora recebe pedidos de garantia pelo WhatsApp.')
            ->call('analyzeBriefing')->call('refreshAiPreview')->assertHasNoErrors()
            ->assertSee('Editar prévia com IA')
            ->set('aiPlanPreview.empresa_nome', 'Oficina Aurora Revisada')
            ->set('aiPlanPreview.company_profile.diferencial', 'Laudo por escrito')
            ->set('aiPlanPreview.company_profile.contexto_comercial.regiao_atendimento', 'Curitiba')
            ->set('aiPlanPreview.agent.instrucoes', 'Peça também o número da ordem de serviço.');
        $currentPlan = $wizard->get('aiPlanPreview');
        $instructions = 'Ajuste o tom e renomeie o fluxo de triagem.';

        $wizard->call('reviseAiPreview')->assertHasErrors('aiRevisionInstructions')
            ->set('aiRevisionInstructions', str_repeat('á', AiAutoSetupService::TENANT_REVISION_LIMIT + 1))
            ->call('reviseAiPreview')->assertHasErrors('aiRevisionInstructions');
        $this->assertCount(1, $requests);

        Queue::fake([GenerateTenantBriefingPreview::class]);
        $wizard->set('aiRevisionInstructions', $instructions)
            ->call('reviseAiPreview')->assertHasNoErrors()
            ->assertSee('A IA está aplicando os ajustes.')
            ->call('confirmAiPlan')
            ->call('refreshAiPreview')
            ->assertSet('aiPlanPreview', $currentPlan);
        $this->assertDatabaseMissing('empresas', ['nome' => 'Oficina Aurora Revisada']);
        Queue::pushed(GenerateTenantBriefingPreview::class)->sole()->handle(app(AiAutoSetupService::class));

        $wizard->call('refreshAiPreview')->assertHasErrors('aiRevisionInstructions')
            ->assertSee('Selecione um agente deste projeto')
            ->assertSet('aiRevisionInstructions', $instructions)
            ->assertSet('aiPlanPreview', $currentPlan)
            ->call('reviseAiPreview')->assertHasNoErrors();
        Queue::pushed(GenerateTenantBriefingPreview::class)->last()->handle(app(AiAutoSetupService::class));

        $wizard->call('refreshAiPreview')->assertHasNoErrors()
            ->assertSee('Prévia atualizada pela IA.')
            ->assertSet('aiRevisionInstructions', '')
            ->assertSet('aiPlanPreview.empresa_nome', 'Oficina Aurora Revisada')
            ->assertSet('aiPlanPreview.company_profile.diferencial', 'Laudo por escrito')
            ->assertSet('aiPlanPreview.company_profile.contexto_comercial.regiao_atendimento', 'Curitiba')
            ->assertSet('aiPlanPreview.company_profile.contexto_comercial.decisor_alvo', 'Gestor da frota')
            ->assertSet('aiPlanPreview.agent.tom', 'Direto e calmo')
            ->assertSet('aiPlanPreview.agent.instrucoes', $currentPlan['agent']['instrucoes'])
            ->assertSet('aiPlanPreview.suggestions', $currentPlan['suggestions'])
            ->assertSet('aiPlanPreview.workflows.0.nome', 'Triagem supervisionada');
        $body = json_decode((string) $requests[2]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $context = json_decode($body['messages'][0]['content'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($currentPlan, $context['preview']);
        $this->assertSame($instructions, $context['instructions']);
        $this->assertDatabaseMissing('empresas', ['nome' => 'Oficina Aurora Revisada']);

        $wizard->call('confirmAiPlan')->assertHasNoErrors();
        $empresa = Empresa::where('nome', 'Oficina Aurora Revisada')->sole();
        $this->assertDatabaseHas('workflows', ['empresa_id' => $empresa->id, 'nome' => 'Triagem supervisionada']);
    }

    public function test_unprocessed_preview_expires_and_leaves_the_briefing_available_to_retry(): void
    {
        Queue::fake([GenerateTenantBriefingPreview::class]);
        $briefing = 'Oficina Aurora atende pelo WhatsApp e recebe pedidos de orçamento.';
        $wizard = Livewire::actingAs($this->createSuperadmin())->test(CreateTenantWizard::class)
            ->call('openAiMode')
            ->set('aiBriefing', $briefing)
            ->call('analyzeBriefing')
            ->assertSee('Gerando prévia...');

        $this->travel(4)->minutes();
        $wizard->call('refreshAiPreview')
            ->assertHasErrors('aiBriefing')
            ->assertSet('aiBriefing', $briefing)
            ->assertSet('aiPreviewRequest', null)
            ->assertSee('A solicitação expirou.')
            ->assertSee('Seu briefing foi mantido.')
            ->call('analyzeBriefing')->assertHasNoErrors();
        Queue::assertPushed(GenerateTenantBriefingPreview::class, 2);
    }

    public function test_ai_auto_setup_transcribes_uploaded_audio_into_briefing(): void
    {
        config([
            'transcription.provider' => 'openai',
            'transcription.providers.openai.key' => 'sk-test-audio',
            'transcription.providers.openai.base_url' => 'https://api.openai.test/v1',
            'transcription.providers.openai.model' => 'gpt-4o-mini-transcribe',
        ]);

        Http::fake([
            'api.openai.test/*' => Http::response(['text' => 'Crie a Padaria Pão Quente em Blumenau com atendimento rápido no WhatsApp.'], 200),
        ]);

        $superadmin = $this->createSuperadmin();
        $fakeAudio = UploadedFile::fake()->createWithContent('briefing.ogg', str_repeat('OggS', 200));

        Livewire::actingAs($superadmin)
            ->test(CreateTenantWizard::class)
            ->call('openAiMode')
            ->set('audioFile', $fakeAudio)
            ->assertHasNoErrors()
            ->assertSet('aiBriefing', 'Crie a Padaria Pão Quente em Blumenau com atendimento rápido no WhatsApp.')
            ->assertSee('Revise o briefing e gere a prévia.');
    }

    public function test_agents_manager_keeps_generated_agent_in_draft_after_review(): void
    {
        $superadmin = $this->createSuperadmin();
        $owner = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = Empresa::create([
            'user_id' => $owner->id,
            'nome' => 'Auto Peças Sul',
            'slug' => 'auto-pecas-sul-' . Str::lower(Str::random(5)),
            'ativo' => true,
            'diferencial' => 'Conferência de compatibilidade por chassi',
        ]);
        $tool = app(IntegrationHub::class)->registerTool($empresa, [
            'name' => 'transferir_atendimento',
            'description' => 'Encaminha para o especialista de peças.',
            'handler_type' => Tool::HANDLER_INTERNAL,
            'operation' => ['action' => 'handoff'],
            'input_schema' => ['type' => 'object'],
            'risk' => Tool::RISK_WRITE_SAFE,
        ]);

        $requests = [];
        $this->fakeClaude([[
            'nome' => 'Consultor de Peças',
            'tipo' => Agent::TIPO_ATENDIMENTO,
            'objetivo' => 'Identificar modelo/ano do veículo e consultar disponibilidade da peça.',
            'tom' => 'direto e prestativo',
            'instrucoes' => 'Sempre pergunte marca, modelo e ano do carro antes de confirmar compatibilidade.',
            'tier' => 'fast',
            'catalogo' => true,
            'handoff' => true,
            'max_caracteres' => 280,
            'ferramentas' => ['transferir_atendimento', 'consultar_agenda'],
        ]], requests: $requests);

        $form = Livewire::actingAs($superadmin)
            ->test(AgentsManager::class, ['empresa' => $empresa])
            ->set('aiBriefing', 'Quero um agente rápido para vender autopeças perguntando modelo e ano do carro.')
            ->call('generateDraftFromBriefing')
            ->assertHasNoErrors()
            ->assertSet('novoTier', 'fast')
            ->assertSet('novasFerramentas', ['transferir_atendimento'])
            ->assertSee('Criar rascunho');
        $this->assertFalse(Agent::where('empresa_id', $empresa->id)->exists());
        $body = json_decode((string) $requests[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('Conferência de compatibilidade por chassi', $body['messages'][0]['content']);

        $form->set('novoNome', 'Consultor de Peças Revisado')
            ->call('createAgent')
            ->assertHasNoErrors();

        $agent = Agent::where('empresa_id', $empresa->id)->sole();
        $this->assertSame('Consultor de Peças Revisado', $agent->nome);
        $this->assertNull($agent->publishedVersion());
        $this->assertSame('fast', $agent->versions()->sole()->config['tier']);
        $this->assertSame($tool->id, $agent->tools()->sole()->id);
        $this->assertSame(2, $agent->versions()->sole()->config['limites']['max_tool_calls']);
    }

    public function test_studio_transcribes_audio_and_generates_editable_workflow_draft(): void
    {
        $empresa = $this->createStudioCompany();
        $superadmin = $this->createSuperadmin();
        config([
            'transcription.provider' => 'openai',
            'transcription.providers.openai.key' => 'sk-test-audio',
            'transcription.providers.openai.base_url' => 'https://api.openai.test/v1',
            'transcription.providers.openai.model' => 'gpt-4o-mini-transcribe',
        ]);
        Http::fake([
            'api.openai.test/*' => Http::response(['text' => 'Encaminhe mensagens de cobrança para o financeiro.']),
        ]);
        $this->fakeClaude([[
            'name' => 'Triagem de cobrança',
            'trigger' => 'message.received',
            'definition_json' => json_encode(['entry_step' => 'triagem', 'steps' => [
                'triagem' => ['type' => 'condition', 'field' => 'message', 'op' => 'contains', 'value' => 'cobrança', 'then' => 'financeiro', 'else' => 'fim'],
                'financeiro' => ['type' => 'handoff', 'motivo' => 'Cobrança', 'mensagem' => 'Vou encaminhar ao financeiro.'],
                'fim' => ['type' => 'end'],
            ]]),
        ]]);

        $form = Livewire::actingAs($superadmin)->test(WorkflowsManager::class, ['empresa' => $empresa])
            ->set('aiAudio', UploadedFile::fake()->createWithContent('briefing.ogg', str_repeat('OggS', 200)))
            ->assertSet('aiBriefing', 'Encaminhe mensagens de cobrança para o financeiro.')
            ->call('generateWorkflowDraft')
            ->assertHasNoErrors()
            ->assertSee('Passos propostos')
            ->assertSee('financeiro');
        $this->assertFalse($empresa->workflows()->exists());
        $form->set('novoNome', 'Financeiro')->call('createWorkflow')->assertHasNoErrors();
        $workflow = $empresa->workflows()->sole();
        $this->assertSame('Financeiro', $workflow->nome);
        $this->assertNull($workflow->publishedVersion());
        $this->assertSame('financeiro', $workflow->versions()->sole()->definition['steps']['triagem']['then']);
    }

    public function test_studio_saves_reviewed_integration_and_write_tool_paused(): void
    {
        $empresa = $this->createStudioCompany();
        $this->app->instance(DnsResolver::class, new class extends DnsResolver {
            public function resolve(string $host): array
            {
                return $host === 'api.erp.example' ? ['93.184.216.34'] : [];
            }
        });
        $this->fakeClaude([
            ['name' => 'ERP', 'base_url' => 'https://api.erp.example', 'auth_type' => 'bearer', 'auth_header' => '', 'health_path' => '/health'],
            ['name' => 'criar_orcamento', 'description' => 'Cria orçamento no ERP', 'handler' => 'http',
                'method' => 'POST', 'path' => '/orcamentos', 'action' => '',
                'schema_json' => '{"type":"object","properties":{"sku":{"type":"string"}},"required":["sku"]}'],
        ]);

        $form = Livewire::actingAs($this->createSuperadmin())->test(IntegrationsManager::class, ['empresa' => $empresa])
            ->set('aiBriefing', 'ERP em https://api.erp.example com Bearer e /health')
            ->call('generateIntegrationDraft')
            ->assertHasNoErrors()
            ->assertSet('intSecretToken', '')
            ->assertSet('intBaseUrl', 'https://api.erp.example');
        $this->assertFalse($empresa->integrations()->exists());
        $form->set('intSecretToken', 'reviewed-secret')->call('createIntegration')->assertHasNoErrors();
        $integration = $empresa->integrations()->sole();
        $this->assertFalse($integration->ativo);
        $this->assertSame('reviewed-secret', $integration->credentials_encrypted['token']);
        $this->assertNull($integration->last_tested_at);

        $form->set('aiBriefing', 'Crie orçamento usando POST /orcamentos e SKU')
            ->call('generateToolDraft')
            ->assertHasNoErrors()
            ->assertSet('toolIntegrationId', null)
            ->assertSet('toolRisk', Tool::RISK_WRITE_CRITICAL);
        $this->assertFalse(Tool::where('empresa_id', $empresa->id)->exists());
        $form->set('toolIntegrationId', $integration->id)
            ->set('toolRisk', Tool::RISK_READ_ONLY)
            ->call('registerTool')->assertHasNoErrors();
        $tool = Tool::where('empresa_id', $empresa->id)->sole();
        $this->assertFalse($tool->ativo);
        $this->assertTrue($tool->requires_approval);
    }

    public function test_studio_fills_knowledge_and_custom_field_forms_for_review(): void
    {
        $empresa = $this->createStudioCompany();
        $admin = $this->createSuperadmin();
        $this->fakeClaude([
            ['name' => 'Trocas', 'description' => 'Políticas de troca e devolução.'],
            ['entity' => 'lead', 'key' => 'urgencia', 'label' => 'Urgência', 'type' => 'enum',
                'options_csv' => 'Hoje, Esta semana', 'required' => true],
        ]);
        Livewire::actingAs($admin)->test(KnowledgeManager::class, ['empresa' => $empresa])
            ->set('aiBriefing', 'Crie base para política de trocas e devoluções.')
            ->call('generateKnowledgeDraft')
            ->assertHasNoErrors()
            ->assertSet('novaBaseNome', 'Trocas');
        Livewire::actingAs($admin)->test(TemplatesAndFieldsManager::class, ['empresa' => $empresa])
            ->set('aiBriefing', 'Crie um campo de urgência no lead.')
            ->call('generateFieldDraft')
            ->assertHasNoErrors()
            ->assertSet('fieldKey', 'urgencia')
            ->assertSet('optionsCsv', 'Hoje, Esta semana')
            ->assertSet('fieldRequired', true);
        $this->assertDatabaseMissing('knowledge_bases', ['empresa_id' => $empresa->id, 'nome' => 'Trocas']);
        $this->assertDatabaseMissing('custom_field_definitions', ['empresa_id' => $empresa->id, 'key' => 'urgencia']);
    }

    public function test_inline_domain_registration_on_post_creation_success_screen(): void
    {
        $superadmin = $this->createSuperadmin();

        Livewire::actingAs($superadmin)
            ->test(CreateTenantWizard::class)
            ->set('empresaNome', 'Escritório Ágil')
            ->set('ownerName', 'Clara Souza')
            ->set('ownerEmail', 'clara@agil.example')
            ->set('ownerPassword', 'SenhaSegura123')
            ->call('createTenant')
            ->assertHasNoErrors()
            ->set('quickDomainHostname', 'app.escritorioagil.example')
            ->set('quickDomainTipo', Domain::TYPE_TENANT_CUSTOM)
            ->call('registerCreatedDomain')
            ->assertHasNoErrors()
            ->assertSee('app.escritorioagil.example')
            ->assertSee('TXT')
            ->assertSee('CNAME');

        $empresa = Empresa::where('nome', 'Escritório Ágil')->firstOrFail();
        $this->assertDatabaseHas('domains', [
            'empresa_id' => $empresa->id,
            'hostname' => 'app.escritorioagil.example',
            'tipo' => Domain::TYPE_TENANT_CUSTOM,
        ]);
    }

    public function test_workflow_tool_step_executes_external_http_tool_deterministically_and_routes_on_result(): void
    {
        $dns = new class extends DnsResolver {
            public function resolve(string $host): array
            {
                return strtolower($host) === 'erp.cliente.example' ? ['93.184.216.34'] : [];
            }
        };
        $this->app->instance(DnsResolver::class, $dns);

        $this->app->instance(SafeHttp::class, new class($dns) extends SafeHttp {
            public function allows(string $url): bool
            {
                return str_starts_with($url, 'https://erp.cliente.example');
            }

            public function request(string $method, string $url, array $headers = [], array $query = [], ?array $json = null, int $timeout = 15, bool $requireHttps = true, int $maxBytes = self::MAX_BYTES): array
            {
                return [
                    'ok' => true,
                    'status' => 200,
                    'body' => json_encode(['sku' => $query['sku'] ?? 'N/A', 'disponivel' => true, 'qtd' => 14]),
                    'error' => null,
                    'blocked' => false,
                    'ambiguous' => false,
                ];
            }
        });

        $owner = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = Empresa::create([
            'user_id' => $owner->id,
            'nome' => 'Distribuidora Alfa',
            'slug' => 'dist-alfa-' . Str::lower(Str::random(5)),
            'ativo' => true,
        ]);

        $agent = Agent::create(['empresa_id' => $empresa->id, 'nome' => 'Atendente', 'ativo' => true]);
        $hub = app(IntegrationHub::class);
        $integration = $hub->createIntegration($empresa, [
            'nome' => 'ERP Estoque',
            'base_url' => 'https://erp.cliente.example',
            'auth_type' => Integration::AUTH_NONE,
        ]);
        $tool = $hub->registerTool($empresa, [
            'name' => 'consultar_estoque',
            'description' => 'Consulta estoque no ERP',
            'handler_type' => Tool::HANDLER_HTTP,
            'integration_id' => $integration->id,
            'operation' => ['method' => 'GET', 'path' => '/stock'],
            'input_schema' => [
                'type' => 'object',
                'properties' => ['sku' => ['type' => 'string']],
                'required' => ['sku'],
            ],
            'risk' => Tool::RISK_READ_ONLY,
        ]);
        $hub->attachToAgent($agent, $tool);

        $wf = app(WorkflowService::class)->create($empresa, 'Consulta Estoque ERP', [
            'entry_step' => 'buscar_erp',
            'steps' => [
                'buscar_erp' => [
                    'type' => 'tool',
                    'tool' => 'consultar_estoque',
                    'input_map' => ['sku' => 'state.sku_cliente'],
                    'save_to' => 'erp',
                    'next' => 'checar_disponivel',
                    'on_error' => 'erro_erp',
                ],
                'checar_disponivel' => [
                    'type' => 'condition',
                    'field' => 'erp.output.disponivel',
                    'op' => 'eq',
                    'value' => true,
                    'then' => 'marcar_ok',
                    'else' => 'erro_erp',
                ],
                'marcar_ok' => [
                    'type' => 'action',
                    'action' => 'set_state',
                    'params' => ['status_estoque' => 'confirmado'],
                    'next' => 'fim',
                ],
                'erro_erp' => [
                    'type' => 'action',
                    'action' => 'set_state',
                    'params' => ['status_estoque' => 'indisponivel'],
                    'next' => 'fim',
                ],
                'fim' => ['type' => 'end'],
            ],
        ]);
        app(WorkflowService::class)->publish($wf);

        $run = app(WorkflowEngine::class)->start($empresa, $wf, ['sku_cliente' => 'SKU-900']);

        $this->assertSame(WorkflowRun::STATUS_SUCCEEDED, $run->status);
        $this->assertTrue((bool) $run->state['erp']['ok']);
        $this->assertSame(14, $run->state['erp']['output']['qtd']);
        $this->assertSame('confirmado', $run->state['status_estoque']);
    }

    public function test_admin_can_export_anthropic_costs_csv_with_formula_protection_and_rbac(): void
    {
        $superadmin = $this->createSuperadmin();
        $regularUser = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = Empresa::create([
            'user_id' => $regularUser->id,
            'nome' => '=HYPERLINK("http://evil.test","Clinica")',
            'slug' => 'clinica-csv-' . Str::lower(Str::random(5)),
            'ativo' => true,
        ]);

        $meter = app(UsageMeter::class);
        $meter->within(['empresa_id' => $empresa->id, 'origem' => 'conversa'], fn () => $meter->claude('claude-sonnet-5-5', 50_000, 10_000));
        $meter->within(['empresa_id' => $empresa->id, 'origem' => 'busca'], fn () => $meter->places('text_search_enterprise'));

        $this->actingAs($regularUser)->get(route('admin.costs.export'))->assertForbidden();

        $response = $this->actingAs($superadmin)->get(route('admin.costs.export', ['dias' => 30]));
        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));

        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('Total Anthropic (USD)', $csv);
        $this->assertStringContainsString('Outras APIs (USD)', $csv);
        // Formula injection neutralized with leading apostrophe.
        $this->assertStringContainsString("'=HYPERLINK(", $csv);
    }

    private function createStudioCompany(): Empresa
    {
        return Empresa::create([
            'user_id' => User::factory()->create()->id,
            'nome' => 'Empresa do Estúdio',
            'slug' => 'empresa-estudio-' . Str::lower(Str::random(6)),
            'ativo' => true,
        ]);
    }

    private function createSuperadmin(): User
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $user->forceFill(['is_master_admin' => true])->save();

        return $user;
    }

    /** @param list<array<string, mixed>> $payloads */
    private function fakeClaude(array $payloads, string $stopReason = 'end_turn', ?array &$requests = null): void
    {
        $responses = array_map(
            fn (array $payload) => new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'msg_' . uniqid(),
                'type' => 'message',
                'role' => 'assistant',
                'model' => 'claude-sonnet-5-5',
                'content' => [['type' => 'text', 'text' => json_encode($payload, JSON_UNESCAPED_UNICODE)]],
                'stop_reason' => $stopReason,
                'stop_sequence' => null,
                'usage' => ['input_tokens' => 450, 'output_tokens' => 320],
            ])),
            $payloads,
        );

        $stack = HandlerStack::create(new MockHandler($responses));
        if ($requests !== null) {
            $stack->push(Middleware::history($requests));
        }
        $this->app->instance(AnthropicClient::class, new AnthropicClient(
            apiKey: 'fake-key',
            requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0],
        ));
    }
}
