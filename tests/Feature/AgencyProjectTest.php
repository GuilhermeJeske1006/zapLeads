<?php

namespace Tests\Feature;

use App\Jobs\AutoRespondJob;
use App\Livewire\Agency\ProjectManager;
use App\Models\AgencyProject;
use App\Models\AgentRun;
use App\Models\AgentVersion;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\Agency\ProjectDeployment;
use App\Services\Agents\AgentEngine;
use App\Services\Agents\AgentService;
use App\Services\Autopilot\OperationHealth;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class AgencyProjectTest extends TestCase
{
    use RefreshDatabase;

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
        $this->assertTrue($deployment->permitsReply($contact));
        $this->assertFalse($deployment->permitsReply($unexpected));
        $this->assertFalse($deployment->permitsReply($otherRoute));
        $this->assertNotSame($phone, $project->fresh()->pilot_contact_hash);

        $this->mock(WhatsAppService::class)->shouldNotReceive('sendMessage')->shouldNotReceive('typing');
        $this->mock(AgentEngine::class)->shouldNotReceive('reply');
        app()->call([new AutoRespondJob($unexpected, 'Olá'), 'handle']);

        $this->reject(fn () => $deployment->advance($empresa, $operator, AgencyProject::PILOT, operationalChecks: true), 'confirmação de entrega');
        $this->delivered($unexpected, $version);
        $this->reject(fn () => $deployment->advance($empresa, $operator, AgencyProject::PILOT, operationalChecks: true), 'contato de teste');
        $this->delivered($contact, $version);
        $channel->update(['status' => 'disconnected']);
        $this->assertFalse($deployment->permitsReply($contact));
        $this->reject(fn () => $deployment->advance($empresa, $operator, AgencyProject::PILOT, operationalChecks: true), 'canal verificado');
        $channel->update(['status' => 'ready']);
        $deployment->advance($empresa, $operator, AgencyProject::PILOT, operationalChecks: true);
        $this->assertSame(AgencyProject::ACTIVE, $project->fresh()->status);
        $this->assertTrue($deployment->permitsReply($unexpected));

        $deployment->resetToReview($empresa, $operator);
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
