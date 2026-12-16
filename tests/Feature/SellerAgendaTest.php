<?php

namespace Tests\Feature;

use App\Livewire\Autopilot\SellersPanel;
use App\Models\Empresa;
use App\Models\Meeting;
use App\Models\Seller;
use App\Notifications\SellerMeetingInvite;
use App\Services\Agenda\AvailabilityService;
use App\Services\Agenda\IcsBusyReader;
use App\Services\Agenda\MeetingService;
use App\Support\Net\DnsResolver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Concerns\MakesProspects;
use Tests\TestCase;

class SellerAgendaTest extends TestCase
{
    use MakesProspects, RefreshDatabase;

    private Empresa $empresa;

    /** @var array<string, string> iCal body by calendar path */
    private array $calendars = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Wednesday 10:00 in São Paulo.
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'America/Sao_Paulo')->utc());
        Notification::fake();
        Queue::fake();
        $this->app->instance(DnsResolver::class, new class extends DnsResolver {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        });
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return isset($this->calendars[$path]) ? Http::response($this->calendars[$path]) : Http::response('', 500);
        });
        $this->empresa = $this->empresa(['agenda_ativa' => true, 'agenda_horizonte_dias' => 3]);
    }

    public function test_a_time_is_offered_while_one_of_the_sellers_is_free(): void
    {
        $this->seller('Thiago', $this->event('DTSTART:20261203T180000Z', 'DTEND:20261203T190000Z'));
        $this->seller('Emerson', $this->event('DTSTART;TZID=America/Sao_Paulo:20261203T150000', 'DTEND;TZID=America/Sao_Paulo:20261203T153000'));

        // 15:00 both busy; 15:30 only Thiago.
        $this->assertNotContains('2026-12-03 15:00', $this->slots());
        $this->assertContains('2026-12-03 15:30', $this->slots());

        $this->seller('Guilherme', $this->event('DTSTART:20261204T120000Z', 'DTEND:20261204T130000Z'));
        $this->assertContains('2026-12-03 15:00', $this->slots());
    }

    public function test_meetings_go_to_whoever_is_free_and_then_the_time_is_gone(): void
    {
        $thiago = $this->seller('Thiago', $this->event('DTSTART:20261203T180000Z', 'DTEND:20261203T190000Z'));
        $guilherme = $this->seller('Guilherme');
        $emerson = $this->seller('Emerson');

        $first = $this->meetings()->book($this->prospect(), '2026-12-03 15:00');
        $second = $this->meetings()->book($this->prospect(), '2026-12-03 15:00');

        $this->assertSame([$guilherme->id, $emerson->id], [$first->seller_id, $second->seller_id]);
        $this->assertNull($this->meetings()->book($this->prospect(), '2026-12-03 15:00'));
        $this->assertNotContains('2026-12-03 15:00', $this->slots());
        // The one with nothing booked goes first.
        $this->assertSame($thiago->id, $this->meetings()->book($this->prospect(), '2026-12-04 10:00')->seller_id);
    }

    public function test_the_seller_is_invited_and_told_when_it_is_called_off(): void
    {
        $this->seller('Thiago');
        $meeting = $this->meetings()->book($this->prospect(), '2026-12-03 15:00');
        $toThiago = fn (string $method) => function (SellerMeetingInvite $n, array $channels, AnonymousNotifiable $to) use ($method) {
            $mail = $n->toMail($to);

            return $to->routes['mail'] === 'thiago@example.com' && str_contains($mail->rawAttachments[0]['data'], "METHOD:{$method}");
        };

        Notification::assertSentOnDemand(SellerMeetingInvite::class, $toThiago('REQUEST'));
        $this->meetings()->cancel($meeting, notify: false);
        Notification::assertSentOnDemand(SellerMeetingInvite::class, $toThiago('CANCEL'));
    }

    public function test_a_calendar_that_cannot_be_read_is_never_offered_blindly(): void
    {
        $thiago = $this->seller('Thiago', url: 'https://calendar.example.com/broken.ics');

        $this->assertSame([], $this->slots());
        $this->assertSame('unreachable', $thiago->fresh()->calendar_error);
        $this->assertNull($this->meetings()->book($this->prospect(), '2026-12-03 15:00'));

        $this->seller('Emerson');
        $this->assertContains('2026-12-03 15:00', $this->slots());
    }

    public function test_a_cached_calendar_does_not_confirm_a_booking_after_the_calendar_fails(): void
    {
        $seller = $this->seller('Thiago', $this->event('DTSTART:20261204T120000Z', 'DTEND:20261204T130000Z'));
        $this->assertContains('2026-12-03 15:00', $this->slots());
        unset($this->calendars[parse_url($seller->calendar_url, PHP_URL_PATH)]);

        $this->assertNull($this->meetings()->book($this->prospect(), '2026-12-03 15:00'));
        $this->assertSame('unreachable', $seller->fresh()->calendar_error);
        $this->assertDatabaseCount('meetings', 0);
    }

    public function test_the_reader_expands_recurrences_and_ignores_what_does_not_block(): void
    {
        $ics = "BEGIN:VCALENDAR\r\n"
            // Mondays and Wednesdays 09:00, one cancelled day and one moved to the afternoon.
            . "BEGIN:VEVENT\r\nUID:a\r\nDTSTART;TZID=America/Sao_Paulo:20260105T090000\r\nDTEND;TZID=America/Sao_Paulo:20260105T100000\r\nRRULE:FREQ=WEEKLY;BYDAY=MO,WE\r\nEXDATE;TZID=America/Sao_Paulo:20261207T090000\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:a\r\nRECURRENCE-ID;TZID=America/Sao_Paulo:20261209T090000\r\nDTSTART;TZID=America/Sao_Paulo:20261209T140000\r\nDTEND;TZID=America/Sao_Paulo:20261209T150000\r\nEND:VEVENT\r\n"
            // Last Friday of the month, Windows zone name as Outlook writes it.
            . "BEGIN:VEVENT\r\nUID:b\r\nDTSTART;TZID=E. South America Standard Time:20260130T160000\r\nDURATION:PT30M\r\nRRULE:FREQ=MONTHLY;BYDAY=FR;BYSETPOS=-1\r\nEND:VEVENT\r\n"
            // Over after its third time.
            . "BEGIN:VEVENT\r\nUID:c\r\nDTSTART:20261001T120000Z\r\nDTEND:20261001T130000Z\r\nRRULE:FREQ=DAILY;COUNT=3\r\nEND:VEVENT\r\n"
            // Marked as free, declined, our own meeting, and an all-day one.
            . "BEGIN:VEVENT\r\nUID:d\r\nDTSTART:20261210T120000Z\r\nDTEND:20261210T130000Z\r\nTRANSP:TRANSPARENT\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:e\r\nDTSTART:20261210T130000Z\r\nDTEND:20261210T140000Z\r\nATTENDEE;PARTSTAT=DECLINED:mailto:ana@example.com\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:meeting-7@localhost\r\nDTSTART:20261210T140000Z\r\nDTEND:20261210T150000Z\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:f\r\nDTSTART;VALUE=DATE:20261211\r\nEND:VEVENT\r\n"
            . "END:VCALENDAR\r\n";

        $busy = app(IcsBusyReader::class)->busy($ics, CarbonImmutable::parse('2026-12-07'), CarbonImmutable::parse('2026-12-26'), 'America/Sao_Paulo', 'ana@example.com');
        $starts = array_map(fn (array $p) => $p[0]->setTimezone('America/Sao_Paulo')->format('m-d H:i'), $busy);
        sort($starts);

        $this->assertSame(['12-09 14:00', '12-11 00:00', '12-14 09:00', '12-16 09:00', '12-21 09:00', '12-23 09:00', '12-25 16:00'], $starts);
    }

    public function test_an_unreadable_file_or_rule_is_an_error(): void
    {
        $reader = app(IcsBusyReader::class);
        foreach (['<html>login</html>', $this->event('DTSTART:20261203T180000Z', 'DTEND:20261203T190000Z', 'RRULE:FREQ=HOURLY')] as $ics) {
            try {
                $reader->busy($ics, CarbonImmutable::now(), CarbonImmutable::now()->addWeek(), 'UTC');
                $this->fail('Expected an error');
            } catch (\UnexpectedValueException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_panel_connects_a_calendar_without_exposing_its_address(): void
    {
        $this->calendars['/secret-token.ics'] = $this->event('DTSTART:20261203T180000Z', 'DTEND:20261203T190000Z');

        $panel = Livewire::actingAs($this->empresa->user)->test(SellersPanel::class)
            ->set('nome', 'Thiago')->set('email', 'thiago@example.com')->set('calendarUrl', 'webcal://calendar.example.com/secret-token.ics')
            ->call('save')->assertHasNoErrors()->assertSee('Thiago')->assertDontSee('secret-token');

        $seller = Seller::sole();
        $this->assertNotNull($seller->calendar_synced_at);
        $this->assertStringNotContainsString('secret-token', $seller->getRawOriginal('calendar_url'));

        $this->meetings()->book($this->prospect(), '2026-12-04 10:00');
        $panel->call('remove', $seller->id)->assertHasErrors("seller.{$seller->id}");
        $this->assertSame(1, Seller::count());
    }

    private function seller(string $nome, ?string $ics = null, ?string $url = null): Seller
    {
        if ($ics !== null) {
            $path = "/{$nome}.ics";
            $this->calendars[$path] = $ics;
            $url = "https://calendar.example.com{$path}";
        }

        return $this->empresa->sellers()->create(['nome' => $nome, 'email' => strtolower($nome) . '@example.com', 'calendar_url' => $url]);
    }

    private function event(string ...$lines): string
    {
        return implode("\r\n", ['BEGIN:VCALENDAR', 'BEGIN:VEVENT', 'UID:x', ...$lines, 'END:VEVENT', 'END:VCALENDAR']) . "\r\n";
    }

    private function prospect()
    {
        $lead = $this->lead($this->empresa);
        $this->approached($lead);

        return $lead->fresh();
    }

    private function meetings(): MeetingService
    {
        return app(MeetingService::class);
    }

    /** @return list<string> */
    private function slots(): array
    {
        return array_map(fn ($s) => $s->format('Y-m-d H:i'), app(AvailabilityService::class)->freeSlots($this->empresa->fresh()));
    }
}
