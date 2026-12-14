<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Enums\DebtDirection;
use App\Enums\DebtKind;
use App\Enums\InterestMode;
use App\Livewire\Budget\Dashboard;
use App\Models\Account;
use App\Models\Category;
use App\Models\Debt;
use App\Models\DebtInstallment;
use App\Models\Household;
use App\Models\User;
use App\Services\Budget\DailyCreditRecalc;
use App\Services\Budget\DebtBook;
use App\Services\Budget\PeriodGenerator;
use App\Support\EarlyPayoff;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Tests\TestCase;

class DailyCreditRecalcTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_leaves_a_schedule_credit_and_its_paid_row_unchanged(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:00', 'Europe/Riga'));
        [$debt, $paid] = $this->scheduleCredit();
        $paidTotal = (int) $paid->total_cents;
        $paidPrincipal = (int) $paid->principal_cents;
        $occurred = $paid->paidTransaction->occurred_on->toDateString();

        $result = app(DailyCreditRecalc::class)->run(false, CarbonImmutable::parse('2026-12-13'));

        $debt->refresh();
        $paid->refresh();
        $this->assertFalse($result['applied']);
        $this->assertFalse($result['blocked']);
        $this->assertSame(InterestMode::Schedule, $debt->interest_mode);
        $this->assertSame($paidTotal, (int) $paid->total_cents);
        $this->assertSame($paidPrincipal, (int) $paid->principal_cents);
        $this->assertSame($occurred, $paid->paidTransaction->occurred_on->toDateString());
        $this->assertSame('schedule', $result['rows'][0]['mode_before']);
        $this->assertSame('daily', $result['rows'][0]['mode_after']);
        $this->assertTrue($result['rows'][0]['past_unchanged']);
    }

    public function test_apply_switches_future_interest_and_keeps_the_paid_row(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:00', 'Europe/Riga'));
        [$debt, $paid] = $this->scheduleCredit();
        $paidPrincipal = (int) $paid->principal_cents;
        $paidInterest = (int) $paid->interest_cents;
        $paidTotal = (int) $paid->total_cents;
        $nextBefore = (int) $debt->installments()->where('sequence', 2)->value('principal_before_cents');

        $first = app(DailyCreditRecalc::class)->run(true, CarbonImmutable::parse('2026-12-13'));
        $second = app(DailyCreditRecalc::class)->run(true, CarbonImmutable::parse('2026-12-13'));

        $debt->refresh();
        $paid->refresh();
        $next = $debt->installments()->where('sequence', 2)->firstOrFail();
        $this->assertTrue($first['applied']);
        $this->assertTrue($second['applied']);
        $this->assertSame(InterestMode::Daily, $debt->interest_mode);
        $this->assertSame($nextBefore, (int) $debt->principal_cents);
        $this->assertSame(0, (int) $debt->accrued_cents);
        $this->assertSame('2026-12-10', $debt->interest_through->toDateString());
        $this->assertSame($paidPrincipal, (int) $paid->principal_cents);
        $this->assertSame($paidInterest, (int) $paid->interest_cents);
        $this->assertSame($paidTotal, (int) $paid->total_cents);
        $this->assertSame('2026-12-10', $paid->paidTransaction->occurred_on->toDateString());
        $this->assertSame($nextBefore, (int) $next->principal_before_cents);
        $this->assertSame($paidTotal, (int) $next->total_cents);
        $this->assertSame('daily', $second['rows'][0]['mode_before']);
        $this->assertTrue($second['rows'][0]['past_unchanged']);
    }

    public function test_apply_stops_when_the_closing_amount_moves_more_than_five_percent(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:00', 'Europe/Riga'));
        [$user, $household, $category, $account] = $this->household();
        $debt = app(DebtBook::class)->place(
            $household,
            $category,
            'Короткий',
            null,
            null,
            12_000,
            [
                ['sequence' => 1, 'due_on' => '2026-12-10', 'principal_before_cents' => 3_000, 'principal_cents' => 1_000, 'interest_cents' => 30, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 1_030],
                ['sequence' => 2, 'due_on' => '2027-01-20', 'principal_before_cents' => 2_000, 'principal_cents' => 2_000, 'interest_cents' => 20, 'other_cents' => 0, 'fee_cents' => 490, 'total_cents' => 10_000],
            ],
            DebtDirection::Borrow,
            kind: DebtKind::Bank,
        );
        $debt->update([
            'interest_mode' => InterestMode::Schedule,
            'principal_cents' => null,
            'accrued_cents' => 0,
            'interest_through' => null,
        ]);
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;
        app(PeriodGenerator::class)->record($household, $category, CashflowType::Expense, 1_030, CarbonImmutable::parse('2026-12-10'), null, $line, $user->id, $account);

        $result = app(DailyCreditRecalc::class)->run(true, CarbonImmutable::parse('2026-12-13'));

        $this->assertTrue($result['blocked']);
        $this->assertFalse($result['applied']);
        $this->assertSame(InterestMode::Schedule, $debt->fresh()->interest_mode);
        $this->assertSame(10_000, (int) $debt->installments()->where('sequence', 2)->value('total_cents'));
    }

    public function test_lease_buyout_row_stays_after_the_daily_rebuild(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:00', 'Europe/Riga'));
        [, $household, $category] = $this->household();
        $rows = app(DebtBook::class)->draft(100_000, 'parts', 4, CarbonImmutable::parse('2027-01-15'), 0, CarbonImmutable::parse('2026-12-13'), 500, 0, 20_000);
        $debt = app(DebtBook::class)->place(
            $household,
            $category,
            'Лизинг',
            null,
            null,
            0,
            $rows,
            DebtDirection::Borrow,
            residualCents: 20_000,
            openedOn: CarbonImmutable::parse('2026-12-13'),
            kind: DebtKind::Bank,
        );
        $debt->update([
            'interest_mode' => InterestMode::Schedule,
            'principal_cents' => null,
            'interest_through' => null,
        ]);
        $buyout = $debt->installments()->orderByDesc('sequence')->firstOrFail();
        $buyoutPrincipal = (int) $buyout->principal_cents;
        $buyoutFee = (int) $buyout->fee_cents;

        app(DailyCreditRecalc::class)->run(true, CarbonImmutable::parse('2026-12-13'));

        $debt->refresh();
        $buyout->refresh();
        $this->assertSame(InterestMode::Daily, $debt->interest_mode);
        $this->assertSame(20_000, (int) $debt->residual_cents);
        $this->assertSame(500, $buyoutFee);
        $this->assertSame($buyoutPrincipal, (int) $buyout->principal_cents);
        $this->assertSame(20_000, (int) $buyout->principal_cents);
        $this->assertSame(0, (int) $buyout->interest_cents);
    }

    public function test_daily_accrual_writes_today_once(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:00', 'Europe/Riga'));
        [$debt] = $this->scheduleCredit();
        app(DailyCreditRecalc::class)->run(true, CarbonImmutable::parse('2026-12-13'));
        $debt->refresh();
        $daily = (int) round(85_000 * 12_000 / (1_200_000 * 31));
        $expected = $daily * 3;

        $first = app(DailyCreditRecalc::class)->accrue(CarbonImmutable::parse('2026-12-13'));
        $second = app(DailyCreditRecalc::class)->accrue(CarbonImmutable::parse('2026-12-13'));

        $debt->refresh();
        $this->assertSame(1, $first);
        $this->assertSame(0, $second);
        $this->assertSame($expected, (int) $debt->accrued_cents);
        $this->assertSame('2026-12-13', $debt->interest_through->toDateString());
        $this->assertSame(85_000, (int) $debt->principal_cents);
    }

    public function test_a_credit_installment_is_recorded_on_the_payment_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 12:00:00', 'Europe/Riga'));
        [$user, $household, $category, $account] = $this->household();
        app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2026-12-14'));
        $debt = app(DebtBook::class)->place(
            $household,
            $category,
            'Inbank',
            null,
            null,
            12_900,
            [
                ['sequence' => 1, 'due_on' => '2026-12-15', 'principal_before_cents' => 56_387, 'principal_cents' => 14_307, 'interest_cents' => 606, 'other_cents' => 0, 'fee_cents' => 490, 'total_cents' => 15_403],
                ['sequence' => 2, 'due_on' => '2027-01-15', 'principal_before_cents' => 42_080, 'principal_cents' => 14_446, 'interest_cents' => 467, 'other_cents' => 0, 'fee_cents' => 490, 'total_cents' => 15_403],
            ],
            DebtDirection::Borrow,
            openedOn: CarbonImmutable::parse('2026-11-15'),
            kind: DebtKind::Bank,
        );
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $line->period_id])
            ->test(Dashboard::class)
            ->call('payLine', $line->id)
            ->set('payAccountId', $account->id)
            ->call('payLine', $line->id);

        $payment = $line->transactions()->firstOrFail();
        $quote = app(EarlyPayoff::class)->quote($debt->fresh()->load('installments.planLine.transactions', 'household'));
        $daily = (int) round((int) $debt->fresh()->principal_cents * 12_900 / (1_200_000 * 31));

        $this->assertSame('2026-12-14', $payment->occurred_on->toDateString());
        $this->assertSame('2026-12-14', $debt->fresh()->interest_through->toDateString());
        $this->assertSame(0, $quote['interest_cents']);

        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'Europe/Riga'));
        $later = app(EarlyPayoff::class)->quote($debt->fresh()->load('installments.planLine.transactions', 'household'));
        $this->assertSame($daily, $later['interest_cents']);
    }

    public function test_the_scheduler_runs_credit_interest_once_a_day(): void
    {
        Artisan::call('schedule:list');

        $this->assertStringContainsString('credits:accrue-interest', Artisan::output());
    }

    /**
     * @return array{0: Debt, 1: DebtInstallment}
     */
    private function scheduleCredit(): array
    {
        [$user, $household, $category, $account] = $this->household();
        $debt = app(DebtBook::class)->place(
            $household,
            $category,
            'Банк',
            null,
            null,
            12_000,
            [
                ['sequence' => 1, 'due_on' => '2026-12-10', 'principal_before_cents' => 100_000, 'principal_cents' => 15_000, 'interest_cents' => 1_000, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 16_000],
                ['sequence' => 2, 'due_on' => '2027-01-10', 'principal_before_cents' => 85_000, 'principal_cents' => 15_150, 'interest_cents' => 850, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 16_000],
                ['sequence' => 3, 'due_on' => '2027-02-10', 'principal_before_cents' => 69_850, 'principal_cents' => 69_850, 'interest_cents' => 699, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 70_549],
            ],
            DebtDirection::Borrow,
            openedOn: CarbonImmutable::parse('2026-11-10'),
            kind: DebtKind::Bank,
        );
        $debt->update([
            'interest_mode' => InterestMode::Schedule,
            'principal_cents' => null,
            'accrued_cents' => 0,
            'interest_through' => null,
        ]);
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;
        app(PeriodGenerator::class)->record($household, $category, CashflowType::Expense, 16_000, CarbonImmutable::parse('2026-12-10'), null, $line, $user->id, $account);
        $paid = $debt->installments()->where('sequence', 1)->firstOrFail()->fresh(['paidTransaction']);

        return [$debt->fresh(['installments.planLine.transactions', 'installments.paidTransaction']), $paid];
    }

    /**
     * @return array{0: User, 1: Household, 2: Category, 3: Account}
     */
    private function household(): array
    {
        $household = Household::query()->create([
            'name' => 'Наша семья',
            'currency' => 'EUR',
            'timezone' => 'Europe/Riga',
            'anchor_day' => 1,
        ]);
        $user = User::factory()->create();
        $household->users()->attach($user->id, ['role' => 'owner']);
        $category = Category::query()->create([
            'household_id' => $household->id,
            'type' => CashflowType::Expense,
            'name' => 'Кредит',
            'sort' => 10,
        ]);
        $account = Account::query()->create([
            'household_id' => $household->id,
            'name' => 'Дебетная карта',
            'kind' => 'card',
            'role' => AccountRole::Operating,
            'balance_cents' => 5_000_000,
            'sort' => 10,
        ]);
        app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2026-12-13'));

        return [$user, $household, $category, $account];
    }
}
