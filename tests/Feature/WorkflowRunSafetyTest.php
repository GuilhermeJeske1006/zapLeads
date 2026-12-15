<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Notifications\ProspectNeedsYou;
use App\Services\AIService;
use App\Services\Workflows\WorkflowEngine;
use App\Services\Workflows\WorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class WorkflowRunSafetyTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;
    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agents.workflows_enabled' => true]);

        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $this->empresa = Empresa::create(['user_id' => $user->id, 'nome' => 'Fluxo Co', 'slug' => 'fluxo-co', 'bot_ativo' => true]);
        $this->conversation = Conversation::create(['empresa_id' => $this->empresa->id, 'telefone' => '+5547988887777']);
    }

    public function test_a_step_that_throws_closes_the_run_so_the_workflow_can_start_again(): void
    {
        $ai = $this->createMock(AIService::class);
        $ai->method('structured')->willThrowException(new \RuntimeException('API overloaded'));
        $this->app->instance(AIService::class, $ai);
        $this->publish([
            'entry_step' => 'classificar',
            'steps' => [
                'classificar' => ['type' => 'ai_decision', 'prompt' => 'Classifique', 'routes' => ['a' => 'fim'], 'fallback_step' => 'fim'],
                'fim' => ['type' => 'end'],
            ],
        ]);

        $this->dispatchMessage();
        $this->dispatchMessage();

        $this->assertSame([WorkflowRun::STATUS_FAILED, WorkflowRun::STATUS_FAILED], WorkflowRun::orderBy('id')->pluck('status')->all());
        $this->assertStringContainsString('API overloaded', WorkflowRun::firstOrFail()->erro);
    }

    public function test_a_handoff_run_ends_once_the_conversation_is_back_with_the_bot(): void
    {
        $this->publish(['entry_step' => 'humano', 'steps' => ['humano' => ['type' => 'handoff', 'motivo' => 'pediu pessoa']]]);

        $this->assertTrue($this->dispatchMessage()['handoff']);
        $this->conversation->refresh()->returnToBot();
        $this->assertTrue($this->dispatchMessage()['handoff']);

        $this->assertSame(
            [WorkflowRun::STATUS_SUCCEEDED, WorkflowRun::STATUS_WAITING_HUMAN],
            WorkflowRun::orderBy('id')->pluck('status')->all(),
        );
    }

    public function test_a_handoff_for_a_new_lead_alerts_the_owner_and_discarding_it_is_recorded(): void
    {
        Notification::fake();
        $this->publish([
            'entry_step' => 'descartar',
            'steps' => [
                'descartar' => ['type' => 'action', 'action' => 'set_lead_status', 'params' => ['status' => 'descartado'], 'next' => 'invalido'],
                'invalido' => ['type' => 'action', 'action' => 'set_lead_status', 'params' => ['status' => 'qualquer'], 'next' => 'humano'],
                'humano' => ['type' => 'handoff', 'motivo' => 'conferir'],
            ],
        ], 'lead.created');
        $lead = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Studio', 'telefone' => '+5547977776666']);

        app(WorkflowEngine::class)->dispatchForLeadCreated($this->empresa, $lead);

        $this->assertSame('descartado', $lead->refresh()->status);
        $this->assertNotNull($lead->descartado_em);
        Notification::assertSentTo($this->empresa->user, ProspectNeedsYou::class);
    }

    public function test_a_run_left_running_by_a_dead_process_is_closed(): void
    {
        $this->publish(['entry_step' => 'fim', 'steps' => ['fim' => ['type' => 'end']]]);
        $this->dispatchMessage();
        $run = WorkflowRun::firstOrFail();
        WorkflowRun::whereKey($run->id)->update(['status' => WorkflowRun::STATUS_RUNNING, 'updated_at' => now()->subHour()]);

        app(WorkflowEngine::class)->resumeDueRuns();

        $this->assertSame(WorkflowRun::STATUS_FAILED, $run->refresh()->status);
        $this->assertSame('interrupted', $run->erro);
    }

    public function test_a_due_run_that_throws_does_not_hold_back_the_others(): void
    {
        $ai = $this->createMock(AIService::class);
        $ai->method('structured')->willThrowException(new \RuntimeException('API overloaded'));
        $this->app->instance(AIService::class, $ai);
        $workflow = $this->publish([
            'entry_step' => 'esperar',
            'steps' => [
                'esperar' => ['type' => 'wait', 'minutes' => 1, 'next' => 'classificar'],
                'classificar' => ['type' => 'ai_decision', 'prompt' => 'Classifique', 'routes' => ['a' => 'fim'], 'fallback_step' => 'fim'],
                'fim' => ['type' => 'end'],
            ],
        ]);
        $this->dispatchMessage();
        $this->conversation = Conversation::create(['empresa_id' => $this->empresa->id, 'telefone' => '+5547988886666']);
        $this->dispatchMessage();
        $this->travel(2)->minutes();

        app(WorkflowEngine::class)->resumeDueRuns();

        $this->assertSame(
            [WorkflowRun::STATUS_FAILED, WorkflowRun::STATUS_FAILED],
            WorkflowRun::where('workflow_id', $workflow->id)->orderBy('id')->pluck('status')->all(),
        );
    }

    private function publish(array $definition, string $trigger = 'message.received'): Workflow
    {
        $service = app(WorkflowService::class);
        $workflow = $service->create($this->empresa, 'Teste', $definition, $trigger);
        $service->publish($workflow);

        return $workflow;
    }

    private function dispatchMessage(): array
    {
        return app(WorkflowEngine::class)->dispatchForMessage($this->empresa, $this->conversation->refresh(), 'oi');
    }
}
