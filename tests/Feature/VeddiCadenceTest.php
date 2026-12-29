<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\OpportunityTask;
use App\Models\OutreachDraft;
use App\Models\SequenceEnrollment;
use App\Services\Prospecting\FollowUpCadence;
use App\Services\Prospecting\OpportunityFollowUp;
use App\Services\Prospecting\OutreachService;
use App\Services\Prospecting\SilenceFollowUp;
use App\Services\WhatsAppService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/** Veddi's take-ups: D2, D5 and D10 counted from the first message, one sequence, D30 only internal. */
class VeddiCadenceTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private const PLAYBOOK = ['chave' => 'veddi', 'vendas_telefone' => '+5544991886565', 'suporte_telefone' => '+5544920073195'];

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        config(['prospecting.cadence.3.ativo' => false]);
        $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00', 'America/Sao_Paulo')->utc());
    }

    public function test_days_count_from_the_first_message_and_the_goodbye_is_on(): void
    {
        $lead = $this->prospect();
        $start = now()->copy();
        $this->sendFirst($lead);
        $enrollment = SequenceEnrollment::sole();
        $this->assertDue($start->copy()->addHours(48), $enrollment);

        // Reviewed a day late: D5 is still five days after the first message.
        $this->travel(70)->hours();
        $this->sendStep($enrollment, 1);
        $this->assertDue($start->copy()->addHours(120), $enrollment);

        $this->travel(50)->hours();
        $this->sendStep($enrollment, 2);
        $this->assertSame(3, $enrollment->fresh()->current_step);
        $this->assertDue($start->copy()->addHours(240), $enrollment);

        $this->travel(120)->hours();
        $this->sendStep($enrollment, 3);
        $this->assertSame('completed', $enrollment->fresh()->status);
    }

    public function test_a_very_late_follow_up_keeps_a_day_before_the_next(): void
    {
        $lead = $this->prospect();
        $this->sendFirst($lead);
        $enrollment = SequenceEnrollment::sole();

        $this->travel(110)->hours();
        $this->sendStep($enrollment, 1);

        $this->assertDue(now()->addHours(24), $enrollment);
    }

    public function test_without_the_playbook_the_global_setting_stands(): void
    {
        $lead = $this->prospect(playbook: null);
        $this->sendFirst($lead);
        $enrollment = SequenceEnrollment::sole();

        $this->travel(48)->hours();
        $this->sendStep($enrollment, 1);
        $this->assertDue(now()->addHours(72), $enrollment);
        $this->travel(72)->hours();
        $this->sendStep($enrollment, 2);

        $this->assertSame('completed', $enrollment->fresh()->status);
    }

    public function test_a_second_first_message_does_not_start_the_sequence_over(): void
    {
        $lead = $this->prospect();
        $this->sendFirst($lead);
        $enrollment = SequenceEnrollment::sole();
        $due = $enrollment->next_send_at;

        $this->travel(20)->hours();
        $this->sendFirst($lead);

        $this->assertEquals($due, $enrollment->fresh()->next_send_at);
        $this->assertSame(1, SequenceEnrollment::count());
    }

    public function test_a_repeated_job_does_not_write_the_step_twice(): void
    {
        $lead = $this->prospect();
        $this->sendFirst($lead);
        $enrollment = SequenceEnrollment::sole();
        $this->travel(48)->hours();

        $draft = app(FollowUpCadence::class)->due($enrollment->fresh(), 1);
        $draft->update(['status' => 'failed', 'erro' => 'generation_failed']);

        $this->assertNull(app(FollowUpCadence::class)->due($enrollment->fresh(), 1));
        $this->assertSame(2, OutreachDraft::count());
    }

    public function test_a_reply_an_instant_before_the_send_holds_the_queued_follow_up(): void
    {
        $this->fakeWuzapi();
        $lead = $this->prospect();
        $outreach = app(OutreachService::class);
        $first = $this->draft($lead);
        $outreach->send($outreach->approve($first));
        $this->travel(48)->hours();
        $followUp = $this->draft($lead, ['etapa' => 1, 'sequence_enrollment_id' => SequenceEnrollment::sole()->id]);
        $message = $outreach->send($outreach->approve($followUp));

        $message->conversation->messages()->create(['sender' => 'lead', 'message' => 'Oi', 'type' => 'text', 'status' => 'delivered']);
        $outreach->markReplied($lead->empresa_id, $lead->telefone_e164);

        $job = new SendWhatsAppMessageJob($message, $followUp->id);
        $job->handle(app(WhatsAppService::class));
        $job->failed(null);

        $this->assertSame(['failed', 'contact_replied'], [$message->fresh()->status, $message->fresh()->error_code]);
        $this->assertSame(['skipped', 'lead_moved'], [$followUp->fresh()->status, $followUp->fresh()->erro]);
        $this->assertSame([0], $lead->outreachAttempts()->pluck('etapa')->all());
        $this->assertNotNull($lead->outreachAttempts()->sole()->responded_at);
    }

    public function test_silence_and_next_actions_leave_take_ups_to_the_cadence(): void
    {
        config(['prospecting.silence_commercial' => true]);
        $lead = $this->prospect(empresa: ['bot_ativo' => true, 'agenda_ativa' => true]);
        $outreach = app(OutreachService::class);
        $conversation = $outreach->send($outreach->approve($this->draft($lead)))->conversation;
        $conversation->messages()->create(['sender' => 'lead', 'message' => 'Me conta mais', 'type' => 'text', 'status' => 'delivered']);
        $conversation->update(['last_inbound_at' => now(), 'etapa_bot' => 'convite']);
        $reply = $conversation->messages()->create(['sender' => 'user', 'message' => 'Quer um exemplo?', 'type' => 'text', 'status' => 'sent']);
        $silence = app(SilenceFollowUp::class);
        $silence->watch($conversation, $reply);
        $lead->update(['status' => 'respondeu']);

        $this->travel(5)->hours();
        $before = Message::count();

        $this->assertSame(0, $silence->sweep());
        $this->assertSame($before, Message::count());
        $this->assertNull($conversation->fresh()->silencio_message_id);
        $conversation->messages()->create(['sender' => 'lead', 'message' => 'ok', 'type' => 'text', 'status' => 'delivered']);
        $this->assertSame('human', app(OpportunityFollowUp::class)->next($lead->fresh())['owner']);
    }

    public function test_day_30_is_an_internal_review_only(): void
    {
        $lead = $this->prospect();
        $start = now()->copy();
        $this->finishSequence($lead);
        $sent = [OutreachDraft::count(), Message::count()];

        $followUp = app(OpportunityFollowUp::class);
        $followUp->reconcile($lead->empresa);
        $followUp->reconcile($lead->empresa);

        $task = OpportunityTask::where('status', 'open')->sole();
        $this->assertSame(['d30_review', OpportunityTask::DONO_HUMANO], [$task->kind, $task->dono]);
        $this->assertTrue($task->due_at->equalTo($start->addDays(30)));
        $this->assertSame($sent, [OutreachDraft::count(), Message::count()]);

        $lead->update(['opted_out_at' => now()]);
        $followUp->reconcile($lead->empresa);
        $this->assertSame(0, OpportunityTask::where('status', 'open')->count());
    }

    private function prospect(?array $playbook = self::PLAYBOOK, array $empresa = []): Lead
    {
        $empresa = $this->empresa($empresa + ['nome' => 'Veddi', 'playbook_prospeccao' => $playbook]);
        $this->channel($empresa);

        return $this->lead($empresa);
    }

    private function draft(Lead $lead, array $attributes = []): OutreachDraft
    {
        return OutreachDraft::create($attributes + [
            'empresa_id' => $lead->empresa_id, 'lead_id' => $lead->id, 'status' => 'draft',
            'texto_final' => 'Oi! Aqui é a Ana da Veddi. Quem cuida dos pedidos aí?', 'variante_escolhida' => 'roteamento',
        ]);
    }

    private function sendFirst(Lead $lead): void
    {
        $draft = $this->draft($lead);
        app(OutreachService::class)->markAssisted($draft, $draft->texto_final);
    }

    private function sendStep(SequenceEnrollment $enrollment, int $etapa): void
    {
        $draft = $this->draft($enrollment->lead, ['etapa' => $etapa, 'sequence_enrollment_id' => $enrollment->id]);
        app(OutreachService::class)->markAssisted($draft, 'Follow-up?');
    }

    private function finishSequence(Lead $lead): void
    {
        $this->sendFirst($lead);
        $enrollment = SequenceEnrollment::sole();
        foreach ([1 => 48, 2 => 72, 3 => 120] as $etapa => $hours) {
            $this->travel($hours)->hours();
            $this->sendStep($enrollment->fresh(), $etapa);
        }
    }

    private function assertDue(\DateTimeInterface $expected, SequenceEnrollment $enrollment): void
    {
        $this->assertSame($expected->format('Y-m-d H:i'), CarbonImmutable::instance($enrollment->fresh()->next_send_at)
            ->setTimezone($expected->getTimezone())->format('Y-m-d H:i'));
    }
}
