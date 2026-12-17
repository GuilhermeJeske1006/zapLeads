<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\LeadMilestone;
use App\Models\Meeting;
use App\Models\Message;
use App\Models\OpportunityTask;
use App\Models\ScheduledCallback;
use App\Models\Sequence;
use App\Models\SequenceEnrollment;
use App\Models\WhatsAppChannel;
use App\Services\Prospecting\FollowUpCadence;
use App\Services\Prospecting\LeadJourney;
use App\Services\Prospecting\NextActionRunner;
use App\Services\Prospecting\OpportunityFollowUp;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class LeadJourneyTest extends TestCase
{
    use MakesProspects;
    use RefreshDatabase;

    private Empresa $empresa;
    private WhatsAppChannel $channel;

    protected function setUp(): void
    {
        parent::setUp();
        // A Tuesday, 10:00 in São Paulo: inside the sending window.
        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00', 'America/Sao_Paulo')->utc());
        Queue::fake();
        config(['prospecting.memoria_ia' => false]);
        $this->empresa = $this->empresa(['bot_ativo' => true, 'timezone' => 'America/Sao_Paulo']);
        $this->channel = $this->channel($this->empresa);
    }

    public function test_the_journey_follows_the_facts_and_records_each_state_once(): void
    {
        $lead = $this->lead($this->empresa);
        $this->assertSame('elegivel', $lead->fresh()->jornada_estado);

        $lead->update(['status' => 'abordado']);
        $this->assertSame('contato_iniciado', $lead->fresh()->jornada_estado);

        $conversation = $this->conversation($lead);
        $lead->update(['status' => 'respondeu']);
        $this->assertSame('respondendo', $lead->fresh()->jornada_estado);

        $this->empresa->update(['agenda_ativa' => true]);
        $conversation->update(['etapa_bot' => 'convite']);
        $this->assertSame('escolhendo_horario', $lead->fresh()->jornada_estado);

        Meeting::create([
            'empresa_id' => $this->empresa->id, 'lead_id' => $lead->id, 'conversation_id' => $conversation->id,
            'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addMinutes(30), 'slot_key' => 'x',
        ]);
        $this->assertSame('agendado', $lead->fresh()->jornada_estado);

        $stages = LeadMilestone::where('lead_id', $lead->id)->where('stage', 'like', 'j:%')->orderBy('id')->pluck('stage')->all();
        $this->assertSame(['j:elegivel', 'j:contato_iniciado', 'j:respondendo', 'j:escolhendo_horario', 'j:agendado'], $stages);
        $this->assertSame(5, \App\Models\AuditLog::where('action', 'journey.transition')->where('target_id', $lead->id)->count());
    }

    public function test_exits_permission_callback_takeover_and_opt_out(): void
    {
        $lead = $this->lead($this->empresa, ['telefone' => '+55 47 99111-0001']);
        app(\App\Services\Prospecting\ContactPermissionService::class)->revoke($this->empresa->id, $lead->telefone_e164);
        config(['prospecting.require_permission' => true]);
        $this->assertSame('aguardando_permissao', app(LeadJourney::class)->sync($lead->fresh()));

        $lead->update(['status' => 'respondeu']);
        $conversation = $this->conversation($lead);
        $source = Message::create(['conversation_id' => $conversation->id, 'sender' => 'lead', 'message' => 'Me chama amanhã', 'type' => 'text', 'status' => 'received']);
        ScheduledCallback::create([
            'empresa_id' => $this->empresa->id, 'lead_id' => $lead->id, 'conversation_id' => $conversation->id, 'source_message_id' => $source->id,
            'recipient_phone' => $lead->telefone_e164, 'timezone' => 'America/Sao_Paulo', 'due_at' => now()->addDay(),
            'status' => 'scheduled', 'confirmation' => 'ok', 'request' => [],
        ]);
        $this->assertSame('retorno_programado', $lead->fresh()->jornada_estado);

        $conversation->update(['automation_mode' => 'human']);
        $this->assertSame('aguardando_humano', $lead->fresh()->jornada_estado);

        $lead->update(['opted_out_at' => now()]);
        $this->assertSame('opt_out', $lead->fresh()->jornada_estado);

        // Facts don't lift an opt-out: only a person does.
        $lead->update(['opted_out_at' => null]);
        $this->assertSame('opt_out', $lead->fresh()->jornada_estado);
        app(LeadJourney::class)->reopen($lead->fresh());
        $this->assertSame('aguardando_humano', $lead->fresh()->jornada_estado);
    }

    public function test_cadence_without_reply_ends_as_no_answer_and_d10_is_off(): void
    {
        $lead = $this->lead($this->empresa);
        $lead->update(['status' => 'abordado']);
        $sequence = app(FollowUpCadence::class)->sequenceFor($this->empresa);
        $enrollment = SequenceEnrollment::create(['sequence_id' => $sequence->id, 'lead_id' => $lead->id, 'current_step' => 2, 'status' => 'active', 'next_send_at' => now()]);

        // D5 went out: with D10 off nothing is left.
        $method = new \ReflectionMethod(FollowUpCadence::class, 'scheduleAfter');
        $method->invoke(app(FollowUpCadence::class), $enrollment, 2);
        $this->assertSame('completed', $enrollment->fresh()->status);
        $this->assertSame('sem_resposta', $lead->fresh()->jornada_estado);

        config(['prospecting.cadence.3.ativo' => true]);
        $other = $this->lead($this->empresa);
        $enrollment2 = SequenceEnrollment::create(['sequence_id' => $sequence->id, 'lead_id' => $other->id, 'current_step' => 2, 'status' => 'active', 'next_send_at' => now()]);
        $method->invoke(app(FollowUpCadence::class), $enrollment2, 2);
        $this->assertSame(3, $enrollment2->fresh()->current_step);
        $this->assertSame('active', $enrollment2->fresh()->status);
    }

    public function test_the_bot_takes_a_quiet_conversation_up_once(): void
    {
        [$lead, $conversation] = $this->quietInterestedLead();

        app(OpportunityFollowUp::class)->reconcile($this->empresa);
        $task = OpportunityTask::where('lead_id', $lead->id)->where('status', 'open')->sole();
        $this->assertSame('qualify_interest', $task->kind);
        $this->assertSame(OpportunityTask::DONO_BOT, $task->dono);

        // Not due yet.
        $this->assertSame(0, app(NextActionRunner::class)->runDue());

        $this->travel(5)->hours();
        $this->assertSame(1, app(NextActionRunner::class)->runDue());
        Queue::assertPushed(SendWhatsAppMessageJob::class, 1);
        $this->assertSame('done', $task->fresh()->status);
        $this->assertSame('journey_follow_up', Message::latest('id')->first()->automation_purpose);

        // Done once: reconcile doesn't plan it again for the same silence.
        app(OpportunityFollowUp::class)->reconcile($this->empresa);
        $this->travel(5)->hours();
        $this->assertSame(0, app(NextActionRunner::class)->runDue());

        // After the usual time to answer, the journey says so.
        app(OpportunityFollowUp::class)->reconcile($this->empresa);
        $this->assertSame('sem_resposta', $lead->fresh()->jornada_estado);
    }

    public function test_a_reply_before_the_task_runs_cancels_it(): void
    {
        [$lead, $conversation] = $this->quietInterestedLead();
        app(OpportunityFollowUp::class)->reconcile($this->empresa);
        $task = OpportunityTask::where('lead_id', $lead->id)->where('status', 'open')->sole();

        $this->travel(5)->hours();
        Message::create(['conversation_id' => $conversation->id, 'sender' => 'lead', 'message' => 'Oi, voltei', 'type' => 'text', 'status' => 'received']);
        $conversation->update(['last_inbound_at' => now()]);

        $this->assertSame('cancelled:new_reply', app(NextActionRunner::class)->run($task->id));
        Queue::assertNotPushed(SendWhatsAppMessageJob::class);
    }

    public function test_without_permission_or_on_the_official_number_it_goes_to_a_person(): void
    {
        [$lead, $conversation] = $this->quietInterestedLead();
        app(OpportunityFollowUp::class)->reconcile($this->empresa);
        $task = OpportunityTask::where('lead_id', $lead->id)->where('status', 'open')->sole();

        app(\App\Services\Prospecting\ContactPermissionService::class)->revoke($this->empresa->id, $lead->telefone_e164);
        $this->travel(5)->hours();
        $this->assertSame('human:permission_required', app(NextActionRunner::class)->run($task->id));
        $this->assertSame(OpportunityTask::DONO_HUMANO, $task->fresh()->dono);
        $this->assertSame('open', $task->fresh()->status);
        Queue::assertNotPushed(SendWhatsAppMessageJob::class);
    }

    public function test_outside_hours_it_waits_for_the_next_window(): void
    {
        [$lead] = $this->quietInterestedLead();
        app(OpportunityFollowUp::class)->reconcile($this->empresa);
        $task = OpportunityTask::where('lead_id', $lead->id)->where('status', 'open')->sole();

        $this->travelTo(CarbonImmutable::parse('2026-12-15 21:30', 'America/Sao_Paulo')->utc());
        $this->assertSame('waiting:outside_hours', app(NextActionRunner::class)->run($task->id));
        $this->assertSame('2026-12-16 09:00', $task->fresh()->bloqueado_ate->setTimezone('America/Sao_Paulo')->format('Y-m-d H:i'));
        Queue::assertNotPushed(SendWhatsAppMessageJob::class);
    }

    /** @return array{0: Lead, 1: Conversation} */
    private function quietInterestedLead(): array
    {
        $lead = $this->lead($this->empresa);
        $lead->update(['status' => 'respondeu']);
        $conversation = $this->conversation($lead);
        Message::create(['conversation_id' => $conversation->id, 'sender' => 'lead', 'message' => 'Como funciona?', 'type' => 'text', 'status' => 'received']);
        $conversation->update(['last_inbound_at' => now()]);
        Message::create(['conversation_id' => $conversation->id, 'sender' => 'user', 'message' => 'Quantos pedidos vocês fazem por dia?', 'type' => 'text', 'status' => 'sent', 'ai_generated' => true]);

        return [$lead->fresh(), $conversation->fresh()];
    }

    private function conversation(Lead $lead): Conversation
    {
        return Conversation::create([
            'empresa_id' => $this->empresa->id, 'lead_id' => $lead->id, 'telefone' => $lead->telefone_e164,
            'status' => 'active', 'whatsapp_channel_id' => $this->channel->id, 'last_inbound_at' => now(),
        ]);
    }
}
