<?php

namespace Tests\Unit;

use App\Services\Budget\DebtBook;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class DebtBookQuoteTest extends TestCase
{
    public function test_a_capitalized_longo_fee_quotes_about_two_hundred_two_and_nine_point_five_six(): void
    {
        $from = CarbonImmutable::parse('2026-12-13', 'Europe/Riga');
        $quote = app(DebtBook::class)->quote(
            1_343_750,
            'parts',
            84,
            $from->addMonthNoOverflow(),
            6_900,
            $from,
            0,
            0,
            0,
            1_250_000,
        );

        $this->assertNotNull($quote);
        $this->assertSame(20_215, $quote['payment_cents']);
        $this->assertSame(9_560, $quote['charge_rate_milli']);
        $this->assertSame(448_081, $quote['overpayment_cents']);
        $this->assertSame(0, (int) $quote['rows'][0]['other_cents']);
    }
}
