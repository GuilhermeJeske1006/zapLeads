<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsAppMessageJob;
use App\Livewire\Autopilot\AutopilotPanel;
use App\Livewire\Leads\LeadDossier;
use App\Models\ContactPermission;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\LeadMilestone;
use App\Models\Meeting;
use App\Models\OpportunityTask;
use App\Models\OutreachAttempt;
use App\Models\ScheduledCallback;
use App\Services\Autopilot\AutopilotService;
use App\Services\Autopilot\OperationHealth;
use App\Services\Autopilot\OperationReadiness;
use App\Services\LeadMessenger;
use App\Services\Metrics\FunnelReport;
use App\Services\Prospecting\AngleExperiment;
use App\Services\Prospecting\CallbackService;
use App\Services\Prospecting\ContactEligibility;
use App\Services\Prospecting\ContactPermissionService;
use App\Services\Prospecting\LeadQuality;
use App\Services\Prospecting\OpportunityFollowUp;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class ProspectingQualityTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Notification::fake();
        Http::preventStrayRequests();
        app()->setLocale('pt_BR');
    }

    public function test_public_phone_and_fit_do_not_grant_permission_or_interest(): void
    {
        $empresa = $this->empresa();
        $lead = $this->lead($empresa);
        config(['prospecting.require_permission' => true]);
        ContactPermission::query()->delete();

        $quality = app(LeadQuality::class)->summary($lead);
        $this->assertSame('permission_required', $quality['reason']);
        $this->assertSame('unknown', $quality['interest']);
        $this->assertSame([], app(AutopilotService::class)->candidates($empresa)->modelKeys());
        $this->assertSame('permission_required', app(LeadMessenger::class)->send($lead, 'Olá!'));
        Queue::assertNotPushed(SendWhatsAppMessageJob::class);
    }

    public function test_without_the_rule_only_a_revoked_permission_blocks(): void
    {
        config(['prospecting.require_permission' => false]);
        $empresa = $this->empresa();
        $lead = $this->lead($empresa);
        ContactPermission::query()->delete();

        $this->assertNull(app(ContactEligibility::class)->reason($lead));
        $this->assertSame([$lead->id], app(AutopilotService::class)->candidates($empresa)->modelKeys());

        $permissions = app(ContactPermissionService::class);
        $permissions->grant($empresa, $lead->telefone_e164, 'form', 'Solicitação explícita fictícia.');
        $permissions->revoke($empresa->id, $lead->telefone_e164);

        $this->assertSame('permission_required', app(ContactEligibility::class)->reason($lead));
        $this->assertSame([], app(AutopilotService::class)->candidates($empresa)->modelKeys());
    }

    public function test_drafts_thrown_away_by_the_pause_do_not_exclude_the_lead(): void
    {
        $empresa = $this->empresa();
        $lead = $this->lead($empresa);
        $draft = $empresa->outreachDrafts()->create(['lead_id' => $lead->id, 'status' => 'skipped', 'erro' => 'operation_paused']);
        $autopilot = app(AutopilotService::class);

        $this->assertSame([$lead->id], $autopilot->candidates($empresa)->modelKeys());
        $this->assertSame(0, $autopilot->queuedToday($empresa));
        $this->assertSame(1, $autopilot->selectionFunnel($empresa)['qualified']);

        $draft->update(['erro' => null]);

        $this->assertSame([], $autopilot->candidates($empresa)->modelKeys());
        $this->assertSame(0, $autopilot->selectionFunnel($empresa)['never_approached']);
    }

    public function test_permission_expires_and_never_crosses_tenants_or_numbers(): void
    {
        $empresa = $this->empresa();
        $lead = $this->lead($empresa);
        $other = $this->empresa();
        $permissions = app(ContactPermissionService::class);
        $this->assertFalse($permissions->allows($other->id, $lead->telefone_e164));
        $this->assertFalse($permissions->allows($empresa->id, '+5547999997777'));
        ContactPermission::query()->update(['expires_at' => now()]);
        $this->assertFalse($permissions->allows($empresa->id, $lead->telefone_e164));
        $permissions->grant($empresa, $lead->telefone_e164, 'form', 'Solicitação explícita fictícia.', expiresAt: now()->addHour());
        $this->assertTrue($permissions->allows($empresa->id, $lead->telefone_e164));
        $this->travel(61)->minutes();
        $this->assertFalse($permissions->allows($empresa->id, $lead->telefone_e164));
    }

    public function test_permission_cannot_be_recorded_with_public_source_or_foreign_actor(): void
    {
        $empresa = $this->empresa();
        $other = $this->empresa();
        foreach ([['public_website', $empresa->user_id], ['form', $other->user_id]] as [$source, $actor]) {
            try {
                app(ContactPermissionService::class)->grant($empresa, '+5547999997777', $source, 'Evidência fictícia informada.', $actor);
                $this->fail('A concessão inválida deveria ser recusada.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('permissionEvidence', $e->errors());
            }
        }
        $this->assertDatabaseCount('contact_permissions', 0);
    }

    public function test_stale_phone_and_ambiguous_identity_stop_contact(): void
    {
        $lead = $this->lead($this->empresa(), ['enriched_at' => now()->subDays(31)]);
        $this->assertSame('contact_stale', app(ContactEligibility::class)->reason($lead));
        $lead->update(['enriched_at' => now(), 'cnpj_match_status' => 'ambiguo']);
        $this->assertSame('identity_ambiguous', app(ContactEligibility::class)->reason($lead));
    }

    public function test_revocation_after_queueing_blocks_the_provider(): void
    {
        $empresa = $this->empresa();
        $this->channel($empresa);
        $lead = $this->lead($empresa);
        $this->assertSame(LeadMessenger::SENT, app(LeadMessenger::class)->send($lead, 'Mensagem fictícia.'));
        $message = $lead->conversations()->sole()->messages()->sole();
        app(ContactPermissionService::class)->revoke($empresa->id, $lead->telefone_e164);
        (new SendWhatsAppMessageJob($message))->handle(app(WhatsAppService::class));
        $this->assertSame('failed', $message->fresh()->status);
        $this->assertNull($message->fresh()->provider_message_id);
        Http::assertNothingSent();
    }

    public function test_takeover_after_queueing_blocks_the_provider(): void
    {
        $empresa = $this->empresa();
        $this->channel($empresa);
        $lead = $this->lead($empresa);
        app(LeadMessenger::class)->send($lead, 'Mensagem fictícia.');
        $conversation = $lead->conversations()->sole();
        $message = $conversation->messages()->sole();
        $conversation->takeOver();
        (new SendWhatsAppMessageJob($message))->handle(app(WhatsAppService::class));
        $this->assertSame('failed', $message->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_reply_does_not_count_as_interest_and_meeting_history_survives_discard(): void
    {
        $empresa = $this->empresa();
        $lead = $this->lead($empresa, ['status' => 'respondeu']);
        $this->assertSame('unknown', app(LeadQuality::class)->summary($lead)['interest']);
        $meeting = Meeting::create(['empresa_id' => $empresa->id, 'lead_id' => $lead->id,
            'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addMinutes(30)]);
        $meeting->update(['status' => Meeting::DONE]);
        $lead->update(['status' => 'proposta']);
        $lead->update(['status' => 'convertido']);
        $lead->update(['status' => 'descartado']);
        $report = app(FunnelReport::class);
        $this->assertSame(1, $report->funnel($empresa)['reuniao']);
        $this->assertSame(1, $report->funnel($empresa)['convertidos']);
        $this->assertSame(1, $report->outcomes($empresa->id)['attended']);
        $this->assertSame(1, $report->outcomes($empresa->id)['proposals']);
        $this->assertSame(0, $report->outcomes($this->empresa()->id)['attended']);
    }

    public function test_reconcile_is_idempotent_assigns_owner_and_closes_terminal_tasks(): void
    {
        $empresa = $this->empresa();
        $lead = $this->lead($empresa, ['status' => 'proposta']);
        $followUp = app(OpportunityFollowUp::class);
        $followUp->reconcile($empresa);
        $followUp->reconcile($empresa);
        $task = OpportunityTask::sole();
        $this->assertSame('proposal_follow_up', $task->kind);
        $this->assertSame($empresa->user_id, $task->assigned_to);
        $this->assertTrue($task->due_at->equalTo($lead->milestones()->where('stage', 'proposta')->first()->reached_at->addHours(48)));
        $lead->update(['status' => 'convertido']);
        $followUp->reconcile($empresa);
        $this->assertSame('cancelled', $task->fresh()->status);
    }

    public function test_completing_task_keeps_the_new_date_after_reconciliation(): void
    {
        $empresa = $this->empresa(['timezone' => 'America/Sao_Paulo']);
        $lead = $this->lead($empresa, ['status' => 'respondeu']);
        app(OpportunityFollowUp::class)->reconcile($empresa);
        $task = OpportunityTask::sole();
        $date = now('America/Sao_Paulo')->addDays(2)->startOfMinute();
        Livewire::actingAs($empresa->user)->test(AutopilotPanel::class, ['empresa' => $empresa])
            ->set("taskResolutions.{$task->id}", 'Contato pediu retorno depois de avaliar a proposta.')
            ->set("taskNextDates.{$task->id}", $date->format('Y-m-d\TH:i'))
            ->call('concluirPendencia', $task->id)->assertHasNoErrors();
        app(OpportunityFollowUp::class)->reconcile($empresa);
        $this->assertSame('done', $task->fresh()->status);
        $next = OpportunityTask::where('status', 'open')->sole();
        $this->assertSame('manual_follow_up', $next->kind);
        $this->assertTrue($next->due_at->equalTo($date));
        $this->assertSame($next->source_key, app(OpportunityFollowUp::class)->next($lead)['key']);
    }

    public function test_task_completion_requires_future_date_and_tenant_ownership(): void
    {
        $empresa = $this->empresa();
        $other = $this->empresa();
        $this->lead($other);
        app(OpportunityFollowUp::class)->reconcile($other);
        $task = OpportunityTask::sole();
        $panel = Livewire::actingAs($empresa->user)->test(AutopilotPanel::class, ['empresa' => $empresa]);
        $panel->set("taskResolutions.{$task->id}", 'Registro fictício suficientemente detalhado.')
            ->set("taskNextDates.{$task->id}", now()->subDay()->format('Y-m-d\TH:i'))
            ->call('concluirPendencia', $task->id)->assertHasErrors("taskNextDates.{$task->id}");
        $this->assertSame('open', $task->fresh()->status);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $panel->set("taskNextDates.{$task->id}", now()->addDay()->format('Y-m-d\TH:i'))
            ->call('concluirPendencia', $task->id);
        $this->assertSame('open', $task->fresh()->status);
    }

    public function test_readiness_requires_heartbeats_persistent_queue_and_monitoring(): void
    {
        config(['operations.require_runtime_health' => true]);
        $this->assertFalse(app(OperationReadiness::class)->report()['healthy']);
        foreach (['scheduler', 'worker:default', 'worker:enrichment', 'self-test'] as $name) {
            app(OperationHealth::class)->beat($name, ['passed' => true]);
        }
        config(['queue.default' => 'database', 'mail.default' => 'smtp', 'operations.health_token' => str_repeat('x', 32)]);
        $this->assertTrue(app(OperationReadiness::class)->report()['healthy']);
        $this->travel(11)->minutes();
        $this->assertFalse(app(OperationReadiness::class)->report()['healthy']);
    }

    public function test_third_party_callback_waits_for_recipient_permission(): void
    {
        config(['prospecting.require_permission' => true]);
        $empresa = $this->empresa(['bot_ativo' => true]);
        $lead = $this->lead($empresa);
        $conversation = Conversation::create(['empresa_id' => $empresa->id, 'lead_id' => $lead->id,
            'telefone' => $lead->telefone, 'status' => 'active']);
        $source = $conversation->messages()->create(['sender' => 'lead', 'message' => 'Fale amanhã com João no 47 99999-7777.', 'type' => 'text', 'status' => 'delivered']);
        app(CallbackService::class)->apply($conversation, $lead, $source, ['acao' => 'agendar', 'outro_contato' => true,
            'telefone' => '+5547999997777', 'quando' => now()->addDay()->format('Y-m-d H:i')]);
        $this->assertSame('awaiting_details', ScheduledCallback::sole()->status);
        $this->assertNull(ScheduledCallback::sole()->recipient_conversation_id);
        $this->assertSame(0, app(CallbackService::class)->sendDue());
    }

    public function test_expired_callback_does_not_replay_after_outage(): void
    {
        $empresa = $this->empresa(['bot_ativo' => true]);
        $this->channel($empresa);
        $lead = $this->lead($empresa);
        $conversation = Conversation::create(['empresa_id' => $empresa->id, 'lead_id' => $lead->id,
            'telefone' => $lead->telefone, 'status' => 'active']);
        $source = $conversation->messages()->create(['sender' => 'lead', 'message' => 'Retorne amanhã.', 'type' => 'text', 'status' => 'delivered']);
        app(CallbackService::class)->apply($conversation, $lead, $source, ['acao' => 'agendar', 'outro_contato' => false,
            'quando' => now()->addDay()->format('Y-m-d H:i')]);
        $callback = ScheduledCallback::sole();
        $this->travelTo($callback->due_at->copy()->addHours(25));
        $this->assertSame(0, app(CallbackService::class)->sendDue());
        $this->assertSame('cancelled', $callback->fresh()->status);
        Queue::assertNotPushed(SendWhatsAppMessageJob::class);
    }

    public function test_reply_volume_and_recent_results_do_not_choose_commercial_winner(): void
    {
        $empresa = $this->empresa();
        $lead = $this->lead($empresa);
        $attempt = OutreachAttempt::create(['empresa_id' => $empresa->id, 'lead_id' => $lead->id,
            'canal' => 'assisted', 'mensagem' => 'Olá!', 'variante' => 'observacao', 'etapa' => 0, 'responded_at' => now()]);
        $attempt->forceFill(['created_at' => now()->subDays(8)])->save();
        $experiment = app(AngleExperiment::class);
        $this->assertSame(0, $experiment->commercialStats($empresa->id)['observacao']['respostas']);
        LeadMilestone::record($lead, 'interesse', evidence: 'Interesse explícito fictício.');
        $this->assertSame(1, $experiment->commercialStats($empresa->id)['observacao']['respostas']);
        OutreachAttempt::create(['empresa_id' => $empresa->id, 'lead_id' => $lead->id,
            'canal' => 'assisted', 'mensagem' => 'Olá!', 'variante' => 'roteamento', 'etapa' => 0]);
        $this->assertSame(0, $experiment->commercialStats($empresa->id)['roteamento']['envios']);
    }

    public function test_cancelled_meeting_blocks_an_already_queued_reminder(): void
    {
        $empresa = $this->empresa();
        $this->channel($empresa);
        $lead = $this->lead($empresa);
        $meeting = Meeting::create(['empresa_id' => $empresa->id, 'lead_id' => $lead->id,
            'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addMinutes(30)]);
        $outcome = app(LeadMessenger::class)->send($lead, 'Lembrete fictício.',
            beforeDispatch: fn ($message) => $message->update(['meeting_id' => $meeting->id]), purpose: 'meeting_reminder');
        $this->assertSame(LeadMessenger::SENT, $outcome);
        $message = $lead->conversations()->sole()->messages()->sole();
        $meeting->update(['status' => Meeting::CANCELLED]);
        (new SendWhatsAppMessageJob($message))->handle(app(WhatsAppService::class));
        $this->assertSame('failed', $message->fresh()->status);
        Http::assertNothingSent();
    }
}
