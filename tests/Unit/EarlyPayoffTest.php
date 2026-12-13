<?php

namespace Tests\Unit;

use App\Support\EarlyPayoff;
use PHPUnit\Framework\TestCase;

class EarlyPayoffTest extends TestCase
{
    public function test_schedule_interest_uses_actual_days_over_360(): void
    {
        $payoff = new EarlyPayoff;

        $this->assertSame(360, EarlyPayoff::SCHEDULE_DAY_BASIS);
        $this->assertSame(0, $payoff->scheduleInterest(3_699_100, 5_174, 0));
        $this->assertSame(
            (int) round(3_699_100 * 5_174 * 2 / 36_000_000),
            $payoff->scheduleInterest(3_699_100, 5_174, 2),
        );
        $this->assertSame(1_063, $payoff->scheduleInterest(3_699_100, 5_174, 2));
    }
}
