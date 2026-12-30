<?php

namespace Tests\Feature\Qa;

use App\Jobs\SendOutreachDraftJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\OutreachDraft;
use App\Models\WhatsAppChannel;
use App\Services\Autopilot\AutopilotSupervisor;
use App\Services\Prospecting\LeadAssignmentService;
use App\Services\Prospecting\OutreachService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/** QA: when an approved message leaves, with late workers and a number that is down. */
class OutboundSchedulingTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private Empresa $empresa;
    private WhatsAppChannel $channel;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->at('2026-12-02 10:00'); // a Wednesday
        $this->empresa = $this->empresa();
        $this->channel = $this->channel($this->empresa);
    }

    public function test_a_worker_that_wakes_up_at_night_does_not_send_then(): void
    {
        $draft = $this->approved($this->lead($this->empresa));

        $this->at('2026-12-02 22:00');
        $this->runJob($draft);

        $this->assertDatabaseCount('messages', 0);
        $this->assertSame('approved', $draft->fresh()->status);
        $this->assertSame('2026-12-03 09', $this->local($draft)->format('Y-m-d H'));
    }

    public function test_overdue_messages_keep_their_gap_instead_of_leaving_together(): void
    {
        $first = $this->approved($this->lead($this->empresa));
        $second = $this->approved($this->lead($this->empresa));

        $this->at('2026-12-02 15:00');
        $this->runJob($first);
        $this->runJob($first); // the rebooked job
        $this->assertSame('sent', $first->fresh()->status);
        $this->runJob($second);

        $this->assertSame('approved', $second->fresh()->status);
        $this->assertTrue($second->fresh()->scheduled_for->gte(now()->addSeconds(45)));
    }

    public function test_a_job_a_few_minutes_late_still_sends(): void
    {
        $draft = $this->approved($this->lead($this->empresa));

        $this->travelTo($draft->scheduled_for->addMinutes(3));
        $this->runJob($draft);

        $this->assertSame('sent', $draft->fresh()->status);
    }

    public function test_a_message_waiting_for_its_number_gives_up_after_three_days(): void
    {
        $draft = $this->waitingForNumber();

        foreach (['2026-12-04 09:30', '2026-12-05 10:00', '2026-12-07 10:00'] as $when) {
            $this->at($when);
            $this->runJob($draft);
        }

        $this->assertSame('failed', $draft->fresh()->status);
        $this->assertSame('channel_unavailable', $draft->fresh()->erro);
    }

    public function test_a_contact_who_wrote_while_the_number_was_down_is_not_sent_the_cold_message(): void
    {
        $draft = $this->waitingForNumber();
        $lead = $draft->lead;

        $this->at('2026-12-02 11:00');
        Conversation::create([
            'empresa_id' => $this->empresa->id, 'telefone' => $lead->telefone, 'telefone_e164' => $lead->telefone_e164,
            'lead_id' => $lead->id, 'whatsapp_channel_id' => $this->channel->id, 'status' => 'active',
            'last_inbound_at' => now(),
        ]);
        $this->at('2026-12-02 12:00');
        $this->runJob($draft); // still down
        $this->channel->update(['ativo' => true]);
        $this->at('2026-12-02 13:00');
        $this->runJob($draft);
        $this->runJob($draft);

        $this->assertDatabaseCount('messages', 0);
        $this->assertSame('lead_moved', $draft->fresh()->erro);
    }

    public function test_the_supervisor_leaves_a_message_waiting_for_its_number_to_its_own_retries(): void
    {
        $this->empresa->update(['piloto_ativo' => true, 'piloto_ativado_at' => now()]);
        $draft = $this->waitingForNumber();

        foreach (['2026-12-02 12:00', '2026-12-02 15:30', '2026-12-02 22:00', '2026-12-03 08:00'] as $when) {
            $this->at($when);
            app(AutopilotSupervisor::class)->supervise($this->empresa);
        }

        $this->assertSame('approved', $draft->fresh()->status);
    }

    private function waitingForNumber(): OutreachDraft
    {
        $lead = $this->lead($this->empresa);
        $draft = $this->approved($lead);
        app(LeadAssignmentService::class)->claim($lead->fresh(), $this->channel);
        $this->channel->update(['ativo' => false]);
        $this->travelTo($draft->scheduled_for->addMinute());
        $this->runJob($draft);
        $this->assertSame('channel_unavailable', $draft->fresh()->erro);

        return $draft->fresh();
    }

    private function approved(Lead $lead): OutreachDraft
    {
        $draft = OutreachDraft::create([
            'empresa_id' => $lead->empresa_id, 'lead_id' => $lead->id, 'whatsapp_channel_id' => $this->channel->id,
            'texto_final' => 'Oi! Vocês ainda marcam horário só pelo WhatsApp?', 'status' => 'draft',
        ]);

        return app(OutreachService::class)->approve($draft);
    }

    private function runJob(OutreachDraft $draft): void
    {
        (new SendOutreachDraftJob($draft->id))->handle(app(OutreachService::class));
    }

    private function at(string $local): void
    {
        $this->travelTo(CarbonImmutable::parse($local, 'America/Sao_Paulo')->utc());
    }

    private function local(OutreachDraft $draft): CarbonImmutable
    {
        return CarbonImmutable::parse($draft->fresh()->scheduled_for)->setTimezone('America/Sao_Paulo');
    }
}
