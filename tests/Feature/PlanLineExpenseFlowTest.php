<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Livewire\Budget\Dashboard;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budget\PeriodGenerator;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PlanLineExpenseFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_opening_an_expense_plan_line_preselects_the_last_operating_account_and_shows_note_and_receipt(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $food = $household->categories()->where('name', 'Питание')->firstOrFail();
        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::now($household->timezone));
        $line = $period->planLines()->where('title', 'Продукты домой')->firstOrFail();
        $debit = $household->accounts()->where('name', 'Luminor Debet')->firstOrFail();
        $savings = $household->accounts()->create([
            'name' => 'Копилка',
            'kind' => 'bank',
            'role' => AccountRole::Savings,
            'balance_cents' => 5000,
            'sort' => 40,
        ]);

        app(PeriodGenerator::class)->record(
            $household,
            $food,
            CashflowType::Expense,
            450,
            CarbonImmutable::parse('2026-10-17'),
            'кофе',
            $line,
            $user->id,
            $debit,
        );

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->assertSet('operationAccountId', $debit->id)
            ->assertSet('operationAmount', '4,50')
            ->assertSet('operationDate', '2026-10-18')
            ->assertSee('с Luminor Debet')
            ->assertSee('сегодня, 18/10/2026')
            ->assertDontSee('Подробнее')
            ->assertSee('Добавить')
            ->assertSeeHtml('placeholder="')
            ->assertDontSee('data-date-field', false)
            ->assertSee('Например, поездка')
            ->assertSee('Чек')
            ->assertDontSeeHtml('<option value="'.$savings->id.'">Копилка</option>')
            ->assertSeeHtml('data-focus-fields');
    }

    public function test_plan_line_without_a_previous_expense_keeps_the_account_empty_when_several_operating_accounts_exist(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::now($household->timezone));
        $line = $period->planLines()->where('title', 'Tet')->firstOrFail();

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->assertSet('operationAccountId', null)
            ->assertSee('Выберите счёт')
            ->assertSeeHtml('placeholder="12,49"');
    }

    public function test_recording_on_a_plan_line_keeps_the_remainder_hint_and_saves_with_the_preselected_account(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $food = $household->categories()->where('name', 'Питание')->firstOrFail();
        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::now($household->timezone));
        $line = $period->planLines()->where('title', 'Продукты домой')->firstOrFail();
        $cash = $household->accounts()->where('name', 'Наличные')->firstOrFail();

        app(PeriodGenerator::class)->record(
            $household,
            $food,
            CashflowType::Expense,
            200,
            CarbonImmutable::parse('2026-10-16'),
            null,
            $line,
            $user->id,
            $cash,
        );

        $before = Transaction::query()->where('household_id', $household->id)->count();

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->assertSet('operationAccountId', $cash->id)
            ->assertSet('operationAmount', '2,00')
            ->set('operationAmount', '3,20')
            ->call('addOperation')
            ->assertHasNoErrors()
            ->assertSet('detailLineId', null);

        $this->assertSame($before + 1, Transaction::query()->where('household_id', $household->id)->count());
        $saved = Transaction::query()->where('household_id', $household->id)->latest('id')->firstOrFail();
        $this->assertSame(320, (int) $saved->amount_cents);
        $this->assertSame($cash->id, (int) $saved->account_id);
        $this->assertSame($line->id, (int) $saved->plan_line_id);
        $this->assertSame('2026-10-18', $saved->occurred_on->toDateString());
    }

    public function test_tapping_the_plan_line_date_reveals_the_date_field(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::now($household->timezone));
        $line = $period->planLines()->where('title', 'Tet')->firstOrFail();

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->assertSee('Например, поездка')
            ->assertSee('Чек')
            ->assertDontSee('Подробнее')
            ->call('revealOperationDate')
            ->assertSee('data-date-field', false)
            ->assertDontSee('сегодня, 18/10/2026');
    }

    public function test_income_plan_line_keeps_the_full_form(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::now($household->timezone));
        $line = $period->planLines()->where('title', 'Аванс')->firstOrFail();

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->assertSee('data-date-field', false)
            ->assertSee('Например, поездка')
            ->assertDontSee('сегодня, 18/10/2026')
            ->assertDontSee('Подробнее');
    }

    public function test_short_plan_line_labels_are_latvian_when_the_browser_asks_for_latvian(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $food = $household->categories()->where('name', 'Питание')->firstOrFail();
        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::now($household->timezone));
        $line = $period->planLines()->where('title', 'Продукты домой')->firstOrFail();
        $cash = $household->accounts()->where('name', 'Наличные')->firstOrFail();

        app(PeriodGenerator::class)->record(
            $household,
            $food,
            CashflowType::Expense,
            450,
            CarbonImmutable::parse('2026-10-17'),
            null,
            $line,
            $user->id,
            $cash,
        );

        app()->setLocale('lv');

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->assertSee('šodien, 18/10/2026', false)
            ->assertSee('no Наличные', false)
            ->assertSee('Piezīme', false)
            ->assertSee('Čeks', false)
            ->assertDontSeeHtml('>Vairāk<')
            ->assertDontSee('сегодня, 18/10/2026', false)
            ->assertDontSee('Подробнее');
    }

    public function test_opening_a_plan_line_fills_the_category_last_payment_without_saving(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $food = $household->categories()->where('name', 'Питание')->firstOrFail();
        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::now($household->timezone));
        $line = $period->planLines()->where('title', 'Продукты домой')->firstOrFail();
        $cash = $household->accounts()->where('name', 'Наличные')->firstOrFail();
        $debit = $household->accounts()->where('name', 'Luminor Debet')->firstOrFail();

        app(PeriodGenerator::class)->record(
            $household,
            $food,
            CashflowType::Expense,
            4999,
            CarbonImmutable::parse('2026-10-16'),
            null,
            $line,
            $user->id,
            $cash,
        );
        app(PeriodGenerator::class)->record(
            $household,
            $food,
            CashflowType::Expense,
            449,
            CarbonImmutable::parse('2026-10-17'),
            null,
            $line,
            $user->id,
            $debit,
        );

        $before = Transaction::query()->where('household_id', $household->id)->count();

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->assertSet('operationAmount', '4,49')
            ->assertSet('operationAccountId', $debit->id)
            ->assertSet('operationDate', '2026-10-18')
            ->call('cancelOperation');

        $this->assertSame($before, Transaction::query()->where('household_id', $household->id)->count());
    }

    public function test_opening_a_credit_plan_line_does_not_fill_the_last_payment(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $credit = $household->categories()->where('name', 'Кредит')->firstOrFail();
        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::now($household->timezone));
        $line = app(PeriodGenerator::class)->addPlanLine($period, $credit, 'Платеж', 3000);
        $cash = $household->accounts()->where('name', 'Наличные')->firstOrFail();

        app(PeriodGenerator::class)->record(
            $household,
            $credit,
            CashflowType::Expense,
            3000,
            CarbonImmutable::parse('2026-10-17'),
            null,
            $line,
            $user->id,
            $cash,
        );

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->assertSet('operationAmount', '')
            ->assertSet('operationAccountId', $cash->id);
    }
}
