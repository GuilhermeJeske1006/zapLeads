<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsAppMessageJob;
use App\Jobs\SyncMeetingToCalendarJob;
use App\Models\CalendarConnection;
use App\Models\Conversation;
use App\Models\Empresa;
use App\Models\Lead;
use App\Models\Meeting;
use App\Models\Message;
use App\Services\Agenda\AvailabilityService;
use App\Services\Agenda\Google\CalendarException;
use App\Services\Agenda\MeetingReminder;
use App\Services\Agenda\MeetingService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

/** Google Calendar: busy times limit what is offered; booked meetings become events once, with a Meet link. */
class CalendarSyncTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private Empresa $empresa;

    private const EVENTS = 'https://www.googleapis.com/calendar/v3/calendars/primary/events*';

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 10:00 in São Paulo.
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'America/Sao_Paulo')->utc());
        Notification::fake();
        Queue::fake();
        $this->fakeWuzapi();
        config(['services.google_calendar' => [
            'client_id' => 'client', 'client_secret' => 'secret', 'redirect' => 'https://app.test/calendario/google/retorno', 'freebusy_minutes' => 5,
        ]]);
        $this->empresa = $this->empresa(['agenda_ativa' => true, 'bot_ativo' => true]);
        $this->empresa->update(['agenda_dias' => [3, 4], 'agenda_inicio' => '09:00', 'agenda_fim' => '12:00', 'agenda_duracao' => 60, 'agenda_antecedencia_horas' => 3, 'agenda_horizonte_dias' => 1]);
    }

    public function test_busy_times_on_google_are_not_offered_nor_booked(): void
    {
        $this->connect();
        $this->fakeGoogle(busy: [['2026-12-03 10:00', '2026-12-03 11:00']]);

        $slots = array_map(fn ($s) => $s->format('Y-m-d H:i'), app(AvailabilityService::class)->freeSlots($this->empresa->fresh()));
        $this->assertSame(['2026-12-03 09:00', '2026-12-03 11:00'], $slots);
        $this->assertNull($this->meetings()->book($this->prospect(), '2026-12-03 10:00'));

        $this->assertNotNull($this->meetings()->book($this->prospect(), '2026-12-03 09:00'));
    }

    public function test_an_unreadable_calendar_offers_no_time(): void
    {
        $this->connect();
        Http::fake(['https://www.googleapis.com/calendar/v3/freeBusy' => Http::response(['error' => 'boom'], 500)]);

        $this->assertSame([], app(AvailabilityService::class)->freeSlots($this->empresa->fresh()));
        $this->assertSame(CalendarConnection::ERRO, CalendarConnection::sole()->status);
        $this->assertNull($this->meetings()->book($this->prospect(), '2026-12-03 09:00'));
    }

    public function test_a_booking_becomes_one_event_with_a_meet_link(): void
    {
        $this->connect();
        $this->fakeGoogle();

        $meeting = $this->meetings()->book($this->prospect(), '2026-12-03 09:00');
        $this->assertSame(Meeting::SYNC_PENDING, $meeting->fresh()->sync_status);
        Queue::assertPushed(SyncMeetingToCalendarJob::class, fn ($job) => $job->meetingId === $meeting->id);

        $this->runSync($meeting);

        $meeting->refresh();
        $eventId = str_replace('-', '', $meeting->uuid);
        $this->assertSame([Meeting::SYNC_DONE, $eventId, 'https://meet.google.com/abc-defg-hij'], [$meeting->sync_status, $meeting->externo_evento_id, $meeting->conferencia_url]);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), '/events?')
            && str_contains($r->url(), 'conferenceDataVersion=1')
            && $r['id'] === $eventId
            && $r['conferenceData']['createRequest']['requestId'] === $meeting->uuid
            && $r['extendedProperties']['private']['zapleads_meeting_id'] === $meeting->uuid
            && $r['start']['timeZone'] === 'America/Sao_Paulo'
            && $r->hasHeader('Authorization', 'Bearer access-1'));
    }

    public function test_a_timeout_after_google_accepted_finds_the_same_event_on_retry(): void
    {
        $this->connect();
        $created = false;
        Http::fake(function (Request $request) use (&$created) {
            if ($request->method() === 'POST' && str_contains($request->url(), '/events?')) {
                $created = true;
                throw new ConnectionException('timed out');
            }
            if ($request->method() === 'GET' && str_contains($request->url(), '/events/')) {
                return $created
                    ? Http::response(['id' => basename(parse_url($request->url(), PHP_URL_PATH)), 'status' => 'confirmed', 'hangoutLink' => 'https://meet.google.com/abc-defg-hij'])
                    : Http::response(['error' => 'notFound'], 404);
            }
            if (str_contains($request->url(), 'freeBusy')) {
                return Http::response(['calendars' => ['primary' => ['busy' => []]]]);
            }
        });

        $meeting = $this->meetings()->book($this->prospect(), '2026-12-03 09:00');
        try {
            $this->runSync($meeting);
            $this->fail('the timeout should reach the queue for a retry');
        } catch (CalendarException $e) {
            $this->assertTrue($e->ambiguous);
        }
        $this->assertSame(Meeting::SYNC_UNKNOWN, $meeting->fresh()->sync_status);

        $this->runSync($meeting);

        $this->assertSame(Meeting::SYNC_DONE, $meeting->fresh()->sync_status);
        $this->assertSame('https://meet.google.com/abc-defg-hij', $meeting->fresh()->conferencia_url);
        Http::assertSentCount(4); // freebusy when booking, find, insert (timed out), find: one insert only
    }

    public function test_cancelling_takes_the_event_off_the_calendar(): void
    {
        $this->connect();
        $this->fakeGoogle();
        $meeting = $this->meetings()->book($this->prospect(), '2026-12-03 09:00');
        $this->runSync($meeting);

        $this->meetings()->cancel($meeting->fresh(), notify: false);
        $this->runSync($meeting);

        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/events/' . $meeting->fresh()->externo_evento_id));
    }

    public function test_an_expired_token_is_refreshed_and_a_revoked_one_stops_the_sync(): void
    {
        $this->connect(['token_expira_em' => now()->subMinute()]);
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::sequence()
                ->push(['access_token' => 'access-2', 'expires_in' => 3600])
                ->push(['error' => 'invalid_grant'], 400),
            'https://www.googleapis.com/calendar/v3/freeBusy' => Http::response(['calendars' => ['primary' => ['busy' => []]]]),
        ]);

        $this->assertNotEmpty(app(AvailabilityService::class)->freeSlots($this->empresa->fresh()));
        $this->assertSame('access-2', CalendarConnection::sole()->access_token);

        CalendarConnection::sole()->update(['token_expira_em' => now()->subMinute()]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->assertSame([], app(AvailabilityService::class)->freeSlots($this->empresa->fresh()));
        $this->assertSame(CalendarConnection::REVOGADO, CalendarConnection::sole()->status);
    }

    public function test_the_oauth_return_must_match_the_session_and_stores_encrypted_tokens(): void
    {
        $user = $this->empresa->user;
        $user->update(['onboarding_completed_at' => now()]);
        $this->actingAs($user);

        $redirect = $this->get('/calendario/google/conectar')->assertRedirect();
        parse_str(parse_url($redirect->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('offline', $query['access_type']);
        $this->assertStringContainsString('calendar.freebusy', $query['scope']);

        $this->get('/calendario/google/retorno?state=wrong&code=abc')->assertRedirect();
        $this->assertSame(0, CalendarConnection::count());

        $this->get('/calendario/google/conectar');
        $state = session('google_calendar_oauth.state');
        $payload = rtrim(strtr(base64_encode(json_encode(['email' => 'agenda@veddi.com.br'])), '+/', '-_'), '=');
        Http::fake(['https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'access-x', 'refresh_token' => 'refresh-x', 'expires_in' => 3600, 'id_token' => "h.{$payload}.s",
            'scope' => 'openid email https://www.googleapis.com/auth/calendar.events https://www.googleapis.com/auth/calendar.freebusy',
        ])]);
        $this->get("/calendario/google/retorno?state={$state}&code=abc")->assertRedirect();

        $connection = CalendarConnection::sole();
        $this->assertSame(['agenda@veddi.com.br', null, 'refresh-x'], [$connection->conta_email, $connection->seller_id, $connection->refresh_token]);
        $this->assertNotSame('refresh-x', \DB::table('calendar_connections')->value('refresh_token'));
    }

    public function test_reminders_the_day_before_and_an_hour_before_with_the_link_once_per_version(): void
    {
        $this->channel($this->empresa);
        $lead = $this->prospect();
        $conversation = Conversation::create([
            'empresa_id' => $lead->empresa_id, 'lead_id' => $lead->id, 'telefone' => $lead->telefone_e164, 'status' => 'active',
            'whatsapp_channel_id' => $this->empresa->defaultChannel()->id, 'last_inbound_at' => now(),
        ]);
        $meeting = $this->meetings()->book($lead, '2026-12-03 11:00', $conversation);
        $meeting->update(['conferencia_url' => 'https://meet.google.com/abc-defg-hij']);

        $this->travel(3)->hours(); // 13:00, the day before
        $this->assertSame(1, app(MeetingReminder::class)->sendDue());
        $this->assertSame(0, app(MeetingReminder::class)->sendDue());
        $this->assertStringContainsString('meet.google.com/abc-defg-hij', Message::latest('id')->value('message'));

        $this->travelTo(CarbonImmutable::parse('2026-12-03 10:00', 'America/Sao_Paulo')->utc());
        $this->assertSame(1, app(MeetingReminder::class)->sendDue());
        $this->assertSame(0, app(MeetingReminder::class)->sendDue());
        $this->assertStringContainsString('Daqui a pouco, às 11:00', Message::latest('id')->value('message'));
        $this->assertSame(["meeting:{$meeting->id}:v1:1h", "meeting:{$meeting->id}:v1:24h"], \App\Models\MeetingReminderLog::orderBy('chave')->pluck('chave')->all());
        Queue::assertPushed(SendWhatsAppMessageJob::class, 2);
    }

    private function connect(array $attributes = []): CalendarConnection
    {
        return CalendarConnection::create($attributes + [
            'empresa_id' => $this->empresa->id, 'access_token' => 'access-1', 'refresh_token' => 'refresh-1',
            'token_expira_em' => now()->addHour(), 'conta_email' => 'agenda@veddi.com.br',
        ]);
    }

    /** @param list<array{string, string}> $busy local times */
    private function fakeGoogle(array $busy = []): void
    {
        Http::fake([
            'https://www.googleapis.com/calendar/v3/freeBusy' => Http::response(['calendars' => ['primary' => ['busy' => array_map(fn ($p) => [
                'start' => CarbonImmutable::parse($p[0], 'America/Sao_Paulo')->toIso8601String(),
                'end'   => CarbonImmutable::parse($p[1], 'America/Sao_Paulo')->toIso8601String(),
            ], $busy)]]]),
            self::EVENTS => function (Request $request) {
                return match ($request->method()) {
                    'GET'    => Http::response(['error' => 'notFound'], 404),
                    'POST'   => Http::response(['id' => $request['id'], 'status' => 'confirmed', 'hangoutLink' => 'https://meet.google.com/abc-defg-hij']),
                    'DELETE' => Http::response(null, 204),
                };
            },
        ]);
    }

    private function runSync(Meeting $meeting): void
    {
        app()->call([new SyncMeetingToCalendarJob($meeting->id), 'handle']);
    }

    private function prospect(): Lead
    {
        $lead = $this->lead($this->empresa);
        $this->approached($lead);

        return $lead->fresh();
    }

    private function meetings(): MeetingService
    {
        return app(MeetingService::class);
    }
}
