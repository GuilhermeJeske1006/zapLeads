<?php

namespace Tests\Feature;

use App\Services\Workflows\WorkflowService;
use App\Services\Agents\AgentService;
use App\Livewire\Admin\EditCompanyWithAi;
use InvalidArgumentException;
use App\Services\Admin\StudioDraftGenerator;
use Anthropic\Client as AnthropicClient;
use App\Livewire\Platform\AgentsManager;
use App\Livewire\Platform\DomainsManager;
use App\Livewire\Platform\IntegrationsManager;
use App\Livewire\Platform\KnowledgeManager;
use App\Livewire\Platform\TemplatesAndFieldsManager;
use App\Livewire\Platform\WorkflowsManager;
use App\Livewire\SalesProfile;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Conversation;
use App\Models\CustomFieldDefinition;
use App\Models\CustomFieldValue;
use App\Models\Domain;
use App\Models\Empresa;
use App\Models\Integration;
use App\Models\KnowledgeBase;
use App\Models\Tool;
use App\Models\User;
use App\Models\Workflow;
use App\Support\Net\DnsResolver;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Every superadmin CRUD: normal create/edit, AI create/edit (fills the form only) and delete with its guards.
 */
class SuperadminCrudCompletenessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(DnsResolver::class, new class extends DnsResolver {
            public function resolve(string $host): array
            {
                return in_array(strtolower($host), ['erp.cliente.example', 'novo.cliente.example'], true) ? ['93.184.216.34'] : [];
            }
        });
    }

    public function test_agent_is_revised_by_ai_without_saving_and_deleted_only_when_paused_and_unreferenced(): void
    {
        $empresa = $this->company();
        $admin = $this->superadmin();
        $requests = [];
        $this->fakeClaude([[
            'nome' => 'Consultor',
            'tipo' => Agent::TIPO_ATENDIMENTO,
            'objetivo' => 'Vender peças',
            'tom' => 'formal',
            'instrucoes' => 'Pergunte sempre o ano do carro.',
            'tier' => 'quality',
            'catalogo' => true,
            'handoff' => true,
            'max_caracteres' => 300,
        ]], requests: $requests);

        $form = Livewire::actingAs($admin)->test(AgentsManager::class, ['empresa' => $empresa])
            ->set('novoNome', 'Consultor')
            ->set('novasInstrucoes', 'Instrução original')
            ->call('createAgent')
            ->set('aiEditBriefing', 'Deixe o tom formal e sempre pergunte o ano do carro.')
            ->call('reviseAgentWithAi')
            ->assertHasNoErrors()
            ->assertSet('tom', 'formal')
            ->assertSet('instrucoes', 'Pergunte sempre o ano do carro.')
            ->assertSet('aiEditBriefing', '');

        $agent = Agent::where('empresa_id', $empresa->id)->sole();
        $this->assertSame('Instrução original', $agent->versions()->latest('id')->first()->config['instrucoes']);
        $sent = (string) $requests[0]['request']->getBody();
        $this->assertStringContainsString('REGISTRO ATUAL', $sent);
        $this->assertStringContainsString('Instrução original', $sent);

        $form->call('saveDraft')->assertHasNoErrors();
        $this->assertSame('Pergunte sempre o ano do carro.', $agent->versions()->latest('id')->first()->config['instrucoes']);

        // Active agent cannot be deleted.
        $agent->update(['ativo' => true]);
        $form->call('deleteAgent', $agent->id)->assertHasErrors('acao');
        $this->assertModelExists($agent);

        // Delegated by another agent: blocked.
        $other = Agent::create(['empresa_id' => $empresa->id, 'nome' => 'Recepção', 'tipo' => Agent::TIPO_ATENDIMENTO, 'ativo' => false]);
        $other->versions()->create([
            'empresa_id' => $empresa->id, 'versao' => 1, 'status' => \App\Models\AgentVersion::DRAFT,
            'config' => ['instrucoes' => 'x', 'delegados_permitidos' => [$agent->id]],
        ]);
        $agent->update(['ativo' => false]);
        $form->call('deleteAgent', $agent->id)->assertHasErrors('acao');
        $this->assertModelExists($agent);

        $other->versions()->update(['config' => ['instrucoes' => 'x', 'delegados_permitidos' => []]]);
        $conversation = Conversation::create(['empresa_id' => $empresa->id, 'telefone' => '+5547999990000', 'agent_id' => $agent->id]);

        $form->call('deleteAgent', $agent->id)->assertHasNoErrors();
        $this->assertModelMissing($agent);
        $this->assertNull($conversation->fresh()->agent_id);
        $this->assertTrue(AuditLog::where('action', 'agent.deleted')->where('target_id', $agent->id)->exists());
    }

    public function test_workflow_is_revised_by_ai_and_deleted_only_when_paused(): void
    {
        $empresa = $this->company();
        $definition = ['entry_step' => 'inicio', 'steps' => ['inicio' => ['type' => 'end']]];
        $this->fakeClaude([[
            'name' => 'Cobrança revisada',
            'trigger' => 'message.received',
            'definition_json' => json_encode($definition),
        ]]);

        $form = Livewire::actingAs($this->superadmin())->test(WorkflowsManager::class, ['empresa' => $empresa])
            ->set('novoNome', 'Cobrança')
            ->set('novaDefinicaoJson', json_encode($definition))
            ->call('createWorkflow')
            ->set('aiEditBriefing', 'Renomeie para Cobrança revisada.')
            ->call('reviseWorkflowWithAi')
            ->assertHasNoErrors()
            ->assertSet('workflowNome', 'Cobrança revisada');

        $workflow = Workflow::where('empresa_id', $empresa->id)->sole();
        $this->assertSame('Cobrança', $workflow->nome);

        $workflow->update(['ativo' => true]);
        $form->call('deleteWorkflow', $workflow->id)->assertHasErrors('acao');
        $this->assertModelExists($workflow);

        $form->call('toggleWorkflow', $workflow->id);
        $this->assertFalse((bool) $workflow->fresh()->ativo);
        $form->call('deleteWorkflow', $workflow->id)->assertHasNoErrors();
        $this->assertModelMissing($workflow);
    }

    public function test_workflow_ai_revision_keeps_existing_agent_steps_and_refuses_new_ones(): void
    {
        $empresa = $this->company();
        $decision = ['type' => 'ai_decision', 'prompt' => 'Classifique.', 'routes' => ['fim' => 'fim'], 'fallback_step' => 'fim', 'agent_id' => 15];
        $current = ['entry_step' => 'classificar', 'steps' => ['classificar' => $decision, 'fim' => ['type' => 'end']]];
        $kept = $current;
        unset($kept['steps']['classificar']['agent_id']);
        $added = $current;
        $added['steps']['outra'] = $decision;
        $this->fakeClaude(array_map(fn (array $definition) => [
            'name' => 'Triagem', 'trigger' => 'message.received', 'definition_json' => json_encode($definition),
        ], [$kept, $added]));
        $this->actingAs($this->superadmin());
        $generate = fn () => app(StudioDraftGenerator::class)->generate($empresa, 'workflow', 'Ajuste o texto da decisão.', [
            'name' => 'Triagem', 'trigger' => 'message.received', 'definition_json' => json_encode($current),
        ]);

        $this->assertSame(15, json_decode($generate()['definition_json'], true)['steps']['classificar']['agent_id']);
        $this->expectException(InvalidArgumentException::class);
        $generate();
    }

    public function test_company_editor_changes_company_workflow_and_agent_in_one_preview(): void
    {
        $empresa = $this->company();
        $definition = ['entry_step' => 'inicio', 'steps' => ['inicio' => ['type' => 'end']]];
        $workflow = app(WorkflowService::class)->create($empresa, 'Triagem', $definition);
        app(WorkflowService::class)->publish($workflow);
        $agent = app(AgentService::class)->create($empresa, 'Alex', ['instrucoes' => 'Atenda bem.', 'tom' => 'formal']);
        app(AgentService::class)->publish($agent);
        $revised = ['entry_step' => 'esperar', 'steps' => [
            'esperar' => ['type' => 'wait', 'minutes' => 30, 'next' => 'inicio'], 'inicio' => ['type' => 'end'],
        ]];
        $payloads = [
            ['changes' => [['field' => 'cidade', 'value' => 'Curitiba']],
                'workflows' => [['id' => $workflow->id, 'pedido' => 'Espere 30 minutos.']],
                'agents' => [['id' => $agent->id, 'pedido' => 'Tom informal.']], 'fora_do_escopo' => ''],
            ['name' => 'Triagem', 'trigger' => 'message.received', 'definition_json' => json_encode($revised)],
            ['nome' => 'Alex', 'tipo' => 'atendimento', 'objetivo' => '', 'tom' => 'informal', 'instrucoes' => 'Atenda bem.',
                'tier' => 'quality', 'catalogo' => true, 'handoff' => true, 'max_caracteres' => 300],
        ];
        $this->fakeClaude([...$payloads, ...$payloads]);

        $editor = Livewire::actingAs($this->superadmin())->test(EditCompanyWithAi::class, ['empresa' => $empresa])
            ->set('aiEditBriefing', 'Cidade Curitiba, Alex informal e triagem espera 30 minutos.')
            ->call('generatePreview')->call('generateNext')->call('generateNext')
            ->assertHasNoErrors()
            ->assertSet('pending', [])
            ->assertSee('Passo esperar')
            ->assertSee('informal');
        $this->assertNull($empresa->fresh()->cidade);
        $this->assertSame(1, $agent->versions()->count());

        // Someone edits the agent after the preview: nothing at all is saved.
        app(AgentService::class)->rename($agent, 'Alexandre');
        $editor->call('applyAndPublish')->assertHasErrors('aiEditBriefing')->assertSet('drafts', []);
        $this->assertNull($empresa->fresh()->cidade);
        $this->assertSame(1, $workflow->versions()->count());

        $editor->call('generatePreview')->call('generateNext')->call('generateNext')->call('applyAndPublish')->assertHasNoErrors();
        $this->assertSame('Curitiba', $empresa->fresh()->cidade);
        $this->assertSame('informal', $agent->fresh()->versions()->find($agent->fresh()->published_version_id)->config['tom']);
        $this->assertSame('esperar', $workflow->fresh()->publishedVersion()->definition['entry_step']);
    }

    public function test_integration_and_tool_are_edited_by_hand_and_ai_and_deleted_when_paused(): void
    {
        $empresa = $this->company();
        $this->fakeClaude([
            ['name' => 'ERP Novo', 'base_url' => 'https://erp.cliente.example', 'auth_type' => 'bearer', 'auth_header' => '', 'health_path' => '/status'],
            ['name' => 'consultar_estoque', 'description' => 'Consulta o estoque por SKU', 'handler' => 'http',
                'method' => 'GET', 'path' => '/estoque', 'action' => '',
                'schema_json' => '{"type":"object","properties":{"sku":{"type":"string"}},"required":["sku"]}'],
        ]);

        $form = Livewire::actingAs($this->superadmin())->test(IntegrationsManager::class, ['empresa' => $empresa])
            ->set('intNome', 'ERP')
            ->set('intBaseUrl', 'https://erp.cliente.example')
            ->set('intAuthType', Integration::AUTH_BEARER)
            ->set('intSecretToken', 'segredo-1')
            ->call('createIntegration')
            ->assertHasNoErrors();
        $integration = $empresa->integrations()->sole();

        // AI edit fills the form; credentials are not sent nor changed.
        $form->call('editIntegration', $integration->id)
            ->set('aiEditBriefing', 'Mude o nome para ERP Novo e a saúde para /status.')
            ->call('reviseIntegrationWithAi')
            ->assertHasNoErrors()
            ->assertSet('intNome', 'ERP Novo')
            ->assertSet('intHealthPath', '/status')
            ->assertSet('intSecretToken', '');
        $this->assertSame('ERP', $integration->fresh()->nome);
        $form->call('createIntegration')->assertHasNoErrors();
        $integration->refresh();
        $this->assertSame('ERP Novo', $integration->nome);
        $this->assertSame('/status', $integration->health_path);
        $this->assertSame('segredo-1', $integration->credentials_encrypted['token']);
        $this->assertSame(1, $empresa->integrations()->count());

        // Changing the host without a new secret is refused.
        $form->call('editIntegration', $integration->id)
            ->set('intBaseUrl', 'https://novo.cliente.example')
            ->call('createIntegration')
            ->assertHasErrors();
        $this->assertSame('https://erp.cliente.example', $integration->fresh()->base_url);
        $form->set('intSecretToken', 'segredo-2')->call('createIntegration')->assertHasNoErrors();
        $this->assertSame('https://novo.cliente.example', $integration->fresh()->base_url);
        $this->assertSame('segredo-2', $integration->fresh()->credentials_encrypted['token']);

        // Tool: create, AI edit (name kept), manual save, delete.
        $form->set('toolName', 'consultar_estoque')
            ->set('toolDescription', 'Estoque')
            ->set('toolHandlerType', Tool::HANDLER_HTTP)
            ->set('toolIntegrationId', $integration->id)
            ->set('toolHttpMethod', 'GET')
            ->set('toolHttpPath', '/stock')
            ->set('toolInputSchemaJson', '{"type":"object","properties":{"sku":{"type":"string"}},"required":["sku"]}')
            ->call('registerTool')
            ->assertHasNoErrors();
        $tool = Tool::where('empresa_id', $empresa->id)->sole();
        $form->set('toolName', 'consultar_estoque')->call('registerTool')->assertHasErrors();
        $this->assertSame(1, Tool::where('empresa_id', $empresa->id)->count());

        $form->call('editTool', $tool->id)
            ->set('aiEditBriefing', 'Use o caminho /estoque e descreva melhor.')
            ->call('reviseToolWithAi')
            ->assertHasNoErrors()
            ->assertSet('toolHttpPath', '/estoque')
            ->assertSet('toolName', 'consultar_estoque');
        $this->assertSame('/stock', $tool->fresh()->operation['path']);
        $form->call('registerTool')->assertHasNoErrors();
        $this->assertSame('/estoque', $tool->fresh()->operation['path']);
        $this->assertSame('Consulta o estoque por SKU', $tool->fresh()->description);

        $tool->update(['ativo' => true]);
        $form->call('deleteTool', $tool->id)->assertHasErrors('acao');
        $tool->update(['ativo' => false]);
        $form->call('deleteTool', $tool->id)->assertHasNoErrors();
        $this->assertModelMissing($tool);

        $integration->update(['ativo' => true]);
        $form->call('deleteIntegration', $integration->id)->assertHasErrors('acao');
        $integration->update(['ativo' => false]);
        $form->call('deleteIntegration', $integration->id)->assertHasNoErrors();
        $this->assertModelMissing($integration);
    }

    public function test_knowledge_base_and_custom_field_are_edited_by_hand_and_ai_and_deleted(): void
    {
        $empresa = $this->company();
        $admin = $this->superadmin();
        $this->fakeClaude([
            ['name' => 'Trocas e devoluções', 'description' => 'Prazos e condições de troca.'],
            ['entity' => 'lead', 'key' => 'urgencia', 'label' => 'Prazo de compra', 'type' => 'enum',
                'options_csv' => 'Hoje, Esta semana, Este mês', 'required' => true],
        ]);

        $kb = Livewire::actingAs($admin)->test(KnowledgeManager::class, ['empresa' => $empresa])
            ->set('novaBaseNome', 'Trocas')
            ->call('createBase')
            ->assertHasNoErrors();
        $base = KnowledgeBase::where('empresa_id', $empresa->id)->sole();
        $kb->call('editBase', $base->id)
            ->set('aiEditBriefing', 'Inclua devoluções no nome.')
            ->call('reviseBaseWithAi')
            ->assertHasNoErrors()
            ->assertSet('novaBaseNome', 'Trocas e devoluções');
        $this->assertSame('Trocas', $base->fresh()->nome);
        $kb->set('novaBaseRetencaoDias', 30)->call('createBase')->assertHasNoErrors();
        $this->assertSame('Trocas e devoluções', $base->fresh()->nome);
        $this->assertSame(30, (int) $base->fresh()->retention_days);
        $this->assertSame(1, KnowledgeBase::where('empresa_id', $empresa->id)->count());

        $fields = Livewire::actingAs($admin)->test(TemplatesAndFieldsManager::class, ['empresa' => $empresa])
            ->set('entityType', 'lead')
            ->set('fieldKey', 'urgencia')
            ->set('fieldLabel', 'Urgência')
            ->set('fieldType', 'string')
            ->call('saveCustomField')
            ->assertHasNoErrors();
        $def = CustomFieldDefinition::where('empresa_id', $empresa->id)->sole();
        $fields->call('toggleField', $def->id);
        $this->assertFalse((bool) $def->fresh()->ativo);

        $fields->call('editField', $def->id)
            ->set('aiEditBriefing', 'Vire lista: Hoje, Esta semana, Este mês.')
            ->call('reviseFieldWithAi')
            ->assertHasNoErrors()
            ->assertSet('fieldType', 'enum')
            ->assertSet('fieldKey', 'urgencia');
        $fields->set('fieldKey', 'outra_chave')->call('saveCustomField')->assertHasNoErrors();
        $def->refresh();
        $this->assertSame('urgencia', $def->key);
        $this->assertSame('Prazo de compra', $def->label);
        $this->assertSame(['Hoje', 'Esta semana', 'Este mês'], $def->options);
        $this->assertFalse((bool) $def->ativo, 'editing keeps a disabled field disabled');
        $this->assertSame(1, CustomFieldDefinition::where('empresa_id', $empresa->id)->count());

        CustomFieldValue::create(['empresa_id' => $empresa->id, 'entity_type' => 'lead', 'entity_id' => 1, 'field_key' => 'urgencia', 'value' => 'Hoje']);
        $fields->call('deleteField', $def->id)->assertHasNoErrors();
        $this->assertModelMissing($def);
        $this->assertFalse(CustomFieldValue::where('empresa_id', $empresa->id)->exists());

        $kb->call('deleteBase', $base->id);
        $this->assertModelMissing($base);
    }

    public function test_sales_profile_ai_revision_is_superadmin_only_and_fills_the_form(): void
    {
        $owner = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = $this->company($owner);
        $empresa->update(['oferta_principal' => 'Consultoria']);
        $this->fakeClaude([[
            'nome_vendedor' => 'Ana', 'descricao_empresa' => 'Consultoria de vendas.', 'tipo_cliente_alvo' => 'Clínicas',
            'oferta_principal' => 'Consultoria mensal', 'problema_que_resolve' => 'Agenda vazia', 'diferencial' => '',
            'provas_sociais' => '', 'oferta_de_entrada' => 'Diagnóstico grátis', 'segmentos_excluidos' => '',
        ]]);

        Livewire::actingAs($owner)->test(SalesProfile::class, ['empresa' => $empresa])
            ->set('aiEditBriefing', 'Mude a oferta.')
            ->call('reviseProfileWithAi')
            ->assertForbidden();

        Livewire::actingAs($this->superadmin())->test(SalesProfile::class, ['empresa' => $empresa])
            ->set('aiEditBriefing', 'Foque em clínicas e ofereça diagnóstico grátis.')
            ->call('reviseProfileWithAi')
            ->assertHasNoErrors()
            ->assertSet('ofertaPrincipal', 'Consultoria mensal')
            ->assertSet('ofertaDeEntrada', 'Diagnóstico grátis');
        $this->assertSame('Consultoria', $empresa->fresh()->oferta_principal);
    }

    public function test_tenant_is_deactivated_then_deleted_with_slug_confirmation(): void
    {
        $owner = User::factory()->create(['onboarding_completed_at' => now()]);
        $empresa = $this->company($owner);
        $empresa->update(['bot_ativo' => true, 'piloto_ativo' => true]);
        $admin = $this->superadmin();
        KnowledgeBase::create(['empresa_id' => $empresa->id, 'nome' => 'Base']);

        $this->actingAs($owner)->delete(route('admin.tenants.destroy', $empresa), ['confirmacao' => $empresa->slug])->assertForbidden();

        // Active: refused.
        $this->actingAs($admin)->delete(route('admin.tenants.destroy', $empresa), ['confirmacao' => $empresa->slug])
            ->assertRedirect()->assertSessionHasErrors('confirmacao', null, 'tenantDeletion');
        $this->assertModelExists($empresa);

        $this->actingAs($admin)->get(route('admin.tenants.studio', ['empresa' => $empresa, 'tab' => 'dados']))
            ->assertOk()->assertSee('Desativar empresa')->assertSee('Desative a empresa antes de excluí-la.');

        $this->actingAs($admin)->post(route('admin.tenants.status', $empresa), ['action' => 'deactivate'])
            ->assertRedirect()->assertSessionHas('success');
        $empresa->refresh();
        $this->assertFalse($empresa->ativo);
        $this->assertFalse((bool) $empresa->bot_ativo);
        $this->assertFalse((bool) $empresa->piloto_ativo);

        $this->actingAs($admin)->get(route('admin.tenants.studio', ['empresa' => $empresa, 'tab' => 'dados']))
            ->assertOk()->assertSee('Reativar empresa')->assertSee('Excluir empresa definitivamente');

        // Wrong confirmation: refused.
        $this->actingAs($admin)->delete(route('admin.tenants.destroy', $empresa), ['confirmacao' => 'outra'])
            ->assertSessionHasErrors('confirmacao', null, 'tenantDeletion');
        $this->assertModelExists($empresa);

        $this->actingAs($admin)->delete(route('admin.tenants.destroy', $empresa), ['confirmacao' => $empresa->slug])
            ->assertRedirect(route('admin.tenants.index'))->assertSessionHas('success');
        $this->assertModelMissing($empresa);
        $this->assertFalse(KnowledgeBase::where('empresa_id', $empresa->id)->exists());
        $this->assertModelExists($owner);
        $this->assertTrue(AuditLog::where('action', 'superadmin.tenant_deleted')->exists());
    }

    public function test_tenant_reactivation_restores_catalog_but_not_bots(): void
    {
        $empresa = $this->company();
        $admin = $this->superadmin();
        $this->actingAs($admin)->post(route('admin.tenants.status', $empresa), ['action' => 'deactivate']);
        $this->actingAs($admin)->post(route('admin.tenants.status', $empresa), ['action' => 'reactivate'])
            ->assertSessionHas('success');
        $empresa->refresh();
        $this->assertTrue($empresa->ativo);
        $this->assertFalse((bool) $empresa->bot_ativo);
    }

    public function test_brand_and_domain_are_deleted_only_when_unused(): void
    {
        $admin = $this->superadmin();
        $brand = Brand::create(['slug' => 'marca-x', 'nome' => 'Marca X']);
        $empresa = $this->company();
        $empresa->update(['brand_id' => $brand->id]);
        $domain = Domain::create([
            'brand_id' => $brand->id, 'hostname' => 'app.marca-x.example', 'tipo' => Domain::TYPE_TENANT_CUSTOM,
            'status' => Domain::STATUS_PENDING, 'verification_token' => Str::random(40),
        ]);

        $form = Livewire::actingAs($admin)->test(DomainsManager::class);
        $form->call('deleteBrand', $brand->id)->assertHasErrors("brand.{$brand->id}");
        $empresa->update(['brand_id' => null]);
        $form->call('deleteBrand', $brand->id)->assertHasErrors("brand.{$brand->id}");

        $form->call('deleteDomain', $domain->id)->assertHasErrors("domain.{$domain->id}");
        $form->call('disableDomain', $domain->id)->call('deleteDomain', $domain->id)->assertHasNoErrors();
        $this->assertModelMissing($domain);

        $form->call('deleteBrand', $brand->id)->assertHasNoErrors();
        $this->assertModelMissing($brand);
        $this->assertTrue(AuditLog::where('action', 'brand.deleted')->exists());
    }

    private function company(?User $owner = null): Empresa
    {
        return Empresa::create([
            'user_id' => ($owner ?? User::factory()->create())->id,
            'nome' => 'Empresa CRUD',
            'slug' => 'empresa-crud-' . Str::lower(Str::random(6)),
            'ativo' => true,
        ]);
    }

    private function superadmin(): User
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $user->forceFill(['is_master_admin' => true])->save();

        return $user;
    }

    /** @param list<array<string, mixed>> $payloads */
    private function fakeClaude(array $payloads, ?array &$requests = null): void
    {
        $responses = array_map(
            fn (array $payload) => new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'msg_' . uniqid(),
                'type' => 'message',
                'role' => 'assistant',
                'model' => 'claude-sonnet-5-5',
                'content' => [['type' => 'text', 'text' => json_encode($payload, JSON_UNESCAPED_UNICODE)]],
                'stop_reason' => 'end_turn',
                'stop_sequence' => null,
                'usage' => ['input_tokens' => 100, 'output_tokens' => 100],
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
