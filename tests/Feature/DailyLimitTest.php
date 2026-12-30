<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Lead;
use App\Models\OutreachDraft;
use App\Models\User;
use App\Models\WhatsAppChannel;
use App\Services\Prospecting\OutreachScheduler;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DailyLimitTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'America/Sao_Paulo';

    private WhatsAppChannel $channel;
    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();

        $empresa = Empresa::create(['user_id' => User::factory()->create()->id, 'nome' => 'Agenda Fácil', 'timezone' => self::TZ]);
        $this->channel = WhatsAppChannel::create([
            'empresa_id' => $empresa->id, 'nome' => 'Vendas', 'numero' => '+5547900000001',
            'is_default' => true, 'ativo' => true, 'limite_diario_prospeccao' => 30,
        ]);
        $this->lead = Lead::create(['empresa_id' => $empresa->id, 'nome' => 'Studio Bella', 'telefone' => '+55 47 99280-1006']);
    }

    public function test_31st_send_of_the_day_moves_to_the_next_business_day(): void
    {
        $this->travelToLocal('2026-10-06 10:00'); // Tuesday
        $this->scheduleOn('2026-10-06 09:05', 30);

        $slot = $this->nextLocalSlot();

        $this->assertSame('2026-10-07', $slot->toDateString());
        $this->assertBetweenTimes('09:00:45', '09:02:00', $slot);
    }

    public function test_full_friday_moves_to_saturday_morning(): void
    {
        $this->travelToLocal('2026-10-09 15:00'); // Friday
        $this->scheduleOn('2026-10-09 09:05', 30);

        $this->assertSame('2026-10-10 09', $this->nextLocalSlot()->format('Y-m-d H'));
    }

    public function test_saturday_afternoon_and_sunday_wait_for_monday(): void
    {
        // The week after 12 October, a national holiday.
        $this->travelToLocal('2026-10-17 13:00'); // Saturday afternoon
        $this->assertSame('2026-10-19 09', $this->nextLocalSlot()->format('Y-m-d H'));

        $this->travelToLocal('2026-10-18 10:00'); // Sunday
        $this->assertSame('2026-10-19 09', $this->nextLocalSlot()->format('Y-m-d H'));
    }

    public function test_sends_on_the_same_channel_are_spaced(): void
    {
        $this->travelToLocal('2026-10-06 10:00');
        $this->scheduleOn('2026-10-06 10:00', 1);

        $this->assertBetweenTimes('10:00:45', '10:02:00', $this->nextLocalSlot());
    }

    public function test_a_send_booked_for_later_does_not_hold_back_the_earlier_free_time(): void
    {
        $this->travelToLocal('2026-10-06 10:00');
        $this->scheduleOn('2026-10-06 10:30', 1);

        $this->assertSame('10:00:00', $this->nextLocalSlot()->format('H:i:s'));
    }

    public function test_free_slot_during_business_hours_is_now(): void
    {
        $this->travelToLocal('2026-10-06 10:00');

        $this->assertSame('2026-10-06 10:00:00', $this->nextLocalSlot()->format('Y-m-d H:i:s'));
    }

    public function test_used_today_counts_the_channel_sends(): void
    {
        $this->travelToLocal('2026-10-06 10:00');
        $this->scheduleOn('2026-10-06 09:05', 18);
        $this->scheduleOn('2026-10-05 09:05', 5);

        $this->assertSame(18, app(OutreachScheduler::class)->usedToday($this->channel));
    }

    public function test_waits_for_the_lead_to_be_open(): void
    {
        // Tuesday to Saturday, 10:00-12:00 and 14:00-19:00 (Google periods: day 0 = Sunday).
        $hours = ['periods' => collect(range(2, 6))->flatMap(fn (int $day) => [
            ['open' => ['day' => $day, 'hour' => 10, 'minute' => 0], 'close' => ['day' => $day, 'hour' => 12, 'minute' => 0]],
            ['open' => ['day' => $day, 'hour' => 14, 'minute' => 0], 'close' => ['day' => $day, 'hour' => 19, 'minute' => 0]],
        ])->all()];

        $this->travelToLocal('2026-10-05 09:30'); // Monday: closed
        $this->assertSame('2026-10-06 10:0', substr($this->nextLocalSlot($hours)->format('Y-m-d H:i'), 0, 15));

        $this->travelToLocal('2026-10-06 12:30'); // Tuesday lunch
        $this->assertSame('2026-10-06 14:0', substr($this->nextLocalSlot($hours)->format('Y-m-d H:i'), 0, 15));

        $this->travelToLocal('2026-10-10 12:30'); // Saturday afternoon is still off for us
        $this->assertSame('2026-10-13 10:0', substr($this->nextLocalSlot($hours)->format('Y-m-d H:i'), 0, 15));
    }

    public function test_unknown_or_round_the_clock_hours_keep_ours(): void
    {
        $this->travelToLocal('2026-10-05 09:30');

        $this->assertSame('2026-10-05 09:30', $this->nextLocalSlot(['periods' => [['open' => ['day' => 0, 'hour' => 0, 'minute' => 0]]]])->format('Y-m-d H:i'));
        $this->assertSame('2026-10-05 09:30', $this->nextLocalSlot(['weekdayDescriptions' => []])->format('Y-m-d H:i'));
    }

    private function nextLocalSlot(?array $openingHours = null): CarbonImmutable
    {
        return app(OutreachScheduler::class)->nextSlot($this->channel, $openingHours)->setTimezone(self::TZ);
    }

    private function travelToLocal(string $datetime): void
    {
        $this->travelTo(CarbonImmutable::parse($datetime, self::TZ));
    }

    private function scheduleOn(string $localStart, int $count): void
    {
        $at = CarbonImmutable::parse($localStart, self::TZ)->utc();

        for ($i = 0; $i < $count; $i++) {
            OutreachDraft::create([
                'empresa_id'          => $this->lead->empresa_id,
                'lead_id'             => $this->lead->id,
                'whatsapp_channel_id' => $this->channel->id,
                'texto_final'         => 'Oi!',
                'status'              => 'sent',
                'scheduled_for'       => $at->subSeconds($count - 1 - $i),
            ]);
        }
    }

    private function assertBetweenTimes(string $from, string $to, CarbonImmutable $slot): void
    {
        $time = $slot->format('H:i:s');
        $this->assertTrue($time >= $from && $time <= $to, "{$time} is not between {$from} and {$to}");
    }
}
