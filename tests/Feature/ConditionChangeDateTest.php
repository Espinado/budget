<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Enums\DebtDirection;
use App\Enums\InterestMode;
use App\Livewire\Budget\DebtShow;
use App\Models\Account;
use App\Models\Debt;
use App\Models\PlanLine;
use App\Models\User;
use App\Services\Budget\DebtBook;
use App\Services\Budget\PeriodGenerator;
use App\Support\DailyInterest;
use App\Support\EarlyPayoff;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ConditionChangeDateTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_form_defaults_the_change_date_to_today(): void
    {
        [$user, $debt] = $this->loan('2026-10-25', 'fixed');

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->assertSet('conditionOn', '25.10.2026')
            ->assertSee('Платежи с датой раньше указанной остаются как есть. Новая ставка, новая плата и новый срок начинаются в указанную дату, а не в день платежа.')
            ->assertSee('Пустое поле значит, что платы нет.')
            ->assertSee('Плата за выдачу относится только к первому платежу.');
    }

    public function test_a_daily_form_says_the_new_fee_starts_on_the_change_date(): void
    {
        [$user, $debt] = $this->dailyLoan('2026-11-16');

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->assertSet('conditionOn', '16.11.2026')
            ->assertSee('Новая плата тоже начинается в эту дату.')
            ->assertSee('Пустое поле значит, что платы нет.')
            ->assertSee('Плата за выдачу относится только к первому платежу.');
    }

    public function test_a_monthly_fee_starts_on_the_payment_whose_period_contains_the_date(): void
    {
        [$user, $debt] = $this->loan('2026-10-25', 'fixed');
        $lines = PlanLine::query()->where('debt_id', $debt->id)->count();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->set('conditionOn', '18.11.2026')
            ->set('feeMonthly', '2,00')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh()->load('installments');
        $november = $debt->installments->firstWhere('sequence', 1);
        $december = $debt->installments->firstWhere('sequence', 2);

        $this->assertSame(0, (int) $november->fee_cents);
        $this->assertSame(200, (int) $december->fee_cents);
        $this->assertSame($lines, PlanLine::query()->where('debt_id', $debt->id)->count());
    }

    public function test_an_issuance_fee_changes_only_the_unpaid_first_payment(): void
    {
        [$user, $debt] = $this->loan('2026-10-25', 'fixed', 1_500);
        $first = $debt->installments->firstWhere('sequence', 1);
        $this->assertSame(1_500, (int) $first->other_cents);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->set('conditionOn', '18.11.2026')
            ->set('feeIssuance', '9,00')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $this->assertSame(1_500, (int) $first->fresh()->other_cents);
        $this->assertSame(0, (int) $debt->installments()->where('sequence', 2)->value('other_cents'));

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh(['installments'])])
            ->call('toggleConditions')
            ->set('conditionOn', '25.10.2026')
            ->set('feeIssuance', '9,00')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $this->assertSame(900, (int) $first->fresh()->other_cents);
        $this->assertSame(0, (int) $debt->installments()->where('sequence', 2)->value('other_cents'));
    }

    public function test_a_leasing_residual_stays_after_a_dated_rate_change(): void
    {
        [$user, $debt] = $this->loan('2026-10-25', 'fixed', residualCents: 20_000);
        $count = $debt->installments()->count();
        $this->assertSame(20_000, (int) $debt->residual_cents);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->set('conditionOn', '18.11.2026')
            ->set('rateFixed', '5')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh()->load('installments');
        $last = $debt->installments->sortBy('sequence')->last();
        $december = $debt->installments->firstWhere('sequence', 2);
        $expected = $this->spanInterest((int) $december->principal_before_cents, 6_000, 5_000, '2026-11-10', '2026-11-18', '2026-12-10');

        $this->assertSame($expected, (int) $december->interest_cents);
        $this->assertSame(20_000, (int) $last->principal_cents);
        $this->assertSame(0, (int) $last->interest_cents);
        $this->assertSame($count, $debt->installments->count());
    }

    public function test_a_partial_payment_then_a_rate_change_does_not_rewrite_the_open_row(): void
    {
        [$user, $debt, $line, $account] = $this->partialLoan();
        $first = $debt->installments()->where('sequence', 1)->firstOrFail();
        $total = (int) $first->total_cents;
        $lines = PlanLine::query()->where('debt_id', $debt->id)->count();
        $decemberInterest = (int) $debt->installments()->where('sequence', 2)->value('interest_cents');

        app(PeriodGenerator::class)->record(
            $line->period->household,
            $line->category,
            CashflowType::Expense,
            10_000,
            CarbonImmutable::parse('2026-12-10'),
            null,
            $line,
            $user->id,
            $account,
        );

        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:00', 'Europe/Riga'));

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh(['installments'])])
            ->call('toggleConditions')
            ->set('conditionOn', '13.12.2026')
            ->set('rateFixed', '2,5')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $first->refresh();
        $december = $debt->installments()->where('sequence', 2)->firstOrFail();
        $january = $debt->installments()->where('sequence', 3)->firstOrFail();
        $this->assertSame($total, (int) $first->total_cents);
        $this->assertNull($first->paid_transaction_id);
        $this->assertSame($decemberInterest, (int) $december->interest_cents);
        $this->assertSame(
            $this->spanInterest((int) $january->principal_before_cents, 6_000, 2_500, '2026-12-10', '2026-12-13', '2027-01-10'),
            (int) $january->interest_cents,
        );
        $this->assertSame($lines, PlanLine::query()->where('debt_id', $debt->id)->count());
    }

    public function test_an_earlier_change_keeps_a_later_rate_that_was_saved_before_the_log(): void
    {
        [$user, $debt] = $this->dailyLoan('2026-11-16');
        $debt->update([
            'annual_rate_bps' => 24_000,
            'fixed_rate_bps' => 24_000,
            'rate_started_on' => '2026-11-20',
            'prior_annual_rate_bps' => 12_000,
            'rate_effective_on' => '2026-11-20',
        ]);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh(['installments'])])
            ->call('toggleConditions')
            ->set('conditionOn', '18.11.2026')
            ->set('rateFixed', '6')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh();

        $this->assertSame(12_000, $debt->annualRateOn(CarbonImmutable::parse('2026-11-17')));
        $this->assertSame(6_000, $debt->annualRateOn(CarbonImmutable::parse('2026-11-18')));
        $this->assertSame(6_000, $debt->annualRateOn(CarbonImmutable::parse('2026-11-19')));
        $this->assertSame(24_000, $debt->annualRateOn(CarbonImmutable::parse('2026-11-20')));
    }

    public function test_two_dated_changes_keep_the_first_rate_as_history(): void
    {
        [$user, $debt] = $this->loan('2026-11-11', 'fixed');
        $originalDecember = (int) $debt->installments->firstWhere('sequence', 2)->interest_cents;

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->set('conditionOn', '18.11.2026')
            ->set('rateFixed', '5')
            ->call('saveConditions')
            ->assertHasNoErrors();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh(['installments'])])
            ->call('toggleConditions')
            ->set('conditionOn', '25.11.2026')
            ->set('rateFixed', '4')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh()->load('installments');
        $december = $debt->installments->firstWhere('sequence', 2);
        $balance = (int) $december->principal_before_cents;
        $expected = $this->dayInterest($balance, 6_000, 7)
            + $this->dayInterest($balance, 5_000, 7)
            + $this->dayInterest($balance, 4_000, 16);

        $this->assertNotSame($originalDecember, (int) $december->interest_cents);
        $this->assertSame($expected, (int) $december->interest_cents);
        $this->assertSame(6_000, $debt->annualRateOn(CarbonImmutable::parse('2026-11-17')));
        $this->assertSame(5_000, $debt->annualRateOn(CarbonImmutable::parse('2026-11-18')));
        $this->assertSame(4_000, $debt->annualRateOn(CarbonImmutable::parse('2026-11-25')));
        $this->assertCount(3, $debt->rate_log);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh(['installments'])])
            ->call('toggleConditions')
            ->set('conditionOn', '18.11.2026')
            ->set('rateFixed', '4,5')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh();

        $this->assertSame(6_000, $debt->annualRateOn(CarbonImmutable::parse('2026-11-17')));
        $this->assertSame(4_500, $debt->annualRateOn(CarbonImmutable::parse('2026-11-18')));
        $this->assertSame(4_000, $debt->annualRateOn(CarbonImmutable::parse('2026-11-25')));
    }

    public function test_two_daily_changes_keep_each_earlier_day_on_its_own_rate(): void
    {
        [$user, $debt] = $this->dailyLoan('2026-11-16');

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->set('conditionOn', '18.11.2026')
            ->set('rateFixed', '24')
            ->call('saveConditions')
            ->assertHasNoErrors();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh(['installments'])])
            ->call('toggleConditions')
            ->set('conditionOn', '20.11.2026')
            ->set('rateFixed', '6')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh();

        $this->assertSame(12_000, $debt->annualRateOn(CarbonImmutable::parse('2026-11-17')));
        $this->assertSame(24_000, $debt->annualRateOn(CarbonImmutable::parse('2026-11-18')));
        $this->assertSame(24_000, $debt->annualRateOn(CarbonImmutable::parse('2026-11-19')));
        $this->assertSame(6_000, $debt->annualRateOn(CarbonImmutable::parse('2026-11-20')));
        $this->assertCount(3, $debt->rate_log);

        $daily = app(DailyInterest::class);
        $position = $daily->position($debt, CarbonImmutable::parse('2026-11-20'));
        $expected = $daily->dailyCents(10_000, 12_000, 30) * 2
            + $daily->dailyCents(10_000, 24_000, 30) * 2
            + $daily->dailyCents(10_000, 6_000, 30);

        $this->assertSame($expected, $position['accrued']);
    }

    public function test_a_minimum_schedule_splits_the_period_on_the_change_date(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-25 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $credit = $household->categories()->where('name', 'Кредит')->firstOrFail();
        $book = app(DebtBook::class);
        $rows = $book->minimumInstallments(54_750, 43_800, CarbonImmutable::parse('2026-10-23'), CarbonImmutable::parse('2026-11-27'));
        $debt = $book->place($household, $credit, 'SMScredit', 'MIN-DATE', null, 43_800, $rows, DebtDirection::Borrow, 43_800, 0, 'minimum', CarbonImmutable::parse('2026-10-23'));
        $firstTotal = (int) $debt->installments->firstWhere('sequence', 1)->total_cents;
        $lines = PlanLine::query()->where('debt_id', $debt->id)->count();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->set('conditionOn', '10.12.2026')
            ->set('rateFixed', '40')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh()->load('installments');
        $first = $debt->installments->firstWhere('sequence', 1);
        $second = $debt->installments->firstWhere('sequence', 2);
        $oldDays = (int) $first->due_on->diff(CarbonImmutable::parse('2026-12-10'))->days - 1;
        $newDays = (int) CarbonImmutable::parse('2026-12-10')->diff($second->due_on)->days + 1;
        $balance = (int) $second->principal_before_cents;
        $expected = (int) round($balance * 43_800 * $oldDays / 36_500_000)
            + (int) round($balance * 40_000 * $newDays / 36_500_000);

        $this->assertSame($firstTotal, (int) $first->total_cents);
        $this->assertSame($expected, (int) $second->interest_cents);
        $this->assertNotSame((int) round($balance * 40_000 * ((int) $first->due_on->diff($second->due_on)->days) / 36_500_000), (int) $second->interest_cents);
        $this->assertSame($lines, PlanLine::query()->where('debt_id', $debt->id)->count());
        $this->assertSame((int) $second->total_cents, (int) $second->planLine()->value('amount_cents'));
    }

    public function test_early_payoff_splits_interest_when_the_rate_changed_inside_the_period(): void
    {
        [$user, $debt] = $this->loan('2026-11-11', 'fixed');
        $quoteBefore = app(EarlyPayoff::class)->quote($debt, CarbonImmutable::parse('2026-11-20'));

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->set('conditionOn', '18.11.2026')
            ->set('rateFixed', '5')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh();
        $asOf = CarbonImmutable::parse('2026-11-20');
        $payoff = app(EarlyPayoff::class);
        $principal = (int) $quoteBefore['principal_cents'];
        $from = CarbonImmutable::parse($quoteBefore['from']);
        $newDays = (int) CarbonImmutable::parse('2026-11-18')->diff($asOf)->days + 1;
        $oldDays = (int) $quoteBefore['days'] - $newDays;

        $this->assertSame($payoff->scheduleInterest($principal, 6_000, (int) $quoteBefore['days']), $quoteBefore['interest_cents']);
        $this->assertSame(
            $payoff->scheduleInterest($principal, 6_000, $oldDays) + $payoff->scheduleInterest($principal, 5_000, $newDays),
            $payoff->quote($debt, $asOf)['interest_cents'],
        );
    }

    private function spanInterest(int $balance, int $oldRate, int $newRate, string $start, string $change, string $due): int
    {
        $oldDays = (int) CarbonImmutable::parse($start)->diff(CarbonImmutable::parse($change))->days - 1;
        $newDays = (int) CarbonImmutable::parse($change)->diff(CarbonImmutable::parse($due))->days + 1;

        return $this->dayInterest($balance, $oldRate, $oldDays) + $this->dayInterest($balance, $newRate, $newDays);
    }

    private function dayInterest(int $balance, int $rate, int $days): int
    {
        return (int) round($balance * $rate * $days / 36_000_000);
    }

    /**
     * @return array{0: User, 1: Debt}
     */
    private function loan(string $today, string $schedule, int $issuanceCents = 0, int $residualCents = 0): array
    {
        $this->seed(DemoBudgetSeeder::class);
        $this->travelTo(CarbonImmutable::parse($today.' 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $credit = $household->categories()->where('name', 'Кредит')->firstOrFail();
        $book = app(DebtBook::class);
        $rows = $book->draft(100_000, $schedule, 4, CarbonImmutable::parse('2026-11-10'), 6_000, CarbonImmutable::parse($today), 0, $issuanceCents, $residualCents);
        $debt = $book->place($household, $credit, 'Срок', 'COND-1', null, 6_000, $rows, DebtDirection::Borrow, 6_000, 0, $schedule, residualCents: $residualCents);

        return [$user, $debt];
    }

    /**
     * @return array{0: User, 1: Debt}
     */
    private function dailyLoan(string $today): array
    {
        $this->seed(DemoBudgetSeeder::class);
        $this->travelTo(CarbonImmutable::parse($today.' 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $credit = $household->categories()->where('name', 'Кредит')->firstOrFail();
        $book = app(DebtBook::class);
        $rows = $book->draft(10_000, 'parts', 3, CarbonImmutable::parse('2026-11-20'), 12_000, CarbonImmutable::parse('2026-10-25'));
        $debt = $book->place($household, $credit, 'Дни', 'DAY-COND', null, 12_000, $rows, DebtDirection::Borrow, 12_000, 0, 'revolving');
        $debt->update([
            'interest_mode' => InterestMode::Daily,
            'principal_cents' => 10_000,
            'accrued_cents' => 0,
            'interest_through' => '2026-11-15',
        ]);

        return [$user, $debt->fresh(['installments'])];
    }

    /**
     * @return array{0: User, 1: Debt, 2: PlanLine, 3: Account}
     */
    private function partialLoan(): array
    {
        [$user, $debt] = $this->loan('2026-11-11', 'fixed');
        $account = $user->currentHousehold()->accounts()->where('role', AccountRole::Operating)->firstOrFail();
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine()->firstOrFail();

        return [$user, $debt, $line, $account];
    }
}
