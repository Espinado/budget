<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Enums\DebtDirection;
use App\Enums\InterestMode;
use App\Livewire\Budget\DebtShow;
use App\Models\Debt;
use App\Models\PlanLine;
use App\Models\User;
use App\Services\Budget\DebtBook;
use App\Services\Budget\PeriodGenerator;
use App\Support\CreditCalculator;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DebtTermChangeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_form_shows_the_remaining_term_and_a_preview(): void
    {
        [$user, $debt] = $this->loan('2026-10-25');
        $payment = app(CreditCalculator::class)->annuity(100_000, 2, 6_000);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->assertSet('termMonths', '4')
            ->assertSee('Оставшийся срок, месяцев')
            ->assertSee('Сейчас осталось 4 платежа с этой даты.')
            ->assertSee('Последний платёж 10/02/2027')
            ->set('termMonths', '2')
            ->assertSee('Новый платёж')
            ->assertSee(money($payment))
            ->assertSee('Последний платёж 10/12/2026');
    }

    public function test_a_shorter_annuity_reprices_from_the_outstanding_principal(): void
    {
        [$user, $debt] = $this->loan('2026-10-25');
        $payment = app(CreditCalculator::class)->annuity(100_000, 2, 6_000);
        $before = $debt->installments()->orderBy('sequence')->get()->map->only(['sequence', 'total_cents', 'due_on'])->all();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->set('conditionOn', '25.10.2026')
            ->set('termMonths', '2')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh()->load('installments');
        $open = $debt->installments->filter(fn ($row) => (int) $row->total_cents > 0)->values();

        $this->assertCount(2, $open);
        $this->assertSame($payment, (int) $open[0]->total_cents);
        $this->assertSame('2026-12-10', $open[1]->due_on->toDateString());
        $this->assertSame(0, (int) $open[1]->principal_before_cents - (int) $open[1]->principal_cents);
        $this->assertSame(2, collect($debt->rate_log)->last()['remaining_months']);
        $this->assertNotSame($before[0]['total_cents'], (int) $open[0]->total_cents);
        $this->assertSame(
            PlanLine::query()->whereIn('id', $debt->installments->pluck('plan_line_id')->filter())->count(),
            $debt->installments->filter(fn ($row) => $row->plan_line_id !== null)->count(),
        );
    }

    public function test_payments_before_the_change_date_stay(): void
    {
        [$user, $debt] = $this->loan('2026-11-11');
        $first = $debt->installments()->where('sequence', 1)->firstOrFail();
        $firstTotal = (int) $first->total_cents;
        $firstInterest = (int) $first->interest_cents;
        $remainingPrincipal = (int) $debt->installments()->where('sequence', 2)->value('principal_before_cents');
        $payment = app(CreditCalculator::class)->annuity($remainingPrincipal, 2, 6_000);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->set('conditionOn', '11.11.2026')
            ->set('termMonths', '2')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $first->refresh();
        $second = $debt->installments()->where('sequence', 2)->firstOrFail();

        $this->assertSame($firstTotal, (int) $first->total_cents);
        $this->assertSame($firstInterest, (int) $first->interest_cents);
        $debt->refresh()->load('installments');
        $lastOpen = $debt->installments->filter(fn ($row) => (int) $row->total_cents > 0)->sortBy('sequence')->last();
        $this->assertSame(app(CreditCalculator::class)->annuity(100_000, 2, 6_000), (int) $second->fresh()->total_cents);
        $this->assertNotSame($payment, (int) $second->fresh()->total_cents);
        $this->assertSame('2027-01-10', $lastOpen->due_on->toDateString());
    }

    public function test_a_longer_term_reuses_cleared_rows_without_a_second_plan_line(): void
    {
        [$user, $debt] = $this->loan('2026-10-25');

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->set('conditionOn', '25.10.2026')
            ->set('termMonths', '2')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh();
        $this->travelTo(CarbonImmutable::parse('2026-11-11 12:00:00', 'Europe/Riga'));

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->set('conditionOn', '11.11.2026')
            ->set('termMonths', '3')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh()->load('installments.planLine');
        $open = $debt->installments->filter(fn ($row) => (int) $row->total_cents > 0);
        $lineIds = $open->pluck('plan_line_id')->filter();

        $this->assertCount(4, $open);
        $this->assertSame($lineIds->count(), $lineIds->unique()->count());
        $this->assertSame([2, 3], collect($debt->rate_log)->pluck('remaining_months')->filter()->values()->all());
    }

    public function test_a_rate_and_a_term_change_share_one_save(): void
    {
        [$user, $debt] = $this->loan('2026-10-25');
        $payment = app(CreditCalculator::class)->annuity(100_000, 3, 5_000);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->set('conditionOn', '25.10.2026')
            ->set('rateFixed', '5')
            ->set('termMonths', '3')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh()->load('installments');
        $open = $debt->installments->filter(fn ($row) => (int) $row->total_cents > 0)->values();

        $this->assertSame(5_000, (int) $debt->annual_rate_bps);
        $this->assertCount(3, $open);
        $this->assertSame($payment, (int) $open[0]->total_cents);
        $this->assertSame(3, collect($debt->rate_log)->last()['remaining_months']);
        $this->assertSame(5_000, collect($debt->rate_log)->last()['annual_rate_bps']);
    }

    public function test_leasing_keeps_the_residual_as_the_last_payment(): void
    {
        [$user, $debt] = $this->loan('2026-10-25', residualCents: 20_000);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->set('termMonths', '3')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh()->load('installments');
        $open = $debt->installments->filter(fn ($row) => (int) $row->total_cents > 0)->sortBy('sequence')->values();
        $last = $open->last();

        $this->assertCount(3, $open);
        $this->assertSame(20_000, (int) $debt->residual_cents);
        $this->assertSame((int) $last->principal_before_cents, (int) $last->principal_cents);
        $this->assertGreaterThan(19_980, (int) $last->principal_cents);
        $this->assertLessThan(20_020, (int) $last->principal_cents);
        $this->assertGreaterThan(0, (int) $last->interest_cents);
        $this->assertSame((int) $last->principal_cents + (int) $last->interest_cents, (int) $last->total_cents);
        $this->assertGreaterThan(20_000, (int) $open[0]->principal_before_cents);
    }

    public function test_a_partial_payment_before_the_date_is_left_alone(): void
    {
        [$user, $debt] = $this->loan('2026-11-11');
        $account = $user->currentHousehold()->accounts()->where('role', AccountRole::Operating)->firstOrFail();
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine()->firstOrFail();
        $firstTotal = (int) $debt->installments()->where('sequence', 1)->value('total_cents');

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
            ->set('termMonths', '1')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $first = $debt->installments()->where('sequence', 1)->firstOrFail();
        $this->assertSame($firstTotal, (int) $first->total_cents);
        $this->assertSame(10_000, (int) $line->fresh()->transactions()->sum('amount_cents'));
        $this->assertSame(1, $debt->installments()->where('due_on', '>=', '2026-12-13')->where('total_cents', '>', 0)->count());
    }

    public function test_a_later_partial_payment_is_not_rewritten(): void
    {
        [$user, $debt] = $this->loan('2026-10-25');
        $account = $user->currentHousehold()->accounts()->where('role', AccountRole::Operating)->firstOrFail();
        $line = $debt->installments()->where('sequence', 2)->firstOrFail()->planLine()->firstOrFail();
        $secondTotal = (int) $debt->installments()->where('sequence', 2)->value('total_cents');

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

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh(['installments'])])
            ->call('toggleConditions')
            ->set('termMonths', '2')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $second = $debt->installments()->where('sequence', 2)->firstOrFail();
        $this->assertSame($secondTotal, (int) $second->total_cents);
        $this->assertSame(10_000, (int) $line->fresh()->transactions()->sum('amount_cents'));
        $this->assertGreaterThanOrEqual(10_000, (int) $second->total_cents);
    }

    public function test_a_rate_change_saves_when_no_payment_remains_on_or_after_the_date(): void
    {
        [$user, $debt] = $this->loan('2026-10-25');
        $this->travelTo(CarbonImmutable::parse('2027-03-01 12:00:00', 'Europe/Riga'));

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh(['installments'])])
            ->call('toggleConditions')
            ->set('conditionOn', '01.03.2027')
            ->set('rateFixed', '5')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $this->assertSame(5_000, (int) $debt->fresh()->annual_rate_bps);
    }

    public function test_daily_interest_reprices_the_planned_payment_for_the_new_term(): void
    {
        [$user, $debt] = $this->dailyLoan('2026-11-16');
        $old = (int) $debt->installments()->where('total_cents', '>', 0)->orderBy('sequence')->value('total_cents');
        $payment = app(CreditCalculator::class)->annuity(10_000, 2, 12_000);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->set('termMonths', '2')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh()->load('installments');
        $open = $debt->installments->filter(fn ($row) => (int) $row->total_cents > 0);

        $this->assertCount(2, $open);
        $this->assertSame($payment, (int) $open->first()->total_cents);
        $this->assertNotSame($old, $payment);
    }

    public function test_an_unchanged_term_does_not_write_term_history(): void
    {
        [$user, $debt] = $this->loan('2026-10-25');

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $this->assertNull($debt->fresh()->rate_log);
        $this->assertSame(4, $debt->installments()->where('total_cents', '>', 0)->count());
    }

    /**
     * @return array{0: User, 1: Debt}
     */
    private function loan(string $today, int $residualCents = 0): array
    {
        $this->seed(DemoBudgetSeeder::class);
        $this->travelTo(CarbonImmutable::parse($today.' 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $credit = $household->categories()->where('name', 'Кредит')->firstOrFail();
        $book = app(DebtBook::class);
        $rows = $book->draft(100_000, 'fixed', 4, CarbonImmutable::parse('2026-11-10'), 6_000, CarbonImmutable::parse($today), 0, 0, $residualCents);
        $debt = $book->place($household, $credit, 'Срок', 'TERM-1', null, 6_000, $rows, DebtDirection::Borrow, 6_000, 0, 'fixed', residualCents: $residualCents);

        return [$user, $debt->load('installments')];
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
        $debt = $book->place($household, $credit, 'Дни', 'DAY-TERM', null, 12_000, $rows, DebtDirection::Borrow, 12_000, 0, 'revolving');
        $debt->update([
            'interest_mode' => InterestMode::Daily,
            'principal_cents' => 10_000,
            'accrued_cents' => 0,
            'interest_through' => '2026-11-15',
        ]);

        return [$user, $debt->fresh(['installments'])];
    }
}
