<?php

namespace Tests\Unit;

use App\Support\BudgetStructure;
use PHPUnit\Framework\TestCase;

class BudgetStructureTest extends TestCase
{
    public function test_a_share_below_half_a_percent_keeps_a_tenth(): void
    {
        $this->assertSame('0,4', BudgetStructure::percentLabel(400, 100_400));
        $this->assertSame('0,1', BudgetStructure::percentLabel(20, 15_020));
    }

    public function test_ordinary_shares_stay_whole_percents(): void
    {
        $this->assertSame('37', BudgetStructure::percentLabel(37_000, 100_400));
        $this->assertSame('16', BudgetStructure::percentLabel(16_000, 100_400));
        $this->assertSame('1', BudgetStructure::percentLabel(1_000, 100_400));
        $this->assertSame('100', BudgetStructure::percentLabel(4_000, 4_000));
    }

    public function test_zero_amount_stays_zero(): void
    {
        $this->assertSame('0', BudgetStructure::percentLabel(0, 100_400));
        $this->assertSame('0', BudgetStructure::percentLabel(400, 0));
    }
}
