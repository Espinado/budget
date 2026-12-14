<?php

namespace Tests\Feature;

use App\Enums\DebtDirection;
use App\Enums\InterestMode;
use App\Livewire\Budget\Debts;
use App\Livewire\Budget\DebtShow;
use App\Models\Debt;
use App\Models\PlanLine;
use App\Models\User;
use App\Services\Budget\DebtBook;
use App\Support\CreditCalculator;
use App\Support\DailyInterest;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DebtRateDateTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_past_change_date_reprices_the_next_payment_and_shows_the_date(): void
    {
        [$user, $debt] = $this->loan('2026-11-20');
        $before = $this->snapshot($debt);
        $lines = PlanLine::query()->count();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->assertSet('conditionOn', '2026-11-20')
            ->set('conditionOn', '18.11.2026')
            ->set('rateFixed', '12')
            ->call('saveConditions')
            ->assertHasNoErrors()
            ->assertSee('с 18/11/2026')
            ->assertSee('Ставка сохранена')
            ->assertSee('Проценты по новой ставке с 18/11/2026');

        $debt->refresh()->load('installments');
        $december = $debt->installments->firstWhere('sequence', 2);
        $calculator = new CreditCalculator;

        $this->assertSame('2026-11-18', $debt->rate_effective_on->toDateString());
        $this->assertSame(12_000, (int) $debt->annual_rate_bps);
        $this->assertSame($before['november_interest'], (int) $debt->installments->firstWhere('sequence', 1)->interest_cents);
        $this->assertSame($this->blendedInterest((int) $december->principal_before_cents, 6_000, 12_000, '2026-11-10', '2026-11-18', '2026-12-10'), (int) $december->interest_cents);
        $this->assertNotSame($calculator->interest((int) $december->principal_before_cents, 12_000), (int) $december->interest_cents);
        $this->assertNotSame($before['december_total'], (int) $debt->installments->firstWhere('sequence', 2)->total_cents);
        $this->assertSame(4, $debt->installments->count());
        $this->assertSame('2027-02-10', $debt->installments->sortBy('sequence')->last()->due_on->toDateString());
        $this->assertSame($lines, PlanLine::query()->count());
        $this->assertSame((int) $debt->installments->firstWhere('sequence', 2)->total_cents, (int) $debt->installments->firstWhere('sequence', 2)->planLine()->value('amount_cents'));
    }

    public function test_today_reprices_the_nearest_unpaid_payment(): void
    {
        [$user, $debt] = $this->loan('2026-10-25');
        $novemberBefore = (int) $debt->installments->firstWhere('sequence', 1)->total_cents;

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->assertSet('conditionOn', '2026-10-25')
            ->set('rateFixed', '12')
            ->call('saveConditions')
            ->assertHasNoErrors()
            ->assertSee('Проценты по новой ставке с 25/10/2026')
            ->assertSee('с 25/10/2026');

        $debt->refresh()->load('installments');
        $november = $debt->installments->firstWhere('sequence', 1);
        $december = $debt->installments->firstWhere('sequence', 2);

        $this->assertSame('2026-10-25', $debt->rate_effective_on->toDateString());
        $this->assertSame($this->blendedInterest(100_000, 6_000, 12_000, '2026-10-10', '2026-10-25', '2026-11-10'), (int) $november->interest_cents);
        $this->assertSame((new CreditCalculator)->interest((int) $december->principal_before_cents, 12_000), (int) $december->interest_cents);
        $this->assertNotSame($novemberBefore, (int) $november->total_cents);
        $this->assertSame(4, $debt->installments->count());
    }

    public function test_a_mid_period_date_splits_the_payment_that_closes_that_period(): void
    {
        [$user, $debt] = $this->loan('2026-10-25');
        $november = $debt->installments->firstWhere('sequence', 1);
        $novemberInterest = (int) $november->interest_cents;
        $novemberTotal = (int) $november->total_cents;

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->set('conditionOn', '20.11.2026')
            ->set('rateFixed', '12')
            ->call('saveConditions')
            ->assertHasNoErrors()
            ->assertSee('Проценты по новой ставке с 20/11/2026');

        $debt->refresh()->load('installments');
        $november->refresh();
        $december = $debt->installments->firstWhere('sequence', 2);
        $calculator = new CreditCalculator;

        $this->assertSame($novemberInterest, (int) $november->interest_cents);
        $this->assertSame($novemberTotal, (int) $november->total_cents);
        $this->assertSame($this->blendedInterest((int) $december->principal_before_cents, 6_000, 12_000, '2026-11-10', '2026-11-20', '2026-12-10'), (int) $december->interest_cents);
        $this->assertNotSame($calculator->interest((int) $december->principal_before_cents, 12_000), (int) $december->interest_cents);
        $this->assertSame((int) $november->principal_before_cents - (int) $november->principal_cents, (int) $december->principal_before_cents);
        $this->assertSame('2026-11-20', $debt->rate_effective_on->toDateString());
    }

    public function test_a_future_date_leaves_the_nearest_payment_and_changes_the_later_one(): void
    {
        [$user, $debt] = $this->loan('2026-10-25');
        $novemberTotal = (int) $debt->installments->firstWhere('sequence', 1)->total_cents;
        $decemberBefore = (int) $debt->installments->firstWhere('sequence', 2)->total_cents;

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->set('conditionOn', '15.12.2026')
            ->set('rateFixed', '12')
            ->set('feeMonthly', '2,00')
            ->call('saveConditions')
            ->assertHasNoErrors()
            ->assertSee('с 15/12/2026');

        $debt->refresh()->load('installments');
        $november = $debt->installments->firstWhere('sequence', 1);
        $december = $debt->installments->firstWhere('sequence', 2);

        $january = $debt->installments->firstWhere('sequence', 3);

        $this->assertSame($novemberTotal, (int) $november->total_cents);
        $this->assertSame($decemberBefore, (int) $december->total_cents);
        $this->assertSame(0, (int) $december->fee_cents);
        $this->assertSame(200, (int) $january->fee_cents);
        $this->assertSame($this->blendedInterest((int) $january->principal_before_cents, 6_000, 12_000, '2026-12-10', '2026-12-15', '2027-01-10'), (int) $january->interest_cents);
        $this->assertSame((new CreditCalculator)->interest((int) $debt->installments->firstWhere('sequence', 4)->principal_before_cents, 12_000), (int) $debt->installments->firstWhere('sequence', 4)->interest_cents);
        $this->assertSame((int) $january->total_cents, (int) $january->planLine()->value('amount_cents'));
        $this->assertSame('2027-02-10', $debt->installments->sortBy('sequence')->last()->due_on->toDateString());
    }

    public function test_a_date_before_the_first_payment_reprices_the_whole_unpaid_schedule(): void
    {
        [$user, $debt] = $this->loan('2026-10-25');

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->set('conditionOn', '01.11.2026')
            ->set('rateEuribor', '0')
            ->set('rateFixed', '12')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh()->load('installments');
        $first = $debt->installments->firstWhere('sequence', 1);
        $calculator = new CreditCalculator;

        $this->assertSame('2026-11-10', $first->due_on->toDateString());
        $this->assertSame($this->blendedInterest(100_000, 6_000, 12_000, '2026-10-10', '2026-11-01', '2026-11-10'), (int) $first->interest_cents);
        $this->assertNotSame($calculator->interest(100_000, 12_000), (int) $first->interest_cents);
        $this->assertSame($calculator->annuity(100_000, 4, 12_000), (int) $first->principal_cents + (int) $first->interest_cents);
        $this->assertSame(4, $debt->installments->count());
        $this->assertSame(100_000, (int) $debt->installments->sum('principal_cents'));
        $this->assertSame('2026-11-01', $debt->rate_effective_on->toDateString());
    }

    public function test_a_future_date_keeps_daily_interest_on_the_old_rate_until_that_day(): void
    {
        [$user, $debt] = $this->dailyLoan('2026-11-15');

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->assertSee('С этой даты действуют новая ставка, плата и срок.')
            ->assertDontSee('дата внутри месяца их не делит')
            ->set('conditionOn', '18.11.2026')
            ->set('rateFixed', '24')
            ->call('saveConditions')
            ->assertHasNoErrors()
            ->assertSee('с 18/11/2026')
            ->assertSee('Проценты капают по новой ставке с 18/11/2026');

        $debt->refresh()->load('installments');
        $interest = app(DailyInterest::class);
        $today = $interest->position($debt, CarbonImmutable::parse('2026-11-15'));
        $before = $interest->position($debt->fresh(), CarbonImmutable::parse('2026-11-17'));
        $forecast = $interest->forecast($debt, CarbonImmutable::parse('2026-11-15'));

        $this->assertSame('2026-11-18', $debt->rate_started_on->toDateString());
        $this->assertSame(12_000, (int) $debt->prior_annual_rate_bps);
        $this->assertSame(24_000, (int) $debt->annual_rate_bps);
        $this->assertSame(10_000, $today['total']);
        $this->assertSame(10_006, $before['total']);
        $this->assertSame(27, $forecast[0]['interest_cents']);
        $this->assertSame((int) $debt->installments->firstWhere('sequence', 1)->total_cents, (int) $debt->installments()->where('sequence', 1)->value('total_cents'));

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->call('toggleConditions')
            ->set('conditionOn', '20.11.2026')
            ->set('feeMonthly', '1,00')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh();
        $this->assertSame('2026-11-20', $debt->rate_effective_on->toDateString());
        $this->assertSame('2026-11-18', $debt->rate_started_on->toDateString());
        $this->assertSame(27, app(DailyInterest::class)->forecast($debt, CarbonImmutable::parse('2026-11-15'))[0]['interest_cents']);

        app()->setLocale('lv');
        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->call('toggleConditions')
            ->assertSee('No šī datuma darbojas jaunā likme, maksa un termiņš.');
    }

    public function test_today_starts_the_new_daily_rate_on_that_day(): void
    {
        [$user, $debt] = $this->dailyLoan('2026-11-16');

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->assertSet('conditionOn', '2026-11-16')
            ->set('rateFixed', '24')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $position = app(DailyInterest::class)->position($debt->fresh(), CarbonImmutable::parse('2026-11-16'));

        $this->assertSame('2026-11-16', $debt->fresh()->rate_started_on->toDateString());
        $this->assertSame(10_007, $position['total']);
    }

    public function test_a_past_daily_date_reprices_days_that_are_not_yet_accrued(): void
    {
        [$user, $debt] = $this->dailyLoan('2026-11-17');

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->set('conditionOn', '16.11.2026')
            ->set('rateFixed', '24')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $position = app(DailyInterest::class)->position($debt->fresh(), CarbonImmutable::parse('2026-11-17'));

        $this->assertSame(10_014, $position['total']);
        $this->assertSame('2026-11-16', $debt->fresh()->rate_started_on->toDateString());
    }

    public function test_the_conditions_form_defaults_to_the_next_reset_date_and_speaks_latvian(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->call('openNew')
            ->call('chooseBank')
            ->set('newOrigin', 'running')
            ->set('newProduct', 'loan')
            ->set('newInterest', 'mixed')
            ->set('newAmount', '37 115,60')
            ->set('newDate', '2026-12-10')
            ->set('newEnd', '2042-11-12')
            ->set('newFixed', '2,38')
            ->set('newEuribor', '2,477')
            ->set('newTenor', '3')
            ->set('newCounterparty', 'Luminor')
            ->set('newContract', '2104/17H21-date')
            ->call('saveNew')
            ->assertHasNoErrors();

        $debt = Debt::query()->where('contract_number', '2104/17H21-date')->firstOrFail();

        $this->assertSame('2026-12-10', $debt->rate_reset_on->toDateString());

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->assertSet('conditionOn', '2026-11-15')
            ->set('conditionOn', '15.11.2026')
            ->set('rateEuribor', '2,794')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh()->load('installments');
        $december = $debt->installments->sortBy('sequence')->first();

        $this->assertSame($this->blendedInterest(3_711_560, 4_857, 5_174, '2026-11-10', '2026-11-15', '2026-12-10'), (int) $december->interest_cents);
        $this->assertNotSame(16_003, (int) $december->interest_cents);
        $this->assertSame('2026-11-15', $debt->rate_effective_on->toDateString());
        $this->assertSame('2042-11-10', $debt->installments->sortBy('sequence')->last()->due_on->toDateString());

        $this->withHeader('Accept-Language', 'lv')
            ->actingAs($user)
            ->get(route('debts.show', $debt))
            ->assertOk()
            ->assertSee('no 15/11/2026');

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->call('toggleConditions')
            ->assertSee('Nosacījumu maiņas datums');
    }

    public function test_correcting_a_dated_rate_keeps_the_rate_from_before_that_date(): void
    {
        [$user, $debt] = $this->loan('2026-11-20');
        $before = $this->snapshot($debt);
        $decemberBefore = (int) $debt->installments->firstWhere('sequence', 2)->interest_cents;

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->set('conditionOn', '18.11.2026')
            ->set('rateFixed', '5')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh()->load('installments');
        $december = $debt->installments->firstWhere('sequence', 2);
        $balance = (int) $december->principal_before_cents;

        $this->assertSame($this->blendedInterest($balance, 6_000, 5_000, '2026-11-10', '2026-11-18', '2026-12-10'), (int) $december->interest_cents);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->call('toggleConditions')
            ->set('conditionOn', '18.11.2026')
            ->set('rateFixed', '4')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh()->load('installments');
        $corrected = $debt->installments->firstWhere('sequence', 2);

        $this->assertSame($balance, (int) $corrected->principal_before_cents);
        $this->assertSame($this->blendedInterest($balance, 6_000, 4_000, '2026-11-10', '2026-11-18', '2026-12-10'), (int) $corrected->interest_cents);
        $this->assertNotSame($this->blendedInterest($balance, 5_000, 4_000, '2026-11-10', '2026-11-18', '2026-12-10'), (int) $corrected->interest_cents);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->call('toggleConditions')
            ->set('conditionOn', '18.11.2026')
            ->set('rateFixed', '6')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh()->load('installments');
        $restored = $debt->installments->firstWhere('sequence', 2);

        $this->assertSame(6_000, (int) $debt->annual_rate_bps);
        $this->assertSame($before['november_interest'], (int) $debt->installments->firstWhere('sequence', 1)->interest_cents);
        $this->assertSame($decemberBefore, (int) $restored->interest_cents);
        $this->assertSame($before['december_total'], (int) $restored->total_cents);
        $this->assertNotSame($this->blendedInterest($balance, 4_000, 6_000, '2026-11-10', '2026-11-18', '2026-12-10'), (int) $restored->interest_cents);
    }

    public function test_a_luminor_reset_inside_the_period_splits_interest_by_the_change_date(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2027-01-20 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $credit = $household->categories()->where('name', 'Кредит')->firstOrFail();
        $book = app(DebtBook::class);
        $debt = $book->place(
            $household,
            $credit,
            'Luminor Bank',
            '2104/17H21-split',
            null,
            4_857,
            [
                ['sequence' => 1, 'due_on' => '2027-01-15', 'principal_before_cents' => 3_699_100, 'principal_cents' => 12_514, 'interest_cents' => 15_949, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 28_463],
                ['sequence' => 2, 'due_on' => '2027-02-15', 'principal_before_cents' => 3_686_586, 'principal_cents' => 12_568, 'interest_cents' => 15_895, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 28_463],
                ['sequence' => 3, 'due_on' => '2027-03-15', 'principal_before_cents' => 3_674_018, 'principal_cents' => 12_622, 'interest_cents' => 15_841, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 28_463],
                ['sequence' => 4, 'due_on' => '2027-04-15', 'principal_before_cents' => 3_661_396, 'principal_cents' => 3_661_396, 'interest_cents' => 14_819, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 3_676_215],
            ],
            DebtDirection::Borrow,
            2_380,
            2_477,
            'fixed',
        );
        $januaryTotal = (int) $debt->installments->firstWhere('sequence', 1)->total_cents;

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->assertSee('Платежи раньше этой даты не меняются. Новые условия начинаются в эту дату.')
            ->set('conditionOn', '10.02.2027')
            ->set('rateEuribor', '2,794')
            ->call('saveConditions')
            ->assertHasNoErrors()
            ->assertSee('с 10/02/2027')
            ->assertSee('Проценты по новой ставке с 10/02/2027');

        $debt->refresh()->load('installments');
        $january = $debt->installments->firstWhere('sequence', 1);
        $february = $debt->installments->firstWhere('sequence', 2);
        $march = $debt->installments->firstWhere('sequence', 3);
        $oldDays = 25;
        $newDays = 6;
        $expected = (int) round(3_686_586 * 4_857 * $oldDays / 36_000_000) + (int) round(3_686_586 * 5_174 * $newDays / 36_000_000);
        $calculator = new CreditCalculator;

        $this->assertSame($januaryTotal, (int) $january->total_cents);
        $this->assertSame(15_949, (int) $january->interest_cents);
        $this->assertSame($expected, (int) $february->interest_cents);
        $this->assertNotSame($calculator->interest(3_686_586, 5_174), (int) $february->interest_cents);
        $this->assertSame($calculator->interest((int) $march->principal_before_cents, 5_174), (int) $march->interest_cents);
        $this->assertSame((int) $february->principal_before_cents - (int) $february->principal_cents, (int) $march->principal_before_cents);
        $this->assertSame('2027-04-15', $debt->installments->sortBy('sequence')->last()->due_on->toDateString());
        $this->assertSame(4, $debt->installments->count());
        $this->assertSame('2027-02-10', $debt->rate_effective_on->toDateString());
    }

    private function blendedInterest(int $balance, int $oldRate, int $newRate, string $start, string $change, string $due): int
    {
        $startOn = CarbonImmutable::parse($start);
        $changeOn = CarbonImmutable::parse($change);
        $dueOn = CarbonImmutable::parse($due);
        $oldDays = (int) $startOn->diff($changeOn)->days;
        $newDays = (int) $changeOn->diff($dueOn)->days + 1;

        return (int) round($balance * $oldRate * max(0, $oldDays - 1) / 36_000_000)
            + (int) round($balance * $newRate * $newDays / 36_000_000);
    }

    /**
     * @return array{0: User, 1: Debt}
     */
    private function loan(string $today): array
    {
        $this->seed(DemoBudgetSeeder::class);
        $this->travelTo(CarbonImmutable::parse($today.' 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $credit = $household->categories()->where('name', 'Кредит')->firstOrFail();
        $book = app(DebtBook::class);
        $rows = $book->draft(100_000, 'parts', 4, CarbonImmutable::parse('2026-11-10'), 6_000, CarbonImmutable::parse($today));
        $debt = $book->place($household, $credit, 'Срок', 'DATE-1', null, 6_000, $rows, DebtDirection::Borrow, 6_000, 0, 'fixed');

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
        $debt = $book->place($household, $credit, 'Дни', 'DAY-DATE', null, 12_000, $rows, DebtDirection::Borrow, 12_000, 0, 'revolving');
        $debt->update([
            'interest_mode' => InterestMode::Daily,
            'principal_cents' => 10_000,
            'accrued_cents' => 0,
            'interest_through' => '2026-11-15',
        ]);

        return [$user, $debt->fresh(['installments'])];
    }

    /**
     * @return array{november_interest: int, december_total: int}
     */
    private function snapshot(Debt $debt): array
    {
        $debt->load('installments');

        return [
            'november_interest' => (int) $debt->installments->firstWhere('sequence', 1)->interest_cents,
            'december_total' => (int) $debt->installments->firstWhere('sequence', 2)->total_cents,
        ];
    }
}
