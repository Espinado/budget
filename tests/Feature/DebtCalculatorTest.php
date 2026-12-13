<?php

namespace Tests\Feature;

use App\Enums\CashflowType;
use App\Livewire\Budget\Debts;
use App\Models\Debt;
use App\Models\User;
use App\Services\Budget\PeriodGenerator;
use App\Services\Budget\Solvency;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DebtCalculatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_calculator_is_an_offer_quote_without_an_existing_contract(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        $this->actingAs($user)
            ->get(route('debts'))
            ->assertOk()
            ->assertSee('Кредитный калькулятор')
            ->assertSee('Информационный расчёт, ничего не сохраняется')
            ->assertSee('Цена')
            ->assertSee('Первоначальный взнос')
            ->assertSee('Лизинг')
            ->assertSee('Разовая комиссия')
            ->assertSee('Комиссия входит в сумму кредита')
            ->assertDontSee('Новый договор')
            ->assertDontSee('Существующий договор')
            ->assertDontSee('Сколько осталось основной суммы')
            ->assertDontSee('Дата следующего платежа')
            ->assertDontSee('Дата окончания из банка')
            ->assertDontSee('Дата первого платежа')
            ->assertDontSee('Создать долг с этими условиями')
            ->assertDontSee('Эффективная нагрузка')
            ->assertDontSee('Запас под новый платёж');

        $this->actingAs($user)
            ->withHeader('Accept-Language', 'lv')
            ->get(route('debts'))
            ->assertOk()
            ->assertSee('Kredīta kalkulators', false)
            ->assertSee('Informatīvs aprēķins, nekas netiek saglabāts', false)
            ->assertSee('Pirmā iemaksa', false)
            ->assertSee('Komisija ietilpst kredīta summā', false)
            ->assertDontSee('Esošs līgums', false)
            ->assertDontSee('Faktiskā slodze', false)
            ->assertDontSee('Rezerve jaunam maksājumam', false);
    }

    public function test_a_loan_quote_matches_the_schedule_created_for_the_same_financed_amount(): void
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
            ->set('newFixed', '12,90')
            ->set('newMonthlyFee', '5,00')
            ->set('newIssuanceFee', '25,00')
            ->set('newCounterparty', 'Калькулятор кредита')
            ->call('saveNew')
            ->assertHasNoErrors();

        $debt = Debt::query()->where('counterparty', 'Калькулятор кредита')->firstOrFail();
        $rows = $debt->installments()->orderBy('sequence')->get();
        $scheduleTotal = (int) $rows->sum('total_cents');
        $first = (int) $rows->first()->total_cents;
        $burden = $first - (int) $rows->first()->other_cents;
        $last = (int) $rows->last()->total_cents;

        $this->assertSame(12, $rows->count());

        $calculator = Livewire::actingAs($user)
            ->test(Debts::class)
            ->set('calcProduct', 'loan')
            ->set('calcInterest', 'fixed')
            ->set('calcAmount', '10 000,00')
            ->set('calcMonths', '12')
            ->set('calcFixed', '12,90')
            ->set('calcMonthlyFee', '5,00')
            ->set('calcIssuanceFee', '25,00')
            ->assertSee(Money::format($burden))
            ->assertSee(Money::format($first))
            ->assertSee(Money::format($scheduleTotal))
            ->assertSee(Money::format($scheduleTotal - 1_000_000))
            ->assertDontSee('Эффективная нагрузка')
            ->assertSee('Годовая ставка с комиссиями (GPL): 15,43%')
            ->assertSee('Платёж');

        app()->setLocale('lv');

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->set('calcProduct', 'loan')
            ->set('calcInterest', 'fixed')
            ->set('calcAmount', '10 000,00')
            ->set('calcMonths', '12')
            ->set('calcFixed', '12,90')
            ->set('calcMonthlyFee', '5,00')
            ->set('calcIssuanceFee', '25,00')
            ->assertSee('Gada procentu likme ar komisijām (GPL): 15,43%');

        app()->setLocale('ru');

        $calculator
            ->assertSee(Money::format((int) $rows->first()->principal_cents))
            ->assertSee('Создать долг с этими условиями')
            ->assertDontSee('15.11.2026');

        if ($last !== $burden) {
            $calculator->assertSee(Money::format($last));
        }
    }

    public function test_a_down_payment_finances_the_price_minus_the_down_payment(): void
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
            ->set('newFixed', '12,90')
            ->set('newCounterparty', 'Калькулятор взноса')
            ->call('saveNew')
            ->assertHasNoErrors();

        $rows = Debt::query()->where('counterparty', 'Калькулятор взноса')->firstOrFail()
            ->installments()->orderBy('sequence')->get();
        $scheduleTotal = (int) $rows->sum('total_cents');
        $burden = (int) $rows->first()->total_cents - (int) $rows->first()->other_cents;

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->set('calcAmount', '12 000,00')
            ->set('calcDown', '2 000,00')
            ->set('calcMonths', '12')
            ->set('calcInterest', 'fixed')
            ->set('calcFixed', '12,90')
            ->assertSee('10 000,00 €')
            ->assertSee(Money::format($burden))
            ->assertSee(Money::format($scheduleTotal + 200_000))
            ->assertSee(Money::format($scheduleTotal - 1_000_000));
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
        $scheduleTotal = (int) $rows->sum('total_cents');
        $first = (int) $rows->first()->total_cents;
        $burden = $first - (int) $rows->first()->other_cents;
        $last = (int) $rows->last()->total_cents;

        $this->assertSame(25, $rows->count());
        $this->assertSame(400_850, $last);

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->set('calcProduct', 'leasing')
            ->set('calcInterest', 'mixed')
            ->set('calcAmount', '18 400,00')
            ->set('calcMonths', '24')
            ->set('calcFixed', '3,20')
            ->set('calcEuribor', '2,100')
            ->set('calcTenor', '6')
            ->set('calcResidual', '4 000,00')
            ->set('calcMonthlyFee', '8,50')
            ->set('calcIssuanceFee', '40,00')
            ->assertSee(Money::format($burden))
            ->assertSee(Money::format($first))
            ->assertSee(Money::format($last))
            ->assertSee(Money::format($scheduleTotal))
            ->assertSee(Money::format($scheduleTotal - 1_840_000))
            ->assertSee(Money::format((int) $rows->first()->principal_cents));
    }

    public function test_create_debt_from_the_calculator_fills_the_financed_amount_and_saves_nothing(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $before = Debt::query()->count();

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->set('calcProduct', 'leasing')
            ->set('calcInterest', 'fixed')
            ->set('calcAmount', '9 000,00')
            ->set('calcDown', '1 000,00')
            ->set('calcMonths', '18')
            ->set('calcFixed', '4,10')
            ->set('calcResidual', '1 500,00')
            ->set('calcMonthlyFee', '6,00')
            ->set('calcIssuanceFee', '15,00')
            ->call('createDebtFromCalculator')
            ->assertSet('showNew', true)
            ->assertSet('newKind', 'bank')
            ->assertSet('newOrigin', 'new')
            ->assertSet('newProduct', 'leasing')
            ->assertSet('newAmount', '8000,00')
            ->assertSet('newMonths', '18')
            ->assertSet('newDate', '')
            ->assertSet('newFixed', '4,10')
            ->assertSet('newResidual', '1 500,00')
            ->assertSet('newMonthlyFee', '6,00')
            ->assertSet('newIssuanceFee', '15,00')
            ->assertSet('newCounterparty', '')
            ->assertSee('Новый долг')
            ->assertSee('Банк / лизинг');

        $this->assertSame($before, Debt::query()->count());
    }

    public function test_a_capitalized_longo_fee_quotes_the_financed_payment_and_the_charge_rate(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->set('calcProduct', 'loan')
            ->set('calcInterest', 'fixed')
            ->set('calcAmount', '12 500,00')
            ->set('calcDown', '0')
            ->set('calcMonths', '84')
            ->set('calcFixed', '6,90')
            ->set('calcIssuanceFee', '937,50')
            ->assertSee('12 500,00 €')
            ->assertSee('188,05 €')
            ->set('calcFeeInLoan', true)
            ->assertSee('13 437,50 €')
            ->assertSee('202,15 €')
            ->assertSee('Годовая ставка с комиссиями (GPL): 9,56%')
            ->assertSee('16 980,81 €')
            ->assertSee('4 480,81 €');

        app()->setLocale('lv');

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->set('calcProduct', 'loan')
            ->set('calcInterest', 'fixed')
            ->set('calcAmount', '12 500,00')
            ->set('calcMonths', '84')
            ->set('calcFixed', '6,90')
            ->set('calcIssuanceFee', '937,50')
            ->set('calcFeeInLoan', true)
            ->assertSee('Gada procentu likme ar komisijām (GPL): 9,56%');

        app()->setLocale('ru');
    }

    public function test_create_debt_from_a_capitalized_fee_fills_the_financed_amount_and_clears_the_issuance_fee(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $before = Debt::query()->count();

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->set('calcProduct', 'loan')
            ->set('calcInterest', 'fixed')
            ->set('calcAmount', '12 500,00')
            ->set('calcDown', '0')
            ->set('calcMonths', '84')
            ->set('calcFixed', '6,90')
            ->set('calcIssuanceFee', '937,50')
            ->set('calcFeeInLoan', true)
            ->call('createDebtFromCalculator')
            ->assertSet('showNew', true)
            ->assertSet('newAmount', '13437,50')
            ->assertSet('newIssuanceFee', '')
            ->assertSet('newMonths', '84')
            ->assertSet('newFixed', '6,90');

        $this->assertSame($before, Debt::query()->count());
    }

    public function test_a_quote_does_not_need_a_start_date(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->set('calcAmount', '10 000,00')
            ->set('calcMonths', '12')
            ->assertSee('Создать долг с этими условиями')
            ->assertDontSee('Эффективная нагрузка')
            ->assertDontSee('Дата выглядит неверно.')
            ->assertDontSee('Дата в прошлом месяце недоступна.');
    }

    public function test_a_down_payment_that_is_not_smaller_than_the_price_is_not_quoted(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->set('calcAmount', '5 000,00')
            ->set('calcDown', '5 000,00')
            ->set('calcMonths', '12')
            ->assertSee('Первоначальный взнос должен быть меньше цены.')
            ->assertDontSee('Создать долг с этими условиями')
            ->call('createDebtFromCalculator')
            ->assertSet('showNew', false);
    }

    public function test_a_buyout_that_is_not_smaller_than_the_financed_amount_is_not_quoted(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->set('calcProduct', 'leasing')
            ->set('calcAmount', '6 000,00')
            ->set('calcDown', '1 000,00')
            ->set('calcMonths', '12')
            ->set('calcResidual', '5 000,00')
            ->assertSee('Выкуп должен быть меньше финансируемой суммы.')
            ->assertDontSee('Создать долг с этими условиями');
    }

    public function test_a_ready_quote_shows_whether_the_payment_fits_the_existing_reserve(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $income = $household->categories()->where('name', 'Доход')->firstOrFail();
        $cash = $household->accounts()->where('name', 'Наличные')->firstOrFail();
        $periods = app(PeriodGenerator::class);
        $periods->record($household, $income, CashflowType::Income, 200_000, CarbonImmutable::parse('2026-09-10'), null, null, $user->id, $cash);
        $periods->record($household, $income, CashflowType::Income, 99_999, CarbonImmutable::parse('2026-10-05'), null, null, $user->id, $cash);

        $quote = Livewire::actingAs($user)
            ->test(Debts::class)
            ->set('calcAmount', '10 000,00')
            ->set('calcMonths', '12');
        $payment = (int) $quote->instance()->calculatorQuote()['burden_cents'];
        $solvency = app(Solvency::class)->assess($household, $payment);
        $room = $solvency['room_cents'];
        $this->assertNotNull($room);
        $this->assertNotNull($solvency['fits']);

        $quote
            ->assertDontSee('Запас под новый платёж')
            ->assertDontSee('Эффективная нагрузка')
            ->assertSee($solvency['fits'] ? 'Платёж укладывается в запас после кредитов: да.' : 'Платёж укладывается в запас после кредитов: нет.');

        if ($solvency['fits']) {
            $quote->assertSee('После этого платежа в запасе после кредитов останется '.Money::format($room - $payment).' в месяц.');
        } else {
            $quote->assertSee('После этого платежа в запасе после кредитов не останется свободных денег в месяц.');
        }
    }
}
