<?php

namespace Tests\Feature;

use App\Jobs\AutoRespondJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Meeting;
use App\Models\Message;
use App\Notifications\ProspectNeedsYou;
use App\Services\Agenda\AvailabilityService;
use App\Services\Agenda\IcsCalendar;
use App\Services\Agenda\MeetingReminder;
use App\Services\Agenda\MeetingService;
use App\Services\AIService;
use App\Services\InboundMessageService;
use App\Services\Prospecting\OutreachService;
use App\Services\Prospecting\ReplyPlaybook;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class MeetingTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 10:00 in São Paulo.
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'America/Sao_Paulo')->utc());
        Notification::fake();
        Queue::fake();
        $this->fakeWuzapi();
        $this->empresa = $this->empresa(['agenda_ativa' => true, 'bot_ativo' => true]);
    }

    public function test_free_slots_follow_days_hours_notice_and_bookings(): void
    {
        $this->empresa->update(['agenda_dias' => [3, 4], 'agenda_inicio' => '09:00', 'agenda_fim' => '15:00', 'agenda_duracao' => 60, 'agenda_antecedencia_horas' => 3, 'agenda_horizonte_dias' => 1]);

        $this->assertSame(['2026-12-02 13:00', '2026-12-02 14:00', '2026-12-03 09:00', '2026-12-03 10:00', '2026-12-03 11:00', '2026-12-03 12:00', '2026-12-03 13:00', '2026-12-03 14:00'], $this->slots());

        $this->meetings()->book($this->prospect(), '2026-12-03 10:00');

        $this->assertNotContains('2026-12-03 10:00', $this->slots());
    }

    public function test_booking_moves_the_lead_tells_the_owner_and_attaches_the_invite(): void
    {
        $lead = $this->prospect();

        $meeting = $this->meetings()->book($lead, '2026-12-03 15:00');

        $this->assertSame('2026-12-03 18:00', $meeting->starts_at->utc()->format('Y-m-d H:i'));
        $this->assertSame('reuniao', $lead->fresh()->status);
        $this->assertSame('quinta, 03/12 às 15:00', $lead->fresh()->reuniao_quando);
        Notification::assertSentTo($this->empresa->user, ProspectNeedsYou::class, function (ProspectNeedsYou $n) {
            $mail = $n->toMail($this->empresa->user);

            return $n->motivo === ProspectNeedsYou::SCHEDULED
                && str_contains($mail->rawAttachments[0]['data'] ?? '', 'DTSTART:20261203T180000Z');
        });
    }

    public function test_a_taken_or_made_up_time_is_not_booked(): void
    {
        $this->meetings()->book($this->prospect(), '2026-12-03 15:00');
        $other = $this->prospect();

        $this->assertNull($this->meetings()->book($other, '2026-12-03 15:00'));
        $this->assertNull($this->meetings()->book($other, '2026-12-05 15:00')); // Saturday
        $this->assertNull($this->meetings()->book($other, 'quinta à tarde'));
        $this->assertSame('respondeu', $other->fresh()->status);
        $this->assertSame(1, Meeting::count());
    }

    public function test_rebooking_moves_the_meeting_and_repeating_it_changes_nothing(): void
    {
        $lead = $this->prospect();
        $first = $this->meetings()->book($lead, '2026-12-03 15:00');

        $this->assertSame($first->id, $this->meetings()->book($lead->fresh(), '2026-12-03 15:00')->id);
        $second = $this->meetings()->book($lead->fresh(), '2026-12-04 10:00');

        $this->assertSame(Meeting::CANCELLED, $first->fresh()->status);
        $this->assertSame(Meeting::SCHEDULED, $second->status);
        // The old time is free again.
        $this->assertContains('2026-12-03 15:00', $this->slots());
    }

    public function test_cancelling_opting_out_and_discarding_free_the_time(): void
    {
        $lead = $this->prospect();
        $meeting = $this->meetings()->book($lead, '2026-12-03 15:00');

        $this->meetings()->cancel($meeting);
        $this->assertSame('respondeu', $lead->fresh()->status);
        $this->assertNull($lead->fresh()->reuniao_quando);

        $discarded = $this->prospect();
        $this->meetings()->book($discarded, '2026-12-03 15:00');
        app(OutreachService::class)->setStatus($discarded, 'descartado');
        $this->assertSame('descartado', $discarded->fresh()->status);

        $this->assertSame(0, Meeting::scheduled()->count());
        $this->assertContains('2026-12-03 15:00', $this->slots());
    }

    public function test_no_interest_keeps_the_booked_meeting_and_its_conversation(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $lead = $this->prospect();
        $meeting = $this->meetings()->book($lead, '2026-12-03 15:00');
        $conversation = $this->conversation($lead);
        app(\App\Services\Prospecting\ContactPermissionService::class)->grant($this->empresa, $lead->telefone_e164, 'written_request',
            'Pediu por escrito para receber contato.', purposes: ['prospecting', 'marketing']);

        app(InboundMessageService::class)->process($this->inbound($conversation, 'Não tenho interesse'));

        $this->assertSame(Meeting::SCHEDULED, $meeting->fresh()->status);
        $this->assertNull($lead->fresh()->opted_out_at);
        $this->assertNotSame('blocked', $conversation->fresh()->status);
        $this->assertFalse(app(\App\Services\Prospecting\ContactPermissionService::class)->allows($this->empresa->id, $lead->telefone_e164));
        $this->assertStringContainsString('continua marcada', $conversation->messages()->where('sender', 'user')->latest('id')->value('message'));
        \Illuminate\Support\Facades\Notification::assertNotSentTo($this->empresa->user, \App\Notifications\ProspectNeedsYou::class,
            fn ($n) => $n->motivo === \App\Notifications\ProspectNeedsYou::OPT_OUT_MEETING);
    }

    public function test_stop_all_blocks_keeps_the_meeting_and_tells_the_owner(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $lead = $this->prospect();
        $meeting = $this->meetings()->book($lead, '2026-12-03 15:00');
        $conversation = $this->conversation($lead);

        app(InboundMessageService::class)->process($this->inbound($conversation, 'SAIR'));

        $this->assertSame(Meeting::SCHEDULED, $meeting->fresh()->status);
        $this->assertNotNull($lead->fresh()->opted_out_at);
        $this->assertSame('blocked', $conversation->fresh()->status);
        \Illuminate\Support\Facades\Notification::assertSentTo($this->empresa->user, \App\Notifications\ProspectNeedsYou::class,
            fn ($n) => $n->motivo === \App\Notifications\ProspectNeedsYou::OPT_OUT_MEETING && $n->meetingId === $meeting->id);
    }

    public function test_the_prompt_offers_free_times_only_with_the_agenda_on(): void
    {
        $conversation = $this->conversation($this->prospect());

        $playbook = ReplyPlaybook::for($conversation);
        $this->assertStringContainsString('2026-12-03 (quinta, 03/12): 09:00 a 17:30', $playbook['system']);

        $this->empresa->update(['agenda_ativa' => false]);
        $playbook = ReplyPlaybook::for($conversation->fresh());
        $this->assertStringNotContainsString('HORARIOS_LIVRES:', explode('CONTEXTO DE PROSPECÇÃO', $playbook['system'])[1]);
        $this->assertSame([], $playbook['slots']);
    }

    public function test_a_reply_may_quote_free_times_but_no_other_number(): void
    {
        $times = [CarbonImmutable::parse('2026-12-03 15:00'), CarbonImmutable::parse('2026-12-04 09:30')];

        $this->assertDoesNotMatchRegularExpression('/\d/', AvailabilityService::withoutTimes('Quinta, 03/12 às 15h ou dia 4 às 9h30?', $times));
        $this->assertDoesNotMatchRegularExpression('/\d/', AvailabilityService::withoutTimes('¿El 3/12 a las 15 o 09:30?', $times));
        $this->assertStringContainsString('16h', AvailabilityService::withoutTimes('Pode ser às 16h?', $times));
        $this->assertStringContainsString('30%', AvailabilityService::withoutTimes('Aumenta 30% os clientes, quinta às 15h?', $times));
        $this->assertStringContainsString('15%', AvailabilityService::withoutTimes('Sobe as 15% vendas?', $times));
    }

    public function test_the_bot_books_the_accepted_time(): void
    {
        $lead = $this->prospect();
        $conversation = $this->conversation($lead);
        $this->aiReplies('Combinado, quinta 03/12 às 15h!', '2026-12-03 15:00');

        $this->respond($conversation, 'pode ser quinta às 15h');

        $this->assertSame('reuniao', $lead->fresh()->status);
        $this->assertSame(1, Meeting::scheduled()->where('conversation_id', $conversation->id)->count());
        $this->assertSame('Combinado, quinta 03/12 às 15h!', $conversation->messages()->where('sender', 'user')->value('message'));
    }

    public function test_the_bot_never_confirms_a_time_it_could_not_book(): void
    {
        $this->meetings()->book($this->prospect(), '2026-12-03 15:00');
        $lead = $this->prospect();
        $conversation = $this->conversation($lead);
        $this->aiReplies('Combinado, quinta às 15h!', '2026-12-03 15:00');

        $this->respond($conversation, 'quinta às 15h');

        // The closest free times are offered instead.
        $this->assertSame(__('sellers.time_taken', ['horarios' => 'quinta, 03/12 às 14:00; quinta, 03/12 às 14:30; quinta, 03/12 às 15:30'], 'pt_BR'), $conversation->messages()->where('sender', 'user')->value('message'));
        $this->assertSame('respondeu', $lead->fresh()->status);
        $this->assertSame(1, Meeting::count());
    }

    public function test_a_booked_time_is_confirmed_even_when_the_ai_text_was_rejected(): void
    {
        $conversation = $this->conversation($this->prospect());
        $this->aiReplies('', '2026-12-03 15:00');

        $this->respond($conversation, 'quinta às 15h');

        $this->assertSame('Combinado: quinta, 03/12 às 15:00. Até lá!', $conversation->messages()->where('sender', 'user')->value('message'));
        $this->assertSame(1, Meeting::scheduled()->count());
    }

    public function test_the_companys_number_gets_the_agenda_with_a_condition_and_none_after_a_referral(): void
    {
        $lead = $this->prospect();
        $lead->update(['estrategia' => 'pedir_indicacao']);
        $conversation = $this->conversation($lead);

        $playbook = ReplyPlaybook::for($conversation->fresh());
        $this->assertTrue($playbook['agenda']);
        $this->assertStringContainsString('se a própria pessoa disser que é dona', $playbook['system']);

        // The owner's number was passed on: this conversation is only the company's.
        $lead->update(['telefone' => '+5547988887777']);
        $playbook = ReplyPlaybook::for($conversation->fresh());
        $this->assertFalse($playbook['agenda']);
        $this->assertSame([], $playbook['slots']);
    }

    public function test_agreed_without_a_bookable_time_is_not_confirmed_to_the_contact(): void
    {
        $lead = $this->prospect();
        $conversation = $this->conversation($lead);
        $this->aiReplies('Combinado, quinta às 15h!', null, etapa: 'agendada');

        $this->respond($conversation, 'quinta às 15h');

        $this->assertSame(0, Meeting::count());
        $this->assertSame(__('messages.meeting_time_unavailable', [], 'pt_BR'), $conversation->messages()->where('sender', 'user')->value('message'));
        Notification::assertSentTo($this->empresa->user, ProspectNeedsYou::class);
    }

    public function test_the_meeting_length_may_be_quoted(): void
    {
        $this->empresa->update(['agenda_duracao' => 45]);
        $playbook = ReplyPlaybook::for($this->conversation($this->prospect())->fresh());

        $this->assertStringContainsString('45 minutos', $playbook['sources']);
    }

    public function test_moving_a_meeting_tells_the_owner_the_old_time(): void
    {
        $lead = $this->prospect();
        $this->meetings()->book($lead, '2026-12-03 15:00');
        $this->meetings()->book($lead->fresh(), '2026-12-04 10:00');
        app()->setLocale('pt_BR');

        Notification::assertSentTo($this->empresa->user, ProspectNeedsYou::class, fn (ProspectNeedsYou $n) => $n->antes === 'quinta, 03/12 às 15:00'
            && str_contains(implode(' ', $n->toMail($this->empresa->user)->outroLines), '03/12 às 15:00'));
    }

    public function test_the_bot_cancels_when_the_contact_calls_it_off(): void
    {
        $lead = $this->prospect();
        $conversation = $this->conversation($lead);
        $this->meetings()->book($lead, '2026-12-03 15:00', $conversation);
        $this->aiReplies('Sem problema, quando quiser é só chamar.', null, cancelled: true);

        $this->respond($conversation, 'vou ter que desmarcar');

        $this->assertSame(0, Meeting::scheduled()->count());
        Notification::assertSentTo($this->empresa->user, ProspectNeedsYou::class, fn ($n) => $n->motivo === ProspectNeedsYou::CANCELLED);
    }

    public function test_a_burst_gets_one_answer_and_a_chatty_conversation_is_handed_over(): void
    {
        $conversation = $this->conversation($this->prospect());
        $first = $this->inbound($conversation, 'oi');
        $this->inbound($conversation, 'tudo bem?');
        $ai = Mockery::mock(AIService::class);
        $ai->shouldNotReceive('conduzirProspeccao');
        $this->app->instance(AIService::class, $ai);

        app()->call([new AutoRespondJob($conversation, 'oi', $first->id), 'handle']);

        for ($i = 0; $i < AutoRespondJob::DAILY_LIMIT; $i++) {
            $conversation->messages()->create(['sender' => 'user', 'message' => 'x', 'type' => 'text', 'status' => 'sent', 'ai_generated' => true]);
        }
        $last = $this->inbound($conversation, 'e aí');
        app()->call([new AutoRespondJob($conversation, 'e aí', $last->id), 'handle']);

        Notification::assertSentTo($this->empresa->user, ProspectNeedsYou::class, fn ($n) => $n->motivo === ProspectNeedsYou::HUMAN);
    }

    public function test_a_time_the_owner_called_off_is_not_booked_again_by_the_bot(): void
    {
        $lead = $this->prospect();
        $conversation = $this->conversation($lead);
        $this->meetings()->cancel($this->meetings()->book($lead, '2026-12-03 15:00', $conversation), notify: false);

        $this->assertNull($this->meetings()->book($lead->fresh(), '2026-12-03 15:00', $conversation));
        $this->assertStringContainsString('A empresa desmarcou a reunião de quinta, 03/12 às 15:00', ReplyPlaybook::for($conversation->fresh())['system']);
        $this->assertNotNull($this->meetings()->book($lead->fresh(), '2026-12-03 16:00', $conversation));
    }

    public function test_the_whole_horizon_is_offered_and_none_to_a_lead_past_the_meeting_stage(): void
    {
        $lead = $this->prospect();
        $conversation = $this->conversation($lead);

        $this->assertStringContainsString('2026-12-15 (terça, 15/12)', ReplyPlaybook::for($conversation)['system']);

        $lead->update(['status' => 'proposta']);
        $this->assertFalse(ReplyPlaybook::for($conversation->fresh())['agenda']);
    }

    public function test_a_cancellation_is_ignored_where_there_is_no_agenda(): void
    {
        $lead = $this->prospect();
        $conversation = $this->conversation($lead);
        $this->meetings()->book($lead, '2026-12-03 15:00', $conversation);
        $lead->update(['telefone' => '+5547988887777']); // this conversation is now only the company's
        $this->aiReplies('Ok!', null, cancelled: true);

        $this->respond($conversation, 'desmarca');

        $this->assertSame(1, Meeting::scheduled()->count());
    }

    public function test_one_reminder_in_the_day_before(): void
    {
        $this->channel($this->empresa);
        $lead = $this->prospect();
        $this->meetings()->book($lead, '2026-12-03 09:00', $this->conversation($lead));

        // Just booked: no reminder yet.
        $this->assertSame(0, app(MeetingReminder::class)->sendDue());

        $this->travel(3)->hours();
        $this->assertSame(1, app(MeetingReminder::class)->sendDue());
        $this->assertSame(0, app(MeetingReminder::class)->sendDue());
        Queue::assertPushed(SendWhatsAppMessageJob::class, 1);
        $this->assertStringContainsString('quinta, 03/12 às 09:00', Message::latest('id')->value('message'));
    }

    public function test_calendar_feed_needs_the_secret_and_escapes_third_party_names(): void
    {
        $this->empresa->update(['agenda_token' => str_repeat('a', 40)]);
        $this->meetings()->book($this->prospect(['nome' => "Salão; Bela,\r\nATTENDEE:mailto:x@y.com " . str_repeat('ç', 60)]), '2026-12-03 15:00');

        $this->get('/agenda/' . str_repeat('b', 40) . '.ics')->assertNotFound();
        $ics = $this->get('/agenda/' . str_repeat('a', 40) . '.ics')->assertOk()->getContent();

        $this->assertStringContainsString('BEGIN:VEVENT', $ics);
        $unfolded = str_replace("\r\n ", '', $ics);
        $this->assertStringContainsString('SUMMARY:Reunião com Salão\; Bela\,\nATTENDEE:mailto:x@y.com', $unfolded);
        $this->assertDoesNotMatchRegularExpression('/^ATTENDEE/m', $unfolded);
        foreach (explode("\r\n", $ics) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
            $this->assertTrue(mb_check_encoding($line, 'UTF-8'));
        }
    }

    public function test_the_message_that_hands_over_is_sent_and_then_the_bot_goes_quiet(): void
    {
        $conversation = $this->conversation($this->prospect());
        $this->aiReplies('Sou o atendimento automático. Alguém da empresa assume.', null, etapa: 'humano');

        $this->respond($conversation, 'vc é um robô?');
        $this->respond($conversation, 'alô?'); // the mock allows one AI call only

        $this->assertSame(['Sou o atendimento automático. Alguém da empresa assume.'], $conversation->messages()->where('sender', 'user')->pluck('message')->all());
        $this->assertSame('awaiting_human', $conversation->fresh()->automation_mode);
    }

    public function test_nothing_is_sent_when_a_person_takes_over_while_the_ai_is_writing(): void
    {
        $conversation = $this->conversation($this->prospect());
        $ai = Mockery::mock(AIService::class);
        $ai->shouldReceive('conduzirProspeccao')->once()->andReturnUsing(function () use ($conversation) {
            $conversation->fresh()->takeOver();

            return ['mensagem' => 'Alguém da empresa te responde.', 'etapa' => 'humano', 'reuniao_quando' => null, 'reuniao_inicio' => null, 'reuniao_cancelada' => false];
        });
        $this->app->instance(AIService::class, $ai);

        $this->respond($conversation, 'quero falar com uma pessoa');

        $this->assertSame(0, $conversation->messages()->where('sender', 'user')->count());
        $this->assertSame('human', $conversation->fresh()->automation_mode);
    }

    private function prospect(array $attributes = []): Lead
    {
        $lead = $this->lead($this->empresa, $attributes);
        $this->approached($lead);

        return $lead->fresh();
    }

    private function conversation(Lead $lead): Conversation
    {
        return Conversation::create([
            'empresa_id'          => $lead->empresa_id,
            'lead_id'             => $lead->id,
            'telefone'            => $lead->telefone_e164,
            'status'              => 'active',
            'whatsapp_channel_id' => $this->empresa->defaultChannel()?->id ?? $this->channel($this->empresa)->id,
            'last_inbound_at'     => now(),
        ]);
    }

    private function inbound(Conversation $conversation, string $text): Message
    {
        return $conversation->messages()->create(['sender' => 'lead', 'message' => $text, 'type' => 'text', 'status' => 'delivered']);
    }

    private function respond(Conversation $conversation, string $text): void
    {
        $message = $this->inbound($conversation, $text);

        app()->call([new AutoRespondJob($conversation->fresh(), $text, $message->id), 'handle']);
    }

    private function aiReplies(string $mensagem, ?string $inicio, bool $cancelled = false, ?string $etapa = null): void
    {
        $ai = Mockery::mock(AIService::class);
        $ai->shouldReceive('conduzirProspeccao')->once()->andReturn([
            'mensagem'          => $mensagem,
            'etapa'             => $etapa ?? ($inicio ? 'agendada' : 'diagnostico'),
            'reuniao_quando'    => $inicio || $etapa === 'agendada' ? 'quinta às 15h' : null,
            'reuniao_inicio'    => $inicio,
            'reuniao_cancelada' => $cancelled,
        ]);
        $this->app->instance(AIService::class, $ai);
    }

    /** @return list<string> */
    private function slots(): array
    {
        return array_map(fn ($slot) => $slot->format('Y-m-d H:i'), app(AvailabilityService::class)->freeSlots($this->empresa->fresh()));
    }

    private function meetings(): MeetingService
    {
        return app(MeetingService::class);
    }
}
