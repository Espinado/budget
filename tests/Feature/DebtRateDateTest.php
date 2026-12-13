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
            ->assertSet('conditionOn', '20.11.2026')
            ->set('conditionOn', '18.11.2026')
            ->set('rateFixed', '12')
            ->call('saveConditions')
            ->assertHasNoErrors()
            ->assertSee('с 18.11.2026')
            ->assertSee('Ставка сохранена');

        $debt->refresh()->load('installments');
        $calculator = new CreditCalculator;

        $this->assertSame('2026-11-18', $debt->rate_effective_on->toDateString());
        $this->assertSame(12_000, (int) $debt->annual_rate_bps);
        $this->assertSame($before['november_interest'], (int) $debt->installments->firstWhere('sequence', 1)->interest_cents);
        $this->assertSame($calculator->interest((int) $debt->installments->firstWhere('sequence', 2)->principal_before_cents, 12_000), (int) $debt->installments->firstWhere('sequence', 2)->interest_cents);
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
            ->assertSet('conditionOn', '25.10.2026')
            ->set('rateFixed', '12')
            ->call('saveConditions')
            ->assertHasNoErrors()
            ->assertSee('Ближайший платёж пересчитан')
            ->assertSee('с 25.10.2026');

        $debt->refresh()->load('installments');
        $november = $debt->installments->firstWhere('sequence', 1);

        $this->assertSame('2026-10-25', $debt->rate_effective_on->toDateString());
        $this->assertSame((new CreditCalculator)->interest(100_000, 12_000), (int) $november->interest_cents);
        $this->assertNotSame($novemberBefore, (int) $november->total_cents);
        $this->assertSame(4, $debt->installments->count());
    }

    public function test_a_mid_period_date_keeps_monthly_interest_on_the_payment_before_it(): void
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
            ->assertSee('Платежи раньше этой даты остаются');

        $debt->refresh()->load('installments');
        $november->refresh();
        $december = $debt->installments->firstWhere('sequence', 2);
        $calculator = new CreditCalculator;
        $split = (int) round(100_000 * 6_000 * 10 / 36_000_000) + (int) round(100_000 * 12_000 * 20 / 36_000_000);

        $this->assertSame($novemberInterest, (int) $november->interest_cents);
        $this->assertSame($novemberTotal, (int) $november->total_cents);
        $this->assertNotSame($split, (int) $november->interest_cents);
        $this->assertSame($calculator->interest((int) $december->principal_before_cents, 12_000), (int) $december->interest_cents);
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
            ->assertSee('с 15.12.2026');

        $debt->refresh()->load('installments');
        $november = $debt->installments->firstWhere('sequence', 1);
        $december = $debt->installments->firstWhere('sequence', 2);

        $january = $debt->installments->firstWhere('sequence', 3);

        $this->assertSame($novemberTotal, (int) $november->total_cents);
        $this->assertSame($decemberBefore, (int) $december->total_cents);
        $this->assertSame(0, (int) $december->fee_cents);
        $this->assertSame(200, (int) $january->fee_cents);
        $this->assertSame((new CreditCalculator)->interest((int) $january->principal_before_cents, 12_000), (int) $january->interest_cents);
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
        $this->assertSame($calculator->interest(100_000, 12_000), (int) $first->interest_cents);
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
            ->assertSee('С этой даты проценты капают по новой ставке')
            ->assertDontSee('дата внутри месяца их не делит')
            ->set('conditionOn', '18.11.2026')
            ->set('rateFixed', '24')
            ->call('saveConditions')
            ->assertHasNoErrors()
            ->assertSee('с 18.11.2026')
            ->assertSee('Проценты капают по новой ставке с 18.11.2026');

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
            ->assertSee('No šī datuma procenti aug pēc jaunās likmes');
    }

    public function test_today_starts_the_new_daily_rate_on_that_day(): void
    {
        [$user, $debt] = $this->dailyLoan('2026-11-16');

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->assertSet('conditionOn', '16.11.2026')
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
            ->assertSet('conditionOn', '10.12.2026')
            ->set('conditionOn', '15.11.2026')
            ->set('rateEuribor', '2,794')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh()->load('installments');
        $december = $debt->installments->sortBy('sequence')->first();

        $this->assertSame(28_463, (int) $december->total_cents);
        $this->assertSame('2026-11-15', $debt->rate_effective_on->toDateString());
        $this->assertSame('2042-11-10', $debt->installments->sortBy('sequence')->last()->due_on->toDateString());

        $this->withHeader('Accept-Language', 'lv')
            ->actingAs($user)
            ->get(route('debts.show', $debt))
            ->assertOk()
            ->assertSee('no 15.11.2026');

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->call('toggleConditions')
            ->assertSee('Nosacījumu maiņas datums');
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
