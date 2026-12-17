<?php

namespace Tests\Feature;

use App\Livewire\Agenda\CalendarPanel;
use App\Livewire\Agenda\ConnectionsPanel;
use App\Models\Meeting;
use App\Services\Agenda\MeetingService;
use App\Services\Simulator\SimulatorSandbox;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class CalendarTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private string $sandboxPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->setLocale('pt_BR');
        $this->travelTo(CarbonImmutable::parse('2026-12-11 10:00', 'America/Sao_Paulo')->utc());
        Notification::fake();
        $this->sandboxPath = sys_get_temp_dir().'/calendar-test-'.uniqid();
        config(['simulator.path' => $this->sandboxPath, 'simulator.enabled' => true]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->sandboxPath);
        parent::tearDown();
    }

    public function test_calendar_requires_authentication_and_renders_for_an_onboarded_owner(): void
    {
        $this->get('/calendario')->assertRedirect('/login');
        $empresa = $this->empresa();
        $this->actingAs($empresa->user)->get('/calendario')->assertOk()->assertSee('Calendário')
            ->assertSee('Conexões de agendas')->assertSee('Google Agenda')->assertSeeLivewire('autopilot.sellers-panel');
    }

    public function test_feed_connection_can_be_created_and_rotated_only_for_the_current_company(): void
    {
        $empresa = $this->empresa();
        $other = $this->empresa(['agenda_token' => str_repeat('b', 40)]);
        $this->actingAs($empresa->user);

        $panel = Livewire::test(ConnectionsPanel::class)->call('generateFeed');
        $first = $empresa->fresh()->agenda_token;
        $this->assertSame(40, strlen($first));
        $panel->assertSee(route('agenda.feed', $first));
        $this->get(route('agenda.feed', $first))->assertOk();

        $panel->call('generateFeed');
        $this->assertNotSame($first, $empresa->fresh()->agenda_token);
        $this->get(route('agenda.feed', $first))->assertNotFound();
        $this->get(route('agenda.feed', $empresa->fresh()->agenda_token))->assertOk();
        $this->assertSame(str_repeat('b', 40), $other->fresh()->agenda_token);
    }

    public function test_calendar_shows_only_the_owners_meetings_in_local_time(): void
    {
        $empresa = $this->empresa(['agenda_ativa' => true]);
        $lead = $this->lead($empresa, ['nome' => 'Cliente visível']);
        app(MeetingService::class)->book($lead, '2026-12-15 15:00');
        $other = $this->empresa(['agenda_ativa' => true]);
        app(MeetingService::class)->book($this->lead($other, ['nome' => 'Cliente privado']), '2026-12-15 15:00');

        $this->actingAs($empresa->user);
        Livewire::test(CalendarPanel::class)->assertSee('Cliente visível')->assertSee('15:00–15:30')
            ->assertDontSee('Cliente privado')->call('moveMonth', 1)->assertSet('month', '2027-01')
            ->assertDontSee('Cliente visível')->call('today')->assertSet('month', '2026-12');
    }

    public function test_month_boundaries_use_the_company_timezone(): void
    {
        $empresa = $this->empresa();
        $lead = $this->lead($empresa);
        $meeting = $empresa->meetings()->create([
            'lead_id' => $lead->id, 'starts_at' => '2027-01-01 01:30:00', 'ends_at' => '2027-01-01 02:00:00',
        ]);
        $this->actingAs($empresa->user);
        $panel = Livewire::test(CalendarPanel::class);
        $event = $panel->viewData('events')->get('2026-12-31')->first();
        $this->assertSame($meeting->id, $event['id']);
        $this->assertSame('22:30', $event['time']);
        $this->assertSame(1, $panel->viewData('count'));
    }

    public function test_month_grid_covers_complete_monday_to_sunday_weeks(): void
    {
        $empresa = $this->empresa();
        $this->actingAs($empresa->user);

        foreach ([
            ['2026-12', '2026-11-30', '2027-01-03', 35],
            ['2026-08', '2026-07-27', '2026-09-06', 42],
            ['2021-02', '2021-02-01', '2021-02-28', 28],
        ] as [$month, $first, $last, $count]) {
            $days = Livewire::test(CalendarPanel::class)->set('month', $month)->viewData('days');

            $this->assertCount($count, $days);
            $this->assertSame($first, $days[0]->format('Y-m-d'));
            $this->assertSame($last, $days[$count - 1]->format('Y-m-d'));
            $this->assertTrue($days[0]->isMonday());
            $this->assertTrue($days[$count - 1]->isSunday());
        }
    }

    public function test_owner_can_cancel_but_cannot_change_another_companys_meeting(): void
    {
        $empresa = $this->empresa(['agenda_ativa' => true]);
        $meeting = app(MeetingService::class)->book($this->lead($empresa), '2026-12-15 15:00');
        $other = $this->empresa(['agenda_ativa' => true]);
        $private = app(MeetingService::class)->book($this->lead($other), '2026-12-15 15:00');
        $this->actingAs($empresa->user);

        Livewire::test(CalendarPanel::class)->call('cancel', $meeting->id)->assertSee('Cancelada');
        $this->assertSame(Meeting::CANCELLED, $meeting->fresh()->status);
        $this->assertTrue($meeting->fresh()->cancelled_by_owner);
        Livewire::test(CalendarPanel::class)->call('cancel', $private->id)->assertNotFound();
        $this->assertSame(Meeting::SCHEDULED, $private->fresh()->status);
    }

    public function test_simulation_calendar_displays_bookings_without_copying_them_to_the_real_agenda(): void
    {
        $empresa = $this->empresa();
        $sandbox = app(SimulatorSandbox::class);
        $sandbox->create($empresa->id);
        $sandbox->run($empresa->id, function () {
            $simulation = $this->empresa(['agenda_ativa' => true]);
            $meeting = app(MeetingService::class)->book($this->lead($simulation, ['nome' => 'Cliente simulado']), '2026-12-15 15:00');
            $this->assertNotNull($meeting);
        });

        $this->actingAs($empresa->user);
        Livewire::withQueryParams(['source' => 'simulation'])->test(CalendarPanel::class)
            ->assertSee('Cliente simulado')->assertSee('15:00–15:30')->assertSee('Agenda de teste');
        $this->assertSame(env('DB_CONNECTION', 'sqlite'), config('database.default'));
        $this->assertSame(0, Meeting::count());
        Livewire::test(CalendarPanel::class)->set('source', 'real')->assertDontSee('Cliente simulado');
        Livewire::test(CalendarPanel::class)->set('source', 'simulation')->call('cancel', 1)->assertForbidden();
    }

    public function test_disabled_agenda_and_missing_simulation_have_explanations(): void
    {
        $empresa = $this->empresa();
        $this->actingAs($empresa->user);
        Livewire::test(CalendarPanel::class)->assertSee('O agendamento automático está desativado')
            ->set('source', 'simulation')->assertSee('Nenhuma simulação disponível');
        config(['simulator.enabled' => false]);
        Livewire::test(CalendarPanel::class)->set('source', 'simulation')->assertNotFound();
    }

    public function test_invalid_month_is_reset_and_only_past_meetings_can_be_closed(): void
    {
        $empresa = $this->empresa(['agenda_ativa' => true]);
        $meeting = app(MeetingService::class)->book($this->lead($empresa), '2026-12-15 15:00');
        $this->actingAs($empresa->user);
        Livewire::test(CalendarPanel::class)->set('month', 'invalid')->assertSet('month', '2026-12')
            ->call('close', $meeting->id, Meeting::DONE);
        $this->assertSame(Meeting::SCHEDULED, $meeting->fresh()->status);
        $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'America/Sao_Paulo')->utc());
        Livewire::test(CalendarPanel::class)->call('close', $meeting->id, Meeting::DONE);
        $this->assertSame(Meeting::DONE, $meeting->fresh()->status);
    }
}
