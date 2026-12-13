<?php

namespace Tests\Unit;

use App\Support\CreditCalculator;
use PHPUnit\Framework\TestCase;

class CreditChargeRateTest extends TestCase
{
    public function test_longo_financed_schedule_paid_from_the_car_price_is_about_nine_point_five_six(): void
    {
        $calculator = new CreditCalculator;
        $quote = $calculator->quote(1_343_750, 84, 6_900);

        $this->assertNotNull($quote);
        $this->assertSame(20_215, $quote['payment_cents']);

        $payments = array_fill(0, 83, $quote['payment_cents']);
        $payments[] = $quote['last_payment_cents'];

        $this->assertSame($quote['total_cents'], array_sum($payments));
        $this->assertSame(9_560, $calculator->chargeRateMilli(1_250_000, $payments));
    }

    public function test_a_six_hundred_month_schedule_still_has_a_charge_rate(): void
    {
        $calculator = new CreditCalculator;
        $quote = $calculator->quote(1_000_000, 600, 6_900);

        $this->assertNotNull($quote);

        $payments = array_fill(0, 599, $quote['payment_cents']);
        $payments[] = $quote['last_payment_cents'];

        $this->assertSame($quote['total_cents'], array_sum($payments));
        $this->assertIsInt($calculator->chargeRateMilli(1_000_000, $payments));
    }

    public function test_a_zero_rate_repayment_has_a_zero_charge_rate(): void
    {
        $calculator = new CreditCalculator;
        $quote = $calculator->quote(10_000, 4, 0);

        $this->assertNotNull($quote);

        $payments = array_fill(0, 3, $quote['payment_cents']);
        $payments[] = $quote['last_payment_cents'];

        $this->assertSame(0, $calculator->chargeRateMilli(10_000, $payments));
    }
}
