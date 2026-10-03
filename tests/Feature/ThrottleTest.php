<?php

namespace Tests\Feature;

use App\Support\Net\Throttle;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class ThrottleTest extends TestCase
{
    public function test_waits_for_a_free_slot_or_gives_up(): void
    {
        Sleep::fake(syncWithCarbon: true);

        $this->assertTrue(Throttle::attempt('brasilapi', 2));
        $this->assertTrue(Throttle::attempt('brasilapi', 2));
        $this->assertFalse(Throttle::attempt('brasilapi', 2, maxWaitSeconds: 10), 'the next slot is a minute away');
        Sleep::assertNeverSlept();

        $this->assertTrue(Throttle::attempt('brasilapi', 2, maxWaitSeconds: 90));
        Sleep::assertSleptTimes(1);
        $this->assertTrue(Throttle::attempt('outro-host', 2), 'each key has its own cap');
    }
}
