<?php

namespace Tests\Feature;

use App\Jobs\AutoRespondJob;
use App\Jobs\DeliverAutomatedReplyJob;
use App\Livewire\Admin\CreateTenantWizard;
use App\Livewire\Agency\ProjectManager;
use App\Livewire\Platform\IntegrationsManager;
use App\Livewire\Platform\WorkflowsManager;
use App\Models\AgencyProject;
use App\Models\AgentRun;
use App\Models\AgentVersion;
use App\Models\ApiUsage;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\Agency\ProjectDeployment;
use App\Services\Agency\ProjectManifest;
use App\Services\Agency\ProjectMetrics;
use App\Services\Agents\AgentEngine;
use App\Services\Agents\AgentService;
use App\Services\Autopilot\OperationControl;
use App\Services\Autopilot\OperationHealth;
use App\Services\Prospecting\OutboundMessagePolicy;
use App\Services\Templates\TenantProvisioner;
use App\Services\Workflows\WorkflowEngine;
use App\Services\Workflows\WorkflowService;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class AgencyProjectTest extends TestCase
{
    use RefreshDatabase;

    public function test_studio_preserves_existing_fields_and_blocks_unavailable_engine(): void
    {
        [$empresa, $admin] = $this->tenant();
        config(['agents.engine_enabled' => false]);
        Livewire::actingAs($admin)->test(\App\Livewire\Platform\AgentsManager::class, ['empresa' => $empresa])
            ->call('toggleEngine')->assertSee('Motor indisponível');
        $this->assertFalse((bool) $empresa->fresh()->agent_engine_ativo);
        $def = app(\App\Services\Templates\CustomFieldService::class)
            ->define($empresa, 'lead', 'origem_cliente', 'Origem', 'string');
        $def->update(['ativo' => false]);
        Livewire::actingAs($admin)->test(\App\Livewire\Platform\TemplatesAndFieldsManager::class, ['empresa' => $empresa])
            ->set('entityType', 'lead')->set('fieldKey', 'origem_cliente')->set('fieldLabel', 'Outra')
            ->call('saveCustomField')->assertHasErrors('fieldKey');
        $this->assertSame('Origem', $def->fresh()->label);
        $this->assertFalse($def->fresh()->ativo);
        $this->assertNull(app(\App\Services\Operations\ObservabilityService::class)->metrics([$empresa->id])['agents']['success_rate_pct']);
    }

    public function test_dashboard_requires_a_connected_channel_after_configuring_the_profile(): void
    {
        [$empresa, , $owner] = $this->tenant();
        $empresa->update(['descricao_empresa' => 'Produtos para lojas', 'tipo_cliente_alvo' => 'Lojistas']);
        $channel = $this->channel($empresa);
        $channel->update(['status' => 'disconnected']);
        $this->actingAs($owner)->get(route('dashboard'))->assertOk()->assertSee('Conecte o WhatsApp');
        $channel->update(['status' => 'ready']);
        $this->get(route('dashboard'))->assertOk()->assertDontSee('Conecte o WhatsApp');
    }

    public function test_pause_forms_work_without_an_optional_reason(): void
    {
        [$empresa, $admin, $owner] = $this->tenant();
        foreach ([[$admin, 'admin.operations.kill-switch'], [$owner, 'tenant.operations.kill-switch']] as [$actor, $route]) {
            $payload = $actor->isMasterAdmin() ? ['empresa_id' => $empresa->id] : [];
            $this->actingAs($actor)->post(route($route), $payload + ['action' => 'halt'])->assertRedirect();
            $this->assertTrue((bool) $empresa->fresh()->quota?->kill_switch_active);
            $this->post(route($route), $payload + ['action' => 'resume'])->assertRedirect();
            $this->assertFalse((bool) $empresa->fresh()->quota?->kill_switch_active);
        }
    }

    public function test_bot_hours_are_optional_and_profile_survives_ai_review(): void
    {
        [$empresa, , $owner] = $this->tenant();
        Livewire::actingAs($owner)->test(\App\Livewire\Autopilot\AutopilotPanel::class, ['empresa' => $empresa])
            ->set('botStart', '09:00')->set('botEnd', '08:00')->call('saveBotHours')->assertHasErrors('botEnd')
            ->set('botEnd', '18:00')->call('saveBotHours')->assertHasNoErrors();
        $this->assertSame('09:00:00', $empresa->fresh()->bot_horario_inicio);
        foreach ([255, 256, 284, 500, 818] as $length) {
            $text = str_repeat('á', $length);
            $profile = \App\Services\Admin\BriefingCompanyProfile::normalize(['tipo_cliente_alvo' => $text]);
            $this->assertSame($text, $profile['tipo_cliente_alvo']);
        }
    }

    public function test_project_tests_version_and_gates_pilot_and_activation(): void
    {
        config(['agents.engine_enabled' => true]);
        [$empresa, $operator] = $this->tenant();
        [$other] = $this->tenant();
        $deployment = app(ProjectDeployment::class);
        $agentService = app(AgentService::class);
        $agent = $agentService->create($empresa, 'Atendimento', ['instrucoes' => 'Atenda com clareza.']);
        $version = $agent->versions()->sole();
        $project = $deployment->start($empresa, $operator, 'atendimento');
        $this->assertSame($project->id, $deployment->start($empresa, $operator)->id);
        $this->assertSame(AgencyProject::DRAFT, $project->status);
        $this->reject(fn () => app(OperationControl::class)->activate($empresa, fullAuto: true), 'controles operacionais');
        $deployment->advance($empresa, $operator, AgencyProject::DRAFT);
        $this->reject(fn () => $deployment->advance($empresa, $operator, AgencyProject::DRAFT), 'O projeto mudou');

        $fingerprint = $deployment->fingerprint($version);
        $version->update(['config' => array_replace($version->config, ['tom' => 'objetivo'])]);
        $this->reject(fn () => $deployment->advance($empresa, $operator, AgencyProject::REVIEW, $version->id, $fingerprint), 'versão atual');
        $deployment->advance($empresa, $operator, AgencyProject::REVIEW, $version->id, $deployment->fingerprint($version));
        $this->reject(fn () => $deployment->advance($empresa, $operator, AgencyProject::TESTED), 'publicada');
        $this->assertSame($version->id, $agentService->publish($agent)->id);
        $deployment->advance($empresa, $operator, AgencyProject::TESTED);

        $channel = $this->channel($empresa);
        $otherChannel = $this->channel($other);
        $phone = '+5547988887777';
        $this->reject(fn () => $deployment->advance($empresa, $operator, AgencyProject::READY, channelId: $otherChannel->id, phone: $phone, operationalChecks: true), 'canal verificado');
        $this->reject(fn () => $deployment->advance($empresa, $operator, AgencyProject::READY, channelId: $channel->id, phone: $phone, operationalChecks: true), 'scheduler');
        $health = app(OperationHealth::class);
        $health->beat('scheduler');
        $health->beat('self-test', ['passed' => true]);
        foreach (config('operations.heartbeat_queues') as $queue) {
            $health->beat("worker:{$queue}");
        }
        $deployment->advance($empresa, $operator, AgencyProject::READY, channelId: $channel->id, phone: $phone, operationalChecks: true);

        $contact = $this->conversation($empresa, $channel, $phone);
        $unexpected = $this->conversation($empresa, $channel, '+5547999112211');
        $otherRoute = $contact->replicate()->forceFill(['whatsapp_channel_id' => $this->channel($empresa)->id]);
        $inbound = $contact->messages()->create(['sender' => 'lead', 'message' => 'Olá', 'type' => 'text']);
        $this->assertFalse($deployment->permitsReply($contact));
        $this->assertTrue($deployment->permitsReply($contact, $inbound->id));
        $this->assertFalse($deployment->permitsReply($unexpected, $inbound->id));
        $this->assertFalse($deployment->permitsReply($otherRoute, $inbound->id));
        $this->assertNotSame($phone, $project->fresh()->pilot_contact_hash);

        $this->mock(WhatsAppService::class)->shouldNotReceive('sendMessage')->shouldNotReceive('typing');
        $this->mock(AgentEngine::class)->shouldNotReceive('reply');
        app()->call([new AutoRespondJob($unexpected, 'Olá'), 'handle']);

        $this->reject(fn () => $deployment->advance($empresa, $operator, AgencyProject::PILOT, operationalChecks: true), 'confirmação de entrega');
        $this->delivered($unexpected, $version);
        $this->reject(fn () => $deployment->advance($empresa, $operator, AgencyProject::PILOT, operationalChecks: true), 'contato de teste');
        $this->delivered($contact, $version);
        $channel->update(['status' => 'disconnected']);
        $this->assertFalse($deployment->permitsReply($contact, $inbound->id));
        $this->reject(fn () => $deployment->advance($empresa, $operator, AgencyProject::PILOT, operationalChecks: true), 'canal verificado');
        $channel->update(['status' => 'ready']);
        $deployment->advance($empresa, $operator, AgencyProject::PILOT, operationalChecks: true);
        $this->assertSame(AgencyProject::ACTIVE, $project->fresh()->status);
        $nextInbound = $unexpected->messages()->create(['sender' => 'lead', 'message' => 'Olá', 'type' => 'text']);
        $this->assertTrue($deployment->permitsReply($unexpected, $nextInbound->id));
        $this->assertFalse($deployment->permitsReply($otherRoute, $inbound->id));
        $queued = $unexpected->messages()->create([
            'sender' => 'user', 'message' => 'Resposta atrasada', 'status' => 'sending',
            'ai_generated' => true, 'automation_purpose' => 'reply', 'reply_to_message_id' => $nextInbound->id,
            'automation_reply_state' => DeliverAutomatedReplyJob::QUEUED,
        ]);
        $this->assertNull(app(OutboundMessagePolicy::class)->reason($queued, $empresa->id, $unexpected->telefone_e164));

        ApiUsage::create(['empresa_id' => $empresa->id, 'origem' => 'teste', 'servico' => 'fake', 'sku' => 'fake', 'custo_usd' => 0.12]);
        ApiUsage::create(['empresa_id' => $other->id, 'origem' => 'teste', 'servico' => 'fake', 'sku' => 'fake', 'custo_usd' => 42]);
        $metrics = app(ProjectMetrics::class)->report($project->fresh());
        $this->assertEqualsWithDelta(0.12, $metrics['cost'], 0.00001);
        $this->assertNotNull($metrics['mean_response_seconds']);
        Livewire::actingAs($operator)->test(ProjectManager::class, ['empresa' => $empresa])->assertSee('Custo de API da empresa');

        $deployment->resetToReview($empresa, $operator);
        $this->assertSame('project_operation_blocked', app(OutboundMessagePolicy::class)->reason($queued, $empresa->id, $unexpected->telefone_e164));
        $this->mock(WhatsAppService::class)->shouldNotReceive('sendTextMessage');
        app()->call([new DeliverAutomatedReplyJob($queued->id), 'handle']);
        $this->assertSame('failed', $queued->fresh()->status);
        $this->assertSame(AgencyProject::REVIEW, $project->fresh()->status);
        $this->assertFalse((bool) $empresa->fresh()->bot_ativo);
        $this->assertFalse($deployment->permitsReply($contact));
        $this->assertDatabaseHas('audit_logs', ['action' => 'agency.project_transition', 'empresa_id' => $empresa->id]);
    }

    public function test_studio_simulation_approves_only_matching_results_and_own_versions(): void
    {
        [$empresa, $operator, $owner] = $this->tenant();
        [$other] = $this->tenant();
        $agents = app(AgentService::class);
        $ownVersion = $agents->create($empresa, 'Agente da empresa', ['instrucoes' => 'Atenda com clareza.'])->versions()->sole();
        $foreignVersion = $agents->create($other, 'Agente externo', ['instrucoes' => 'Atenda com clareza.'])->versions()->sole();

        $url = route('admin.tenants.studio', ['empresa' => $empresa->id, 'tab' => 'projeto']);
        $this->actingAs($owner)->get($url)->assertForbidden();
        $this->actingAs($operator)->get($url)->assertOk()->assertSee('Projeto do cliente');
        $this->mock(AgentEngine::class)->shouldReceive('simulate')->twice()->andReturn([
            'ok' => true, 'mensagem' => 'Atendimento confirmado.', 'handoff' => false, 'versao' => 1,
            'latencia_ms' => 24, 'knowledge_hits' => [['titulo' => 'Horários', 'source_ref' => 'faq']],
            'tool_requested' => ['name' => 'consulta'], 'delegate_requested' => null,
        ]);

        Livewire::actingAs($operator)->test(ProjectManager::class, ['empresa' => $empresa])
            ->call('openProject')->call('advance', 'draft')
            ->set('question', 'Quando posso falar com atendimento?')->set('expectedText', 'horário')
            ->set('agentVersionId', $foreignVersion->id)->call('simulateCase')->assertHasErrors('agentVersionId')
            ->set('agentVersionId', $ownVersion->id)->call('simulateCase')->assertHasNoErrors()
            ->assertSet('simulation.passed', false)->call('advance', 'review')->assertHasErrors('deployment')
            ->set('expectedText', 'confirmado')->call('simulateCase')
            ->assertSet('simulation.passed', true)->assertSee('Horários')->assertSee('consulta')
            ->call('advance', 'review')->assertHasNoErrors()->assertSee('Checklist de homologação');

        $this->assertDatabaseHas('agency_projects', [
            'empresa_id' => $empresa->id, 'status' => 'tested', 'tested_version_id' => $ownVersion->id,
        ]);
        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('agent_runs', 0);
    }

    public function test_manifest_replicates_drafts_without_credentials_or_overwriting_local_config(): void
    {
        [$source, $operator, $owner] = $this->tenant();
        [$destination] = $this->tenant();
        $projects = app(ProjectDeployment::class);
        $projects->start($source, $operator, 'distribuidora');
        $projects->start($destination, $operator);
        $provisioner = app(TenantProvisioner::class);
        $provisioner->applyToExistingTenant($source, 'distribuidora');
        $this->channel($source)->update(['provider_token' => 'original-provider-token']);
        $agents = app(AgentService::class);
        $local = $agents->create($destination, 'Atendimento Atacado', ['instrucoes' => 'Configuração local.']);
        $workflows = app(WorkflowService::class);
        $workflow = $workflows->create($source, 'Classificar', [
            'entry_step' => 'classificar',
            'steps' => [
                'classificar' => [
                    'type' => 'ai_decision', 'agent_id' => $source->agents()->sole()->id, 'prompt' => 'Classifique.',
                    'routes' => ['ok' => 'fim'], 'fallback_step' => 'fim',
                ],
                'fim' => ['type' => 'end'],
            ],
        ]);
        $workflows->publish($workflow);

        $manifests = app(ProjectManifest::class);
        $package = $manifests->export($source, $operator);
        $json = json_encode($package, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('original-provider-token', $json);
        $this->assertStringNotContainsString('agent_id', $json);
        $this->assertStringNotContainsString('empresa_id', $json);
        $this->assertSame('Configuração local.', $local->versions()->sole()->config['instrucoes']);
        $this->assertSame(['fields_created' => 3, 'agent_created' => 0, 'workflow_created' => 2], $manifests->import($destination, $operator, $json, $provisioner));
        $this->assertSame(['fields_created' => 0, 'agent_created' => 0, 'workflow_created' => 0], $manifests->import($destination, $operator, $json, $provisioner));
        $this->assertSame('Configuração local.', $local->versions()->sole()->config['instrucoes']);
        $this->assertSame(0, $destination->workflows()->whereNotNull('published_version_id')->count());
        $this->assertFalse((bool) $destination->fresh()->bot_ativo);
        Livewire::actingAs($operator)->test(ProjectManager::class, ['empresa' => $source])
            ->call('exportManifest')->assertFileDownloaded("projeto-{$source->id}.json")
            ->call('advance', 'draft')->call('loadTemplateCase', 0)->assertSet('expectedText', 'quantidade');

        $this->actingAs($owner)->get(route('admin.tenants.studio', ['empresa' => $destination->id, 'tab' => 'projeto']))->assertForbidden();
    }

    public function test_workflow_studio_shows_checkpoint_and_refuses_a_foreign_run(): void
    {
        [$tenant, $operator] = $this->tenant();
        [$foreign] = $this->tenant();
        $workflows = app(WorkflowService::class);
        $engine = app(WorkflowEngine::class);
        $definition = [
            'entry_step' => 'triagem',
            'steps' => [
                'triagem' => ['type' => 'condition', 'field' => 'topic', 'op' => 'eq', 'value' => 'ok', 'then' => 'confirmar', 'else' => 'fim'],
                'confirmar' => ['type' => 'approval', 'next' => 'fim'],
                'fim' => ['type' => 'end'],
            ],
        ];
        $own = $workflows->create($tenant, 'Próprio', $definition);
        $other = $workflows->create($foreign, 'Alheio', $definition);
        $workflows->publish($own);
        $workflows->publish($other);
        $run = $engine->start($tenant, $own, ['topic' => 'ok', 'token' => 'segredo']);
        $foreignRun = $engine->start($foreign, $other, ['topic' => 'ok']);
        Livewire::actingAs($operator)->test(WorkflowsManager::class, ['empresa' => $tenant])
            ->call('inspectRun', $run->id)->assertSee('Próximo passo confirmar')->assertDontSee('segredo')
            ->call('inspectRun', $foreignRun->id)->assertNotFound();
    }

    public function test_manual_draft_and_integration_presets_save_configuration_without_external_calls(): void
    {
        [, $operator] = $this->tenant();
        Livewire::actingAs($operator)->test(CreateTenantWizard::class)
            ->call('selectTemplate', 'distribuidora')->set('empresaNome', 'Atacado em revisão')
            ->set('ownerName', 'Operador Atacado')->set('ownerEmail', 'operador-atacado@example.test')
            ->set('ownerPassword', 'SenhaSegura98765')->assertSet('agencyDraft', true)
            ->call('createTenant')->assertHasNoErrors()->assertSee('Abrir projeto e homologar');

        $empresa = Empresa::where('nome', 'Atacado em revisão')->sole();
        $this->assertFalse((bool) $empresa->bot_ativo);
        $this->assertFalse($empresa->agent_engine_ativo);
        $this->assertNull($empresa->agents()->sole()->published_version_id);
        $this->assertNull($empresa->workflows()->sole()->published_version_id);

        Livewire::actingAs($operator)->test(IntegrationsManager::class, ['empresa' => $empresa])
            ->call('loadToolPreset', 'solicitar_orcamento')->assertSet('toolHttpMethod', 'POST')
            ->assertSet('toolRisk', 'write_critical')->assertSet('toolHttpPath', '')
            ->call('loadToolPreset', 'agendar_reuniao')->call('registerTool')->assertHasNoErrors();
        $tool = $empresa->tools()->sole();
        $this->assertSame(['action' => 'book_meeting'], $tool->operation);
        $this->assertTrue($tool->needsApproval());
    }

    private function tenant(): array
    {
        $owner = User::factory()->create(['onboarding_completed_at' => now()]);
        $operator = User::factory()->create(['onboarding_completed_at' => now()]);
        $operator->forceFill(['is_master_admin' => true])->save();
        $empresa = Empresa::create(['user_id' => $owner->id, 'nome' => 'Projeto ' . $owner->id, 'bot_ativo' => false]);

        return [$empresa, $operator, $owner];
    }

    private function channel(Empresa $empresa): WhatsAppChannel
    {
        return $empresa->whatsappChannels()->create([
            'provider' => 'wuzapi', 'provider_account_id' => Str::uuid(), 'provider_token' => 'fake',
            'nome' => 'Canal de teste', 'status' => 'ready', 'ativo' => true,
        ]);
    }

    private function conversation(Empresa $empresa, WhatsAppChannel $channel, string $phone): Conversation
    {
        return Conversation::create([
            'empresa_id' => $empresa->id, 'whatsapp_channel_id' => $channel->id,
            'telefone' => $phone, 'status' => 'active',
        ]);
    }

    private function delivered(Conversation $conversation, AgentVersion $version): void
    {
        $inbound = Message::create([
            'conversation_id' => $conversation->id, 'sender' => 'lead', 'message' => 'Olá', 'type' => 'text',
        ]);
        AgentRun::create([
            'empresa_id' => $conversation->empresa_id, 'agent_id' => $version->agent_id,
            'agent_version_id' => $version->id, 'conversation_id' => $conversation->id,
            'message_id' => $inbound->id, 'correlation_id' => (string) Str::uuid(), 'status' => AgentRun::SUCCEEDED,
        ]);
        Message::create([
            'conversation_id' => $conversation->id, 'sender' => 'user', 'message' => 'Olá!', 'type' => 'text',
            'status' => 'delivered', 'ai_generated' => true, 'automation_purpose' => 'reply', 'reply_to_message_id' => $inbound->id,
        ]);
    }

    private function reject(callable $operation, string $message): void
    {
        try {
            $operation();
            $this->fail('Transição inválida foi aceita.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }
}
