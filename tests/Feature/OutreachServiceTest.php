<?php

namespace Tests\Feature;

use App\Jobs\GenerateOutreachDraftJob;
use App\Jobs\SendOutreachDraftJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Message;
use App\Models\OutreachAttempt;
use App\Models\OutreachDraft;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Models\WhatsAppTemplate;
use App\Services\AIService;
use App\Services\Prospecting\OutreachException;
use App\Services\Prospecting\OutreachService;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class OutreachServiceTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->empresa = $this->empresa();
    }

    public function test_unreachable_leads_are_refused_before_queuing_anything(): void
    {
        $this->ai(never: true);

        $this->assertRefused('no_phone', fn () => $this->outreach()->request($this->lead('')));
        $this->assertRefused('invalid_phone', fn () => $this->outreach()->request($this->lead('9280-1006')));
        $this->assertRefused('opted_out', fn () => $this->outreach()->request($this->lead('+55 47 99280-1006', optedOut: true)));
        $this->assertDatabaseCount('outreach_drafts', 0);
        Queue::assertNothingPushed();
    }

    public function test_contact_who_opted_out_before_becoming_a_lead_is_refused(): void
    {
        Conversation::create(['empresa_id' => $this->empresa->id, 'telefone' => '554792801006', 'status' => 'blocked']);

        $this->assertRefused('opted_out', fn () => $this->outreach()->request($this->lead('(47) 99280-1006')));
    }

    public function test_request_queues_the_writing_without_needing_a_channel(): void
    {
        $draft = $this->outreach()->request($this->lead('+55 47 99280-1006'));

        $this->assertSame('generating', $draft->status);
        $this->assertNull($draft->whatsapp_channel_id);
        Queue::assertPushed(GenerateOutreachDraftJob::class, fn ($job) => $job->draftId === $draft->id);
    }

    public function test_request_refuses_a_channel_of_another_empresa(): void
    {
        $other = $this->channel($this->empresa());

        $this->assertRefused('no_channel', fn () => $this->outreach()->request($this->lead('+55 47 99280-1006'), $other));
    }

    public function test_a_lead_in_the_queue_keeps_its_draft(): void
    {
        $lead = $this->lead('+55 47 99280-1006');

        $first = $this->outreach()->request($lead);
        $second = $this->outreach()->request($lead);

        $this->assertSame($first->id, $second->id);
        Queue::assertPushed(GenerateOutreachDraftJob::class, 1);
    }

    public function test_prepare_writes_the_message_for_review(): void
    {
        $this->ai('Oi! Vocês ainda marcam horário só pelo WhatsApp?');
        $draft = $this->outreach()->request($this->lead('+55 47 99280-1006'));

        (new GenerateOutreachDraftJob($draft->id))->handle($this->outreach());

        $draft->refresh();
        $this->assertSame('draft', $draft->status);
        $this->assertSame('Oi! Vocês ainda marcam horário só pelo WhatsApp?', $draft->texto_final);
        $this->assertCount(3, $draft->variantes);
        // No hook from the scoring: the observation angle is not suggested first.
        $this->assertSame('dor_do_segmento', $draft->variante_escolhida);
        $this->assertSame('Perde clientes que não conseguem marcar horário', $draft->dor_hipotese);
        Queue::assertNotPushed(SendOutreachDraftJob::class);
    }

    public function test_failed_generation_marks_the_draft_failed(): void
    {
        $this->ai('');
        $draft = $this->outreach()->request($this->lead('+55 47 99280-1006'));

        (new GenerateOutreachDraftJob($draft->id))->handle($this->outreach());

        $this->assertSame('failed', $draft->fresh()->status);
        $this->assertSame('generation_failed', $draft->fresh()->erro);
    }

    public function test_one_number_gets_one_first_message_even_with_two_leads(): void
    {
        $this->outreach()->request($this->lead('+55 47 99280-1006'));

        $this->assertRefused('duplicate_phone', fn () => $this->outreach()->request($this->lead('47 99280 1006')));
        $this->assertDatabaseCount('outreach_drafts', 1);
    }

    public function test_a_send_that_gives_up_returns_the_draft_to_the_queue(): void
    {
        $this->channel($this->empresa);
        $lead = $this->lead('+55 47 99280-1006');
        $draft = $this->draft($lead);

        $this->outreach()->send($this->outreach()->approve($draft));
        (new SendWhatsAppMessageJob(Message::latest('id')->firstOrFail(), $draft->id))->failed(null);

        $this->assertSame(['failed', 'send_failed', null], [$draft->fresh()->status, $draft->fresh()->erro, $draft->fresh()->sent_at]);
        $this->assertSame('novo', $lead->fresh()->status);
        $this->assertDatabaseCount('outreach_attempts', 0);
        $this->assertDatabaseMissing('sequence_enrollments', ['lead_id' => $lead->id, 'status' => 'active']);

        $this->outreach()->retry($draft->fresh());
        $this->assertSame('draft', $draft->fresh()->status);
    }

    public function test_a_linked_number_sends_free_text_without_a_24h_session(): void
    {
        $channel = $this->channel($this->empresa, accountId: 'acc_vendas');
        $draft = $this->draft($this->lead('+55 47 99280-1006'), "Vocês ainda marcam\nhorário pelo WhatsApp?");

        $this->assertSame(['mode' => 'free'], $this->outreach()->deliveryPlan($draft));

        $this->outreach()->approve($draft);
        $this->assertSame('approved', $draft->fresh()->status);
        Queue::assertPushed(SendOutreachDraftJob::class);

        $message = $this->outreach()->send($draft->fresh());

        $this->assertNull($message->content_sid);
        $this->deliver($message, fn (Request $request) => $request->hasHeader('Token', 'token-acc_vendas')
            && $request['Phone'] === '5547992801006'
            && $request['Body'] === "Vocês ainda marcam\nhorário pelo WhatsApp?");

        // The A/B by channel and the channel's health read these.
        $attempt = OutreachAttempt::sole();
        $this->assertSame([$channel->id, null], [$attempt->whatsapp_channel_id, $attempt->whatsapp_template_id]);
    }

    public function test_approved_templates_are_not_used_on_a_linked_number(): void
    {
        $this->channel($this->empresa);
        $this->template(['1' => 'lead_nome', '2' => null]);
        $draft = $this->draft($this->lead('+55 47 99280-1006'));

        $this->outreach()->approve($draft);
        $this->assertNull($this->outreach()->send($draft->fresh())->content_sid);
    }

    public function test_a_legacy_twilio_number_is_not_used_for_prospecting(): void
    {
        $legacy = WhatsAppChannel::create(['empresa_id' => $this->empresa->id, 'provider' => 'twilio', 'nome' => 'Antigo', 'numero' => '+5547900000009', 'is_default' => true, 'ativo' => true]);
        Conversation::create([
            'empresa_id' => $this->empresa->id, 'telefone' => '+5547992801006', 'status' => 'active', 'whatsapp_channel_id' => $legacy->id,
        ]);
        $draft = $this->draft($this->lead('+55 47 99280-1006'), 'Oi!', $legacy);

        $this->assertRefused('no_channel', fn () => $this->outreach()->approve($draft));

        $linked = $this->channel($this->empresa);
        $this->assertSame($linked->id, $this->outreach()->approve($draft->fresh())->whatsapp_channel_id);
    }

    public function test_open_session_goes_out_as_free_text(): void
    {
        $this->channel($this->empresa);
        $lead = $this->lead('+55 47 99280-1006');
        Conversation::create([
            'empresa_id' => $this->empresa->id, 'telefone' => '+5547992801006', 'status' => 'active', 'last_inbound_at' => now()->subHours(3),
        ]);
        $draft = $this->draft($lead);

        $this->outreach()->approve($draft, 'Oi! Posso te mandar um vídeo de 1 minuto?');
        $message = $this->outreach()->send($draft->fresh());

        $this->assertNull($message->content_sid);
        $this->deliver($message, fn (Request $request) => $request['Body'] === 'Oi! Posso te mandar um vídeo de 1 minuto?');
    }

    public function test_automatic_outreach_waits_before_first_send_and_between_contacts(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-02 10:00', 'America/Sao_Paulo')->utc());
        $channel = $this->channel($this->empresa);
        $previous = now();
        foreach (['+5547992801001', '+5547992801002'] as $phone) {
            $draft = $this->outreach()->approve($this->draft($this->lead($phone), channel: $channel));
            $seconds = $previous->diffInSeconds($draft->scheduled_for, false);
            $this->assertGreaterThanOrEqual(120, $seconds);
            $this->assertLessThanOrEqual(300, $seconds);
            $previous = $draft->scheduled_for;
        }
    }

    public function test_new_contacts_are_distributed_in_proportion_to_daily_capacity(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-02 10:00', 'America/Sao_Paulo'));
        $small = $this->channel($this->empresa);
        $large = $this->channel($this->empresa, '+5547900000002');
        $small->update(['limite_diario_prospeccao' => 1]);
        $large->update(['limite_diario_prospeccao' => 2]);

        $drafts = collect(range(1, 3))->map(fn ($n) =>
            $this->outreach()->request($this->lead('+554799280100'.$n))
        );

        $this->assertSame(1, $drafts->where('whatsapp_channel_id', $small->id)->count());
        $this->assertSame(2, $drafts->where('whatsapp_channel_id', $large->id)->count());
        foreach ($drafts as $draft) {
            $assigned = $draft->whatsapp_channel_id;
            $draft->update(['status' => 'draft', 'texto_final' => 'Oi!']);
            $approved = $this->outreach()->approve($draft);
            $this->assertSame($assigned, $approved->whatsapp_channel_id);
            $this->assertSame('2026-12-02', $approved->scheduled_for->toDateString());
        }
    }

    public function test_full_channels_do_not_delay_an_unassigned_contact_when_another_has_room(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-02 10:00', 'America/Sao_Paulo'));
        $full = $this->channel($this->empresa);
        $full->update(['limite_diario_prospeccao' => 1]);
        $first = $this->outreach()->approve($this->draft($this->lead('+5547992801001'), channel: $full));
        $available = $this->channel($this->empresa, '+5547900000002');

        $second = $this->outreach()->approve($this->draft($this->lead('+5547992801002')));
        $overflow = $this->outreach()->approve($this->draft($this->lead('+5547992801003'), channel: $full));

        $this->assertSame($available->id, $second->whatsapp_channel_id);
        $this->assertSame($first->scheduled_for->toDateString(), $second->scheduled_for->toDateString());
        $this->assertSame('2026-12-03', $overflow->scheduled_for->toDateString());
    }

    public function test_distribution_excludes_unavailable_and_foreign_channels(): void
    {
        $disconnected = $this->channel($this->empresa);
        $disconnected->update(['status' => 'disconnected']);
        $paused = $this->channel($this->empresa, '+5547900000002');
        $paused->update(['prospeccao_pausada_em' => now()]);
        $inactive = $this->channel($this->empresa, '+5547900000003');
        $inactive->update(['ativo' => false]);
        $this->channel($this->empresa());
        $usable = $this->channel($this->empresa, '+5547900000004');

        $draft = $this->outreach()->request($this->lead('+5547992801001'));
        $this->assertSame($usable->id, $draft->whatsapp_channel_id);
    }

    public function test_duplicate_approval_does_not_reserve_another_slot_or_job(): void
    {
        $this->channel($this->empresa);
        $draft = $this->draft($this->lead('+5547992801001'));
        $stale = $draft->fresh();
        $this->outreach()->approve($draft);

        $this->assertRefused('not_pending', fn () => $this->outreach()->approve($stale));
        Queue::assertPushed(SendOutreachDraftJob::class, 1);
    }

    public function test_overdue_jobs_reserve_capacity_again_instead_of_sending_over_the_daily_cap(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-02 10:00', 'America/Sao_Paulo'));
        $channel = $this->channel($this->empresa);
        $channel->update(['limite_diario_prospeccao' => 1]);
        $old = $this->outreach()->approve($this->draft($this->lead('+5547992801001'), channel: $channel));
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-03 10:00', 'America/Sao_Paulo'));
        $this->outreach()->approve($this->draft($this->lead('+5547992801002'), channel: $channel));

        (new SendOutreachDraftJob($old->id))->handle($this->outreach());

        $this->assertSame('approved', $old->fresh()->status);
        $this->assertSame('2026-12-04', $old->fresh()->scheduled_for->toDateString());
        $this->assertDatabaseCount('messages', 0);
        Queue::assertPushed(SendOutreachDraftJob::class, 3);
    }

    public function test_duplicate_job_cannot_send_a_future_reservation_early(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-02 10:00', 'America/Sao_Paulo'));
        $channel = $this->channel($this->empresa);
        $channel->update(['limite_diario_prospeccao' => 1]);
        $this->outreach()->approve($this->draft($this->lead('+5547992801001'), channel: $channel));
        $tomorrow = $this->outreach()->approve($this->draft($this->lead('+5547992801002'), channel: $channel));

        (new SendOutreachDraftJob($tomorrow->id))->handle($this->outreach());

        $this->assertSame('approved', $tomorrow->fresh()->status);
        $this->assertDatabaseCount('messages', 0);
        Queue::assertPushed(SendOutreachDraftJob::class, 2);
    }

    public function test_approval_needs_an_active_channel(): void
    {
        $this->channel($this->empresa)->update(['ativo' => false]);

        $this->assertRefused('no_channel', fn () => $this->outreach()->approve($this->draft($this->lead('+55 47 99280-1006'))));
    }

    public function test_send_reuses_the_contact_conversation_and_its_channel(): void
    {
        $original = $this->channel($this->empresa, '+5547900000001');
        $default = $this->channel($this->empresa, '+5547900000002');
        $conversation = Conversation::create([
            'empresa_id' => $this->empresa->id, 'telefone' => '554792801006', 'status' => 'active',
            'whatsapp_channel_id' => $original->id, 'last_inbound_at' => now()->subHour(),
        ]);
        $draft = $this->draft($this->lead('(47) 99280-1006'), 'Oi!', $default);

        $this->outreach()->approve($draft);
        $message = $this->outreach()->send($draft->fresh());

        $this->assertSame($conversation->id, $message->conversation_id);
        $this->assertSame($original->id, $conversation->fresh()->whatsapp_channel_id);
        $this->assertSame('Oi!', $conversation->fresh()->last_message);
        $this->assertSame('sent', $draft->fresh()->status);
        $this->assertSame('api', OutreachAttempt::sole()->canal);
        Queue::assertPushed(SendWhatsAppMessageJob::class);
    }

    public function test_lead_who_opts_out_after_approval_is_not_messaged(): void
    {
        $this->channel($this->empresa);
        $lead = $this->lead('+55 47 99280-1006');
        $draft = $this->outreach()->approve($this->draft($lead));

        $lead->update(['opted_out_at' => now()]);
        (new SendOutreachDraftJob($draft->id))->handle($this->outreach());

        $this->assertSame('failed', $draft->fresh()->status);
        $this->assertSame('opted_out', $draft->fresh()->erro);
        $this->assertDatabaseCount('messages', 0);
    }

    public function test_skipped_draft_is_not_sent(): void
    {
        $this->channel($this->empresa);
        $draft = $this->outreach()->approve($this->draft($this->lead('+55 47 99280-1006')));

        $this->outreach()->skip($draft);
        (new SendOutreachDraftJob($draft->id))->handle($this->outreach());

        $this->assertSame('skipped', $draft->fresh()->status);
        $this->assertDatabaseCount('messages', 0);
    }

    public function test_assisted_send_is_recorded_without_using_the_api(): void
    {
        $lead = $this->lead('+55 47 99280-1006');
        $draft = $this->draft($lead, channel: $this->channel($this->empresa));

        $attempt = $this->outreach()->markAssisted($draft, 'Oi, Carla! Tudo bem?');

        $this->assertSame('assisted', $attempt->canal);
        $this->assertNull($attempt->whatsapp_channel_id); // went out from the user's phone, not the channel
        $this->assertSame('Oi, Carla! Tudo bem?', $attempt->mensagem);
        $this->assertSame('sent', $draft->fresh()->status);
        $this->assertSame('abordado', $lead->fresh()->status);
        $this->assertDatabaseCount('messages', 0);
    }

    public function test_reply_credits_the_last_attempt(): void
    {
        $lead = $this->lead('+55 47 99280-1006');
        $this->outreach()->markAssisted($this->draft($lead), 'Oi!');

        $this->outreach()->registerReply($lead->fresh());

        $this->assertNotNull(OutreachAttempt::sole()->responded_at);
        $this->assertSame('respondeu', $lead->fresh()->status);
    }

    public function test_inbound_message_moves_the_lead_to_replied_but_not_backwards(): void
    {
        $approached = $this->lead('(47) 99280-1006');
        $approached->update(['status' => 'abordado']);
        $inMeeting = Lead::create(['empresa_id' => $this->empresa->id, 'nome' => 'Mesmo número', 'telefone' => '+55 47 99280-1006', 'status' => 'reuniao']);

        $this->outreach()->markReplied($this->empresa->id, '+5547992801006');

        $this->assertSame(['respondeu', 'reuniao'], [$approached->fresh()->status, $inMeeting->fresh()->status]);
    }

    public function test_lead_without_probable_whatsapp_is_not_sent_through_the_api(): void
    {
        $this->channel($this->empresa);
        $lead = $this->lead('(47) 3322-1100');
        $lead->update(['enrichment_status' => 'done', 'contact_confidence' => 0]);

        $draft = $this->draft($lead);
        $this->assertRefused('no_whatsapp', fn () => $this->outreach()->approve($draft));
        $this->assertSame('blocked', $this->outreach()->deliveryPlan($draft->fresh())['mode']);
        $this->assertSame('assisted', $this->outreach()->markAssisted($draft->fresh(), 'Oi!')->canal);
    }

    public function test_auto_send_schedules_the_message_once_written(): void
    {
        $this->ai('Oi! Vocês ainda marcam horário só pelo WhatsApp?');
        $this->empresa->update(['prospeccao_envio_automatico' => true]);
        $this->channel($this->empresa);
        $draft = $this->outreach()->request($this->lead('+55 47 99280-1006'));

        (new GenerateOutreachDraftJob($draft->id))->handle($this->outreach());

        $this->assertSame('approved', $draft->fresh()->status);
        Queue::assertPushed(SendOutreachDraftJob::class);
    }

    public function test_auto_send_uses_ai_profile_chosen_angle_instead_of_ab_round_robin(): void
    {
        $ai = Mockery::mock(AIService::class);
        $ai->shouldReceive('gerarAbordagem')->once()
            ->withArgs(fn ($e, $l, $idioma, $correcoes, $autoSelect) => $autoSelect === true && $correcoes === [])
            ->andReturn([
                'dor_hipotese' => 'Número de recepção sem decisor confirmado',
                'variantes'    => [[
                    'angulo'       => 'roteamento',
                    'mensagem'     => 'Oi! Com quem falo sobre a agenda do Studio Bella?',
                    'gancho_usado' => null,
                ]],
            ]);
        $this->app->instance(AIService::class, $ai);

        $this->empresa->update(['prospeccao_envio_automatico' => true]);
        $this->channel($this->empresa);
        $lead = $this->lead('+55 47 99280-1007');
        $lead->update(['estrategia' => 'pedir_indicacao', 'ai_insights' => ['gancho' => 'Nota 4,9']]);
        $draft = $this->outreach()->request($lead);

        (new GenerateOutreachDraftJob($draft->id))->handle($this->outreach());

        $draft->refresh();
        $this->assertSame('approved', $draft->status);
        $this->assertCount(1, $draft->variantes);
        $this->assertSame('roteamento', $draft->variante_escolhida);
        $this->assertSame('Oi! Com quem falo sobre a agenda do Studio Bella?', $draft->texto_final);
        Queue::assertPushed(SendOutreachDraftJob::class);
    }

    private function deliver(Message $message, callable $expectedRequest): void
    {
        $this->fakeWuzapi();

        (new SendWhatsAppMessageJob($message))->handle(app(WhatsAppService::class));

        Http::assertSent(fn (Request $request) => $request->url() === 'http://wuzapi.test/chat/send/text' && $expectedRequest($request));
        $this->assertSame(['sent', WhatsAppService::messageIdFor($message)], [$message->fresh()->status, $message->fresh()->provider_message_id]);
    }

    private function assertRefused(string $reason, callable $action): void
    {
        try {
            $action();
            $this->fail("Expected outreach to be refused with {$reason}");
        } catch (OutreachException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    private function outreach(): OutreachService
    {
        return app(OutreachService::class);
    }

    /** The AI writes $text in every angle ('' = the call failed). */
    private function ai(string $text = '', bool $never = false): void
    {
        $ai = Mockery::mock(AIService::class);
        $never
            ? $ai->shouldNotReceive('gerarAbordagem')
            : $ai->shouldReceive('gerarAbordagem')->andReturn($text === '' ? null : [
                'dor_hipotese' => 'Perde clientes que não conseguem marcar horário',
                'variantes'    => array_map(fn (string $angulo) => ['angulo' => $angulo, 'mensagem' => $text, 'gancho_usado' => null], AIService::ANGULOS),
            ]);
        $this->app->instance(AIService::class, $ai);
    }

    private function draft(Lead $lead, string $text = 'Oi! Vocês ainda marcam horário só pelo WhatsApp?', ?WhatsAppChannel $channel = null): OutreachDraft
    {
        return OutreachDraft::create([
            'empresa_id'          => $lead->empresa_id,
            'lead_id'             => $lead->id,
            'whatsapp_channel_id' => $channel?->id,
            'texto_final'         => $text,
            'status'              => 'draft',
        ]);
    }

    private function template(array $variaveis): WhatsAppTemplate
    {
        return WhatsAppTemplate::create([
            'empresa_id'    => $this->empresa->id,
            'nome'          => 'primeiro_contato',
            'content_sid'   => 'HX' . str_repeat('a', 32),
            'corpo_preview' => 'Olá {{1}}! {{2}}',
            'variaveis'     => $variaveis,
            'status'        => 'approved',
        ]);
    }

    private function lead(string $telefone, bool $optedOut = false): Lead
    {
        $lead = Lead::create([
            'empresa_id'   => $this->empresa->id,
            'nome'         => 'Studio Bella',
            'telefone'     => $telefone,
            'opted_out_at' => $optedOut ? now() : null,
        ]);
        if ($lead->telefone_e164) {
            app(\App\Services\Prospecting\ContactPermissionService::class)->grant(
                $this->empresa, $lead->telefone_e164, 'written_request', 'Autorização explícita de teste, destinatário fictício.');
        }

        return $lead;
    }

    private function channel(Empresa $empresa, string $numero = '+5547900000001', ?string $accountId = null): WhatsAppChannel
    {
        return WhatsAppChannel::create([
            'empresa_id' => $empresa->id, 'provider_account_id' => $accountId ??= 'acc_' . uniqid(), 'provider_token' => "token-{$accountId}", 'nome' => 'Vendas',
            'numero' => $numero, 'is_default' => true, 'ativo' => true,
        ]);
    }

    private function empresa(): Empresa
    {
        return Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil']);
    }
}
