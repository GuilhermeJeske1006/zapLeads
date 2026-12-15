<?php

namespace Tests\Feature;

use App\Jobs\AutoRespondJob;
use App\Jobs\GenerateOutreachDraftJob;
use App\Jobs\SendOutreachDraftJob;
use App\Livewire\Autopilot\AutopilotPanel;
use App\Models\AutomationIncident;
use App\Models\Conversation;
use App\Models\Meeting;
use App\Models\Message;
use App\Models\OutreachDraft;
use App\Models\Seller;
use App\Models\WhatsAppChannel;
use App\Notifications\OperationAlert;
use App\Notifications\OperationDigest;
use App\Services\Agenda\MeetingService;
use App\Services\Autopilot\AutopilotSupervisor;
use App\Services\Autopilot\OperationControl;
use App\Services\Autopilot\OwnerWhatsAppNotifier;
use App\Services\InboundMessageService;
use App\Services\Places\PlacesDatabase;
use App\Services\WhatsApp\ChannelLinker;
use App\Services\WhatsAppService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class HandsFreeAutonomyTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    public function test_full_auto_activation_enables_all_hands_free_switches_and_owner_calendar(): void
    {
        Queue::fake();
        config(['services.anthropic.key' => 'test', 'places.provider' => 'overture']);
        $this->mock(PlacesDatabase::class)->shouldReceive('exists')->andReturn(true);

        $empresa = $this->empresa(['whatsapp' => '+5547999990000']);
        $this->channel($empresa);

        app(OperationControl::class)->activate(
            $empresa,
            fullAuto: true,
            ownerCalendarUrl: 'https://calendar.example.com/owner.ics',
        );

        $empresa->refresh();
        $this->assertTrue($empresa->piloto_ativo);
        $this->assertTrue((bool) $empresa->bot_ativo);
        $this->assertTrue($empresa->agenda_ativa);
        $this->assertTrue($empresa->prospeccao_envio_automatico);
        $this->assertTrue($empresa->indicacao_envio_automatico);
        $this->assertSame(24, $empresa->piloto_retorno_bot_horas);
        $this->assertSame(4, $empresa->reuniao_auto_encerrar_horas);
        $this->assertTrue($empresa->notificar_dono_whatsapp);

        $seller = Seller::where('empresa_id', $empresa->id)->sole();
        $this->assertTrue($seller->ativo);
        $this->assertSame('https://calendar.example.com/owner.ics', $seller->calendar_url);
    }

    public function test_panel_activates_full_auto_and_saves_hands_free_settings(): void
    {
        Queue::fake();
        config(['services.anthropic.key' => 'test', 'places.provider' => 'overture']);
        $this->mock(PlacesDatabase::class)->shouldReceive('exists')->andReturn(true);

        $empresa = $this->empresa(['whatsapp' => '+5547999990000']);
        $this->channel($empresa);

        $this->actingAs($empresa->user);
        Livewire::test(AutopilotPanel::class, ['empresa' => $empresa])
            ->call('ativarModoAutonomoTotal')->assertHasNoErrors()
            ->set('retornoBotHoras', 12)
            ->set('autoEncerrarReuniaoHoras', 6)
            ->set('notificarDonoWhatsapp', true)
            ->set('notificarDonoTelefone', '+55 47 98888-7777')
            ->call('salvarSupervisao')->assertHasNoErrors();

        $empresa->refresh();
        $this->assertTrue($empresa->prospeccao_envio_automatico);
        $this->assertTrue($empresa->indicacao_envio_automatico);
        $this->assertSame(12, $empresa->piloto_retorno_bot_horas);
        $this->assertSame(6, $empresa->reuniao_auto_encerrar_horas);
        $this->assertTrue($empresa->notificar_dono_whatsapp);
        $this->assertSame('+55 47 98888-7777', $empresa->notificar_dono_telefone);
    }

    public function test_supervisor_auto_approves_stuck_drafts_and_retries_clean_failures_without_duplicating_inflight(): void
    {
        Queue::fake();
        Notification::fake();

        $empresa = $this->empresa(['piloto_ativo' => true, 'prospeccao_envio_automatico' => true]);
        $channel = $this->channel($empresa);

        $leadStuck = $this->lead($empresa, ['telefone' => '+5547991110001']);
        $stuckDraft = OutreachDraft::create([
            'empresa_id' => $empresa->id,
            'lead_id' => $leadStuck->id,
            'whatsapp_channel_id' => $channel->id,
            'status' => 'draft',
            'texto_final' => 'Olá, tudo bem?',
        ]);
        DB::table('outreach_drafts')->where('id', $stuckDraft->id)->update(['updated_at' => now()->subMinutes(10)]);

        $leadGenFail = $this->lead($empresa, ['telefone' => '+5547991110002']);
        $genFailDraft = OutreachDraft::create([
            'empresa_id' => $empresa->id,
            'lead_id' => $leadGenFail->id,
            'whatsapp_channel_id' => $channel->id,
            'status' => 'failed',
            'erro' => 'generation_failed',
        ]);

        $leadInFlight = $this->lead($empresa, ['telefone' => '+5547991110003']);
        $inFlightDraft = OutreachDraft::create([
            'empresa_id' => $empresa->id,
            'lead_id' => $leadInFlight->id,
            'whatsapp_channel_id' => $channel->id,
            'status' => 'failed',
            'erro' => 'send_failed',
            'texto_final' => 'Oi!',
        ]);
        $conv = Conversation::create(['empresa_id' => $empresa->id, 'lead_id' => $leadInFlight->id, 'telefone' => $leadInFlight->telefone, 'status' => 'active']);
        Message::create([
            'conversation_id' => $conv->id,
            'outreach_draft_id' => $inFlightDraft->id,
            'sender' => 'user',
            'message' => 'Oi!',
            'status' => 'sending',
        ]);

        app(AutopilotSupervisor::class)->supervise($empresa);

        $this->assertSame('approved', $stuckDraft->fresh()->status);
        Queue::assertPushed(SendOutreachDraftJob::class, 1);

        $this->assertSame('generating', $genFailDraft->fresh()->status);
        Queue::assertPushed(GenerateOutreachDraftJob::class, 1);

        // Must NEVER retry when a live outbound message exists for the draft.
        $this->assertSame('failed', $inFlightDraft->fresh()->status);
    }

    public function test_off_hours_inbound_messages_are_queued_for_next_opening_when_autopilot_is_active(): void
    {
        Queue::fake();
        config(['services.bot.reply_delay_min' => 10, 'services.bot.reply_delay_max' => 10]);

        $empresa = $this->empresa([
            'piloto_ativo' => true,
            'bot_ativo' => true,
            'bot_horario_inicio' => '09:00:00',
            'bot_horario_fim' => '18:00:00',
            'timezone' => 'America/Sao_Paulo',
        ]);
        $channel = $this->channel($empresa);
        $conversation = Conversation::create([
            'empresa_id' => $empresa->id,
            'whatsapp_channel_id' => $channel->id,
            'telefone' => '+5547991234567',
            'status' => 'active',
        ]);
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender' => 'lead',
            'message' => 'Quero saber mais sobre o serviço',
            'status' => 'delivered',
        ]);

        $this->travelTo(CarbonImmutable::parse('2026-10-06 20:30:00', 'America/Sao_Paulo'));
        app(InboundMessageService::class)->process($message);

        $expected = CarbonImmutable::parse('2026-10-07 09:00:10', 'America/Sao_Paulo')->setTimezone(config('app.timezone'));
        Queue::assertPushed(AutoRespondJob::class, function (AutoRespondJob $job) use ($expected) {
            return $job->delay instanceof \DateTimeInterface
                && $job->delay->getTimestamp() === $expected->getTimestamp();
        });
    }

    public function test_supervisor_returns_stale_human_conversations_and_auto_closes_past_meetings(): void
    {
        Queue::fake();
        Notification::fake();

        $empresa = $this->empresa([
            'piloto_ativo' => true,
            'piloto_retorno_bot_horas' => 12,
            'reuniao_auto_encerrar_horas' => 4,
        ]);

        $staleHuman = Conversation::create(['empresa_id' => $empresa->id, 'telefone' => '+5547991111111', 'status' => 'active']);
        $staleHuman->takeOver();
        DB::table('conversations')->where('id', $staleHuman->id)->update([
            'human_taken_at' => now()->subHours(13),
            'updated_at' => now()->subHours(13),
        ]);

        $freshHuman = Conversation::create(['empresa_id' => $empresa->id, 'telefone' => '+5547992222222', 'status' => 'active']);
        $freshHuman->takeOver();

        $leadOld = $this->lead($empresa, ['telefone' => '+5547993333333']);
        $oldMeeting = Meeting::create([
            'empresa_id' => $empresa->id,
            'lead_id' => $leadOld->id,
            'starts_at' => now()->subHours(6),
            'ends_at' => now()->subHours(5),
            'slot_key' => 'old-slot',
            'status' => Meeting::SCHEDULED,
        ]);

        $leadRecent = $this->lead($empresa, ['telefone' => '+5547994444444']);
        $recentMeeting = Meeting::create([
            'empresa_id' => $empresa->id,
            'lead_id' => $leadRecent->id,
            'starts_at' => now()->subHours(2),
            'ends_at' => now()->subHour(),
            'slot_key' => 'recent-slot',
            'status' => Meeting::SCHEDULED,
        ]);

        app(AutopilotSupervisor::class)->supervise($empresa);

        $this->assertSame('bot', $staleHuman->fresh()->automation_mode);
        $this->assertSame('human', $freshHuman->fresh()->automation_mode);
        $this->assertSame(Meeting::DONE, $oldMeeting->fresh()->status);
        $this->assertSame(Meeting::SCHEDULED, $recentMeeting->fresh()->status);
    }

    public function test_wuzapi_auto_reconnects_transient_drops_and_alerts_immediately_on_logged_out(): void
    {
        Notification::fake();
        config(['services.wuzapi.base_url' => 'http://wuzapi.test', 'services.wuzapi.admin_token' => 'admin']);

        $empresa = $this->empresa(['piloto_ativo' => true]);
        $channel = WhatsAppChannel::create([
            'empresa_id' => $empresa->id,
            'provider' => WhatsAppChannel::PROVIDER_WUZAPI,
            'provider_account_id' => 'acc_auto',
            'provider_token' => 'tok_auto',
            'nome' => 'Comercial',
            'status' => 'ready',
            'ativo' => true,
            'last_connected_at' => now()->subHour(),
        ]);

        // 1. Transient drop -> syncAll triggers /session/connect
        Http::fake([
            'wuzapi.test/session/status' => Http::sequence()
                ->push(['code' => 200, 'success' => true, 'data' => ['connected' => false, 'loggedIn' => false, 'qrcode' => '', 'jid' => '']])
                ->push(['code' => 200, 'success' => true, 'data' => ['connected' => true, 'loggedIn' => true, 'qrcode' => '', 'jid' => '5547900000001:1@s.whatsapp.net']]),
            'wuzapi.test/session/connect' => Http::response(['code' => 200, 'success' => true]),
        ]);

        app(ChannelLinker::class)->syncAll();
        $this->assertSame('ready', $channel->fresh()->status);
        Http::assertSent(fn ($req) => $req->url() === 'http://wuzapi.test/session/connect');

        // 2. Fatal logged_out -> immediate critical incident + alert; ready resolves it
        app(ChannelLinker::class)->apply($channel->fresh(), ['connected' => false, 'loggedIn' => false, 'qrCodeUrl' => null, 'phone' => null], 'logged_out');
        $incident = AutomationIncident::where('empresa_id', $empresa->id)->where('key', "channel:{$channel->id}")->firstOrFail();
        $this->assertSame('critical', $incident->severity);
        $this->assertNull($incident->resolved_at);
        Notification::assertSentTo($empresa->user, OperationAlert::class);

        app(ChannelLinker::class)->apply($channel->fresh(), ['connected' => true, 'loggedIn' => true, 'qrCodeUrl' => null, 'phone' => '+5547900000001']);
        $this->assertNotNull($incident->fresh()->resolved_at);
    }

    public function test_owner_whatsapp_notifier_delivers_digest_and_meetings_with_cooldown(): void
    {
        Notification::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-15 11:00', 'America/Sao_Paulo'));

        $empresa = $this->empresa([
            'piloto_ativo' => true,
            'agenda_ativa' => true,
            'notificar_dono_whatsapp' => true,
            'notificar_dono_telefone' => '+5547988881111',
        ]);
        $this->channel($empresa);
        $lead = $this->lead($empresa, ['telefone' => '+5547995551234']);

        $sentMessages = [];
        $whatsapp = $this->mock(WhatsAppService::class);
        $whatsapp->shouldReceive('sendTextMessage')
            ->andReturnUsing(function (string $phone, string $text) use (&$sentMessages) {
                $sentMessages[] = ['phone' => $phone, 'text' => $text];

                return ['success' => true, 'data' => ['id' => 'wa_1', 'status' => 'sent']];
            });

        // Digest triggers email + WhatsApp
        $this->artisan('operations:digest')->assertSuccessful();
        Notification::assertSentTo($empresa->user, OperationDigest::class);
        $this->assertCount(1, $sentMessages);
        $this->assertSame('+5547988881111', $sentMessages[0]['phone']);
        $this->assertStringContainsString($empresa->nome, $sentMessages[0]['text']);

        // Meeting booking triggers owner WhatsApp notification too
        $meeting = app(MeetingService::class)->book($lead, '2026-12-16 10:00');
        $this->assertNotNull($meeting);
        $this->assertCount(2, $sentMessages);
        $this->assertStringContainsString($lead->nome, $sentMessages[1]['text']);

        // Dedupe cooldown prevents repeated identical alerts within window
        $notifier = app(OwnerWhatsAppNotifier::class);
        $this->assertTrue($notifier->send($empresa, 'Teste alerta', 'test-key', 60));
        $this->assertFalse($notifier->send($empresa, 'Teste alerta', 'test-key', 60));
    }

    public function test_bootstrap_command_runs_probes_and_activates_full_auto(): void
    {
        Queue::fake();
        config(['services.anthropic.key' => 'test', 'places.provider' => 'overture']);
        $this->mock(PlacesDatabase::class)->shouldReceive('exists')->andReturn(true);

        $empresa = $this->empresa(['whatsapp' => '+5547999990000']);
        $this->channel($empresa);

        $this->artisan('operations:bootstrap', [
            '--empresa' => $empresa->id,
            '--full-auto' => true,
            '--skip-self-test' => true,
        ])->expectsOutputToContain('activated in full-auto (hands-free) mode')
            ->assertSuccessful();

        $empresa->refresh();
        $this->assertTrue($empresa->piloto_ativo);
        $this->assertTrue($empresa->prospeccao_envio_automatico);
        $this->assertTrue($empresa->notificar_dono_whatsapp);
    }
}
