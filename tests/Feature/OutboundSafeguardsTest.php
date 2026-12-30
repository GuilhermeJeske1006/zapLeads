<?php

namespace Tests\Feature;

use App\Jobs\DeliverAutomatedReplyJob;
use App\Jobs\GenerateOutreachDraftJob;
use App\Jobs\SendOutreachDraftJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\OutreachAttempt;
use App\Models\OutreachDraft;
use App\Models\SequenceEnrollment;
use App\Models\WhatsAppChannel;
use App\Services\ChannelHealthService;
use App\Services\Prospecting\FollowUpCadence;
use App\Services\Prospecting\OutreachScheduler;
use App\Services\Prospecting\OutreachService;
use App\Services\Tenancy\TenantContext;
use App\Services\WhatsApp\WuzapiException;
use App\Services\WhatsAppService;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/** What keeps the outbound side from sending twice, sending when it shouldn't or burning a number. */
class OutboundSafeguardsTest extends TestCase
{
    use MakesProspects;
    use RefreshDatabase;

    private Empresa $company;
    private WhatsAppChannel $number;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00', 'America/Sao_Paulo')->utc());
        Queue::fake([SendOutreachDraftJob::class, GenerateOutreachDraftJob::class]);
        $this->fakeWuzapi();
        $this->company = $this->empresa(['timezone' => 'America/Sao_Paulo']);
        $this->number = $this->channel($this->company);
    }

    public function test_a_person_replies_from_the_panel_while_everything_is_paused_and_the_bot_does_not(): void
    {
        $lead = $this->lead($this->company);
        $this->company->update(['operacao_pausada_at' => now()]);
        $typed = $this->message($lead, ['origem' => Message::ORIGEM_PAINEL]);
        $automatic = $this->message($lead, ['ai_generated' => true, 'automation_purpose' => 'reply']);

        $whatsapp = app(WhatsAppService::class);
        $sent = $whatsapp->sendTextMessage($lead->telefone, 'Oi', $this->company->id, $this->number, $typed);
        $blocked = $whatsapp->sendTextMessage($lead->telefone, 'Oi', $this->company->id, $this->number, $automatic);

        $this->assertTrue($sent['success']);
        $this->assertSame('operation_paused', $blocked['error']);
        Http::assertSentCount(1);
    }

    public function test_a_send_that_died_mid_call_is_unknown_and_never_repeated(): void
    {
        $message = $this->message($this->lead($this->company));
        Cache::put("message:inflight:{$message->id}", true);

        (new SendWhatsAppMessageJob($message))->handle(app(WhatsAppService::class));

        $this->assertSame('unknown', $message->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_a_draft_dropped_by_the_pause_comes_back_to_review(): void
    {
        $draft = $this->draftFor($this->lead($this->company), ['status' => 'skipped', 'erro' => 'operation_paused']);

        app(OutreachService::class)->restore($draft);

        $this->assertSame('draft', $draft->fresh()->status);
        $this->assertNull($draft->fresh()->erro);
        $this->assertNotNull($draft->fresh()->primeiro_contato_chave);
    }

    public function test_whatsapp_holding_the_number_back_pauses_its_prospecting(): void
    {
        $this->fakeWuzapi(['wuzapi.test/chat/send/text' => Http::response(
            ['code' => 500, 'success' => false, 'error' => 'error sending message: server returned error 463'], 500)]);
        $lead = $this->lead($this->company);

        $result = app(WhatsAppService::class)->sendTextMessage($lead->telefone, 'Oi', $this->company->id, $this->number, $this->message($lead));

        $this->assertSame('reachout_timelock', $result['code']);
        $this->assertFalse($result['ambiguous']);
        $this->assertSame('reachout_timelock', $this->number->fresh()->pausa_motivo);
    }

    public function test_a_named_refusal_is_definite_and_an_unexplained_server_error_is_not(): void
    {
        $read = fn (string $error) => WuzapiException::fromResponse(new Response(
            new PsrResponse(500, ['Content-Type' => 'application/json'], json_encode(['error' => $error]))));

        $this->assertTrue($read('error sending message: context deadline exceeded')->isAmbiguous());
        $this->assertSame('message_capped', $read('error sending message: server returned error 475')->errorCode);
        $this->assertSame('server_rejected', $read('error sending message: server returned error 420')->errorCode);
        $this->assertFalse($read('error sending message: server returned error 420')->isAmbiguous());
    }

    public function test_the_cadence_stops_after_a_message_that_never_arrived_but_not_without_receipts(): void
    {
        $lead = $this->lead($this->company);
        $draft = $this->draftFor($lead);
        app(OutreachService::class)->approve($draft);
        $this->travelTo($draft->fresh()->scheduled_for->addSecond());
        app(OutreachService::class)->send($draft->fresh());
        $enrollment = SequenceEnrollment::where('lead_id', $lead->id)->firstOrFail();
        $this->travelTo($enrollment->next_send_at->addMinute());

        // Nothing else on the number was confirmed: the receipts may simply not be coming in.
        $this->assertNotNull(app(FollowUpCadence::class)->due($enrollment->fresh(), 1));

        OutreachDraft::where('lead_id', $lead->id)->where('etapa', 1)->delete();
        $this->message($this->lead($this->company), ['status' => 'delivered']);

        $this->assertNull(app(FollowUpCadence::class)->due($enrollment->fresh(), 1));
        $this->assertSame('stopped', $enrollment->fresh()->status);
    }

    public function test_a_number_whose_first_messages_are_not_delivered_is_paused(): void
    {
        config(['prospecting.delivery_brake' => ['min_sends' => 3, 'min_rate' => 0.5]]);
        foreach (range(1, 3) as $i) {
            $lead = $this->lead($this->company);
            $draft = $this->draftFor($lead, ['status' => 'sent']);
            $this->message($lead, ['status' => 'sent', 'outreach_draft_id' => $draft->id]);
            OutreachAttempt::create(['empresa_id' => $this->company->id, 'lead_id' => $lead->id,
                'outreach_draft_id' => $draft->id, 'canal' => 'api', 'whatsapp_channel_id' => $this->number->id,
                'mensagem' => 'Oi', 'etapa' => 0]);
        }
        $health = app(ChannelHealthService::class);
        $this->travel(7)->hours();

        $health->checkDeliveryRate($this->number->fresh());
        $this->assertNull($this->number->fresh()->pausa_motivo); // no receipt at all: the webhook may be down

        $this->message($this->lead($this->company), ['status' => 'read']);
        $health->checkDeliveryRate($this->number->fresh());
        $this->assertSame('low_delivery', $this->number->fresh()->pausa_motivo);
    }

    public function test_a_new_number_warms_up_below_its_daily_limit(): void
    {
        config(['prospecting.warmup' => [2, 3]]);
        $this->number->update(['limite_diario_prospeccao' => 30]);
        $scheduler = app(OutreachScheduler::class);
        $days = [];
        foreach (range(1, 6) as $i) {
            $slot = $scheduler->nextSlot($this->number);
            $this->draftFor($this->lead($this->company), ['status' => 'approved', 'whatsapp_channel_id' => $this->number->id, 'scheduled_for' => $slot]);
            $days[] = $slot->setTimezone('America/Sao_Paulo')->format('m-d');
        }

        // Two on the first day, three on the second; 1 January is skipped.
        $this->assertSame(['12-29', '12-29', '12-30', '12-30', '12-30', '12-31'], $days);
    }

    public function test_cold_sends_skip_brazilian_holidays(): void
    {
        $this->assertTrue(OutreachScheduler::isHoliday(CarbonImmutable::parse('2026-04-03'))); // Good Friday
        $this->assertFalse(OutreachScheduler::isHoliday(CarbonImmutable::parse('2026-04-02')));
        $this->assertFalse(OutreachScheduler::isHoliday(CarbonImmutable::parse('2027-01-01'), 'AR'));

        $this->travelTo(CarbonImmutable::parse('2026-12-31 19:00', 'America/Sao_Paulo')->utc());

        $slot = app(OutreachScheduler::class)->nextSlot($this->number)->setTimezone('America/Sao_Paulo');
        $this->assertSame('2027-01-02', $slot->toDateString());
    }

    public function test_the_bot_shows_typing_before_a_reply(): void
    {
        Sleep::fake();
        config(['services.bot.typing_max_seconds' => 12]);
        $this->company->update(['bot_ativo' => true]);
        $message = $this->message($this->lead($this->company), [
            'ai_generated' => true, 'automation_purpose' => 'reply', 'automation_reply_state' => DeliverAutomatedReplyJob::QUEUED,
            'message' => str_repeat('a', 100),
        ]);

        (new DeliverAutomatedReplyJob($message->id))->handle(app(WhatsAppService::class), app(TenantContext::class));

        Sleep::assertSequence([Sleep::for(4)->seconds()]);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/chat/presence'));
        $this->assertSame('sent', $message->fresh()->status);
    }

    private function draftFor(Lead $lead, array $attributes = []): OutreachDraft
    {
        return OutreachDraft::create($attributes + [
            'empresa_id'  => $lead->empresa_id,
            'lead_id'     => $lead->id,
            'status'      => 'draft',
            'texto_final' => 'Oi! Como vocês organizam os horários hoje?',
        ]);
    }

    private function message(Lead $lead, array $attributes = []): Message
    {
        $conversation = Conversation::firstOrCreate(
            ['empresa_id' => $lead->empresa_id, 'telefone' => $lead->telefone],
            ['lead_id' => $lead->id, 'status' => 'active', 'whatsapp_channel_id' => $this->number->id],
        );

        return $conversation->messages()->create($attributes + [
            'sender' => 'user', 'message' => 'Oi', 'type' => 'text', 'status' => 'sending',
        ]);
    }
}
