<?php

namespace Tests\Feature;

use App\Livewire\Budget\Debts;
use App\Models\Debt;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DebtCalculatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_calculator_is_marked_as_an_unsaved_quote(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        $this->actingAs($user)
            ->get(route('debts'))
            ->assertOk()
            ->assertSee('Кредитный калькулятор')
            ->assertSee('Информационный расчёт, ничего не сохраняется')
            ->assertSee('Новый договор')
            ->assertSee('Лизинг')
            ->assertDontSee('Создать долг с этими условиями');

        $this->actingAs($user)
            ->withHeader('Accept-Language', 'lv')
            ->get(route('debts'))
            ->assertOk()
            ->assertSee('Kredīta kalkulators', false)
            ->assertSee('Informatīvs aprēķins, nekas netiek saglabāts', false);
    }

    public function test_a_loan_quote_matches_the_schedule_created_for_the_same_terms(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-25 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->call('openNew')
            ->call('chooseBank')
            ->set('newOrigin', 'new')
            ->set('newProduct', 'loan')
            ->set('newInterest', 'fixed')
            ->set('newAmount', '10 000,00')
            ->set('newMonths', '12')
            ->set('newDate', '15.11.2026')
            ->set('newFixed', '12,90')
            ->set('newMonthlyFee', '5,00')
            ->set('newIssuanceFee', '25,00')
            ->set('newCounterparty', 'Калькулятор кредита')
            ->call('saveNew')
            ->assertHasNoErrors();

        $debt = Debt::query()->where('counterparty', 'Калькулятор кредита')->firstOrFail();
        $rows = $debt->installments()->orderBy('sequence')->get();
        $total = (int) $rows->sum('total_cents');
        $first = (int) $rows->first()->total_cents;
        $last = (int) $rows->last()->total_cents;

        $this->assertSame(12, $rows->count());

        $calculator = Livewire::actingAs($user)
            ->test(Debts::class)
            ->set('calcOrigin', 'new')
            ->set('calcProduct', 'loan')
            ->set('calcInterest', 'fixed')
            ->set('calcAmount', '10 000,00')
            ->set('calcMonths', '12')
            ->set('calcDate', '15.11.2026')
            ->set('calcFixed', '12,90')
            ->set('calcMonthlyFee', '5,00')
            ->set('calcIssuanceFee', '25,00')
            ->assertSee(Money::format($first))
            ->assertSee(Money::format($total))
            ->assertSee(Money::format($total - 1_000_000))
            ->assertSee('15.11.2026')
            ->assertSee(Money::format((int) $rows->first()->principal_cents))
            ->assertSee('Создать долг с этими условиями');

        if ($last !== $first) {
            $calculator->assertSee(Money::format($last));
        }
    }

    public function test_a_leasing_quote_matches_the_schedule_created_for_the_same_terms(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-25 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->call('openNew')
            ->call('chooseBank')
            ->set('newOrigin', 'new')
            ->set('newProduct', 'leasing')
            ->set('newInterest', 'mixed')
            ->set('newAmount', '18 400,00')
            ->set('newMonths', '24')
            ->set('newDate', '10.11.2026')
            ->set('newFixed', '3,20')
            ->set('newEuribor', '2,100')
            ->set('newTenor', '6')
            ->set('newResidual', '4 000,00')
            ->set('newMonthlyFee', '8,50')
            ->set('newIssuanceFee', '40,00')
            ->set('newCounterparty', 'Калькулятор лизинга')
            ->call('saveNew')
            ->assertHasNoErrors();

        $debt = Debt::query()->where('counterparty', 'Калькулятор лизинга')->firstOrFail();
        $rows = $debt->installments()->reorder()->orderBy('sequence')->get();
        $total = (int) $rows->sum('total_cents');
        $first = (int) $rows->first()->total_cents;
        $last = (int) $rows->last()->total_cents;

        $this->assertSame(25, $rows->count());
        $this->assertSame(400_850, $last);

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->set('calcOrigin', 'new')
            ->set('calcProduct', 'leasing')
            ->set('calcInterest', 'mixed')
            ->set('calcAmount', '18 400,00')
            ->set('calcMonths', '24')
            ->set('calcDate', '10.11.2026')
            ->set('calcFixed', '3,20')
            ->set('calcEuribor', '2,100')
            ->set('calcTenor', '6')
            ->set('calcResidual', '4 000,00')
            ->set('calcMonthlyFee', '8,50')
            ->set('calcIssuanceFee', '40,00')
            ->assertSee(Money::format($first))
            ->assertSee(Money::format($last))
            ->assertSee(Money::format($total))
            ->assertSee(Money::format($total - 1_840_000))
            ->assertSee('10.11.2026')
            ->assertSee(Money::format((int) $rows->first()->principal_cents));
    }

    public function test_a_running_mortgage_quote_matches_the_created_payment(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-25 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->set('calcOrigin', 'running')
            ->set('calcProduct', 'loan')
            ->set('calcInterest', 'mixed')
            ->set('calcAmount', '37 243,29')
            ->set('calcDate', '10.11.2026')
            ->set('calcEnd', '12.11.2042')
            ->set('calcFixed', '2,38')
            ->set('calcEuribor', '2,477')
            ->set('calcTenor', '3')
            ->assertSee('278,43 €')
            ->assertSee('193');
    }

    public function test_create_debt_from_the_calculator_fills_the_form_and_saves_nothing(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-25 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $before = Debt::query()->count();

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->set('calcOrigin', 'new')
            ->set('calcProduct', 'leasing')
            ->set('calcInterest', 'fixed')
            ->set('calcAmount', '8 000,00')
            ->set('calcMonths', '18')
            ->set('calcDate', '20.11.2026')
            ->set('calcFixed', '4,10')
            ->set('calcResidual', '1 500,00')
            ->set('calcMonthlyFee', '6,00')
            ->set('calcIssuanceFee', '15,00')
            ->call('createDebtFromCalculator')
            ->assertSet('showNew', true)
            ->assertSet('newKind', 'bank')
            ->assertSet('newProduct', 'leasing')
            ->assertSet('newAmount', '8 000,00')
            ->assertSet('newMonths', '18')
            ->assertSet('newDate', '20.11.2026')
            ->assertSet('newFixed', '4,10')
            ->assertSet('newResidual', '1 500,00')
            ->assertSet('newMonthlyFee', '6,00')
            ->assertSet('newIssuanceFee', '15,00')
            ->assertSet('newCounterparty', '')
            ->assertSee('Новый долг')
            ->assertSee('Банк / лизинг');

        $this->assertSame($before, Debt::query()->count());
    }

    public function test_a_malformed_calculator_date_is_not_quoted_or_offered_for_creation(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-25 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->set('calcAmount', '10 000,00')
            ->set('calcMonths', '12')
            ->set('calcDate', '31.02.2026')
            ->assertSee('Дата выглядит неверно.')
            ->assertDontSee('Создать долг с этими условиями')
            ->call('createDebtFromCalculator')
            ->assertSet('showNew', false);
    }

    public function test_a_calculator_date_before_the_current_period_is_not_quoted(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-25 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->set('calcAmount', '10 000,00')
            ->set('calcMonths', '12')
            ->set('calcDate', '15.09.2026')
            ->assertSee('Дата в прошлом месяце недоступна.')
            ->assertDontSee('Создать долг с этими условиями')
            ->call('createDebtFromCalculator')
            ->assertSet('showNew', false);
    }

    public function test_an_empty_calculator_date_still_quotes_the_payment(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-25 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->set('calcAmount', '10 000,00')
            ->set('calcMonths', '12')
            ->assertSee('Создать долг с этими условиями')
            ->assertSee('дата не указана');
    }

    public function test_a_buyout_that_is_not_smaller_than_the_amount_is_not_quoted(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->set('calcProduct', 'leasing')
            ->set('calcAmount', '5 000,00')
            ->set('calcMonths', '12')
            ->set('calcResidual', '5 000,00')
            ->assertSee('Выкуп должен быть меньше суммы долга.')
            ->assertDontSee('Создать долг с этими условиями');
    }
}
