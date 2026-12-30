<?php

namespace Tests\Feature\Audit\Outbound;

use Carbon\CarbonImmutable;

class SchedulingTest extends OutboundTestCase
{
    public function test_a_lead_open_only_on_saturday_does_not_hold_back_the_rest_of_the_queue(): void
    {
        $saturdayOnly = $this->lead($this->company, ['horario_funcionamento' => ['periods' => [
            ['open' => ['day' => 6, 'hour' => 9, 'minute' => 0], 'close' => ['day' => 6, 'hour' => 12, 'minute' => 0]],
        ]]]);
        $first = $this->outreach()->approve($this->draftFor($saturdayOnly));
        $this->assertStringStartsWith('Sat 2027-01-02', $this->localSlot($first), 'precondition');

        $second = $this->outreach()->approve($this->draftFor($this->lead($this->company)));

        $this->assertStringStartsWith('Tue 2026-12-29', $this->localSlot($second), 'the number is free all day Tuesday');
    }

    public function test_a_pizzeria_waiting_out_lunch_does_not_hold_back_other_leads(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-29 11:05', 'America/Sao_Paulo')->utc());
        $pizzeria = $this->outreach()->approve($this->draftFor($this->lead($this->company, ['nome' => 'Pizzaria do João'])));
        $this->assertStringStartsWith('Tue 2026-12-29 14:0', $this->localSlot($pizzeria), 'precondition: lunch is avoided');

        $barber = $this->outreach()->approve($this->draftFor($this->lead($this->company, ['nome' => 'Barbearia Central'])));

        $this->assertStringStartsWith('Tue 2026-12-29 11:', $this->localSlot($barber));
    }
}
