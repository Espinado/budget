<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Enums\DebtDirection;
use App\Enums\DebtKind;
use App\Livewire\Budget\Dashboard;
use App\Models\Category;
use App\Models\Debt;
use App\Models\DebtInstallment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budget\PeriodGenerator;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class QuickExpenseFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_opening_expense_preselects_the_last_operating_account_and_hides_extra_fields(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $food = $household->categories()->where('name', 'Питание')->firstOrFail();
        $cash = $household->accounts()->where('name', 'Наличные')->firstOrFail();
        $debit = $household->accounts()->where('name', 'Luminor Debet')->firstOrFail();

        app(PeriodGenerator::class)->record(
            $household,
            $food,
            CashflowType::Expense,
            450,
            CarbonImmutable::parse('2026-10-17'),
            'кофе',
            null,
            $user->id,
            $debit,
        );

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('openQuick', 'expense')
            ->assertSet('quickAccountId', $debit->id)
            ->assertSet('quickCategoryId', null)
            ->assertSet('quickAmount', '')
            ->assertSet('quickDate', '2026-10-18')
            ->assertSee('с Luminor Debet')
            ->assertSee('сегодня, 18/10/2026')
            ->assertSee('Питание')
            ->assertSee('Другая')
            ->assertSee('Подробнее')
            ->assertSee('Как в прошлый раз: 4,50 €, Питание, кофе, Luminor Debet')
            ->assertDontSee('data-date-field', false)
            ->assertDontSee('Например, магазин')
            ->assertDontSee('Копилка')
            ->assertSeeHtml('wire:loading')
            ->assertSeeHtml('disabled');

        $this->assertNotSame($cash->id, $debit->id);
    }

    public function test_savings_account_is_not_preselected_and_a_single_operating_account_is(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $food = $household->categories()->where('name', 'Питание')->firstOrFail();
        $cash = $household->accounts()->where('name', 'Наличные')->firstOrFail();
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
            300,
            CarbonImmutable::parse('2026-10-16'),
            null,
            null,
            $user->id,
            $cash,
        );
        app(PeriodGenerator::class)->record(
            $household,
            $food,
            CashflowType::Expense,
            200,
            CarbonImmutable::parse('2026-10-17'),
            null,
            null,
            $user->id,
            $savings,
        );

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('openQuick', 'expense')
            ->assertSet('quickAccountId', $cash->id)
            ->assertSee('с Наличные')
            ->assertDontSeeHtml('<option value="'.$savings->id.'">Копилка</option>');

        $household->accounts()->whereNotIn('id', [$cash->id, $savings->id])->delete();

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('openQuick', 'expense')
            ->assertSet('quickAccountId', $cash->id)
            ->assertSee('с Наличные')
            ->assertDontSee('Выберите счёт');
    }

    public function test_recent_expense_categories_are_limited_to_six_and_start_with_this_persons_last(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $cash = $household->accounts()->where('name', 'Наличные')->firstOrFail();
        $spouse = User::factory()->create(['name' => 'Анна', 'email' => 'anna@budget.test']);
        $household->users()->attach($spouse->id, ['role' => 'member']);

        $names = ['Альфа', 'Бета', 'Гамма', 'Дельта', 'Эпсилон', 'Дзета', 'Эта'];
        $categories = [];

        foreach ($names as $index => $name) {
            $categories[] = Category::query()->create([
                'household_id' => $household->id,
                'type' => CashflowType::Expense,
                'name' => $name,
                'sort' => 100 + $index,
            ]);
        }

        $generator = app(PeriodGenerator::class);

        foreach ($categories as $index => $category) {
            $generator->record(
                $household,
                $category,
                CashflowType::Expense,
                100 + $index,
                CarbonImmutable::parse('2026-10-10')->addDays($index),
                null,
                null,
                $spouse->id,
                $cash,
            );
        }

        $generator->record(
            $household,
            $categories[0],
            CashflowType::Expense,
            150,
            CarbonImmutable::parse('2026-10-12'),
            null,
            null,
            $user->id,
            $cash,
        );

        $html = Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('openQuick', 'expense')
            ->assertSeeHtml('wire:key="quick-recent-'.$categories[0]->id.'"')
            ->assertSeeHtml('wire:key="quick-recent-'.$categories[6]->id.'"')
            ->assertDontSeeHtml('wire:key="quick-recent-'.$categories[1]->id.'"')
            ->html();

        $this->assertSame(6, substr_count($html, 'wire:key="quick-recent-'));
        $this->assertLessThan(
            strpos($html, 'wire:key="quick-recent-'.$categories[6]->id.'"'),
            strpos($html, 'wire:key="quick-recent-'.$categories[0]->id.'"'),
        );
    }

    public function test_repeat_last_fills_the_form_and_does_not_save_until_record(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $food = $household->categories()->where('name', 'Питание')->firstOrFail();
        $cash = $household->accounts()->where('name', 'Наличные')->firstOrFail();

        app(PeriodGenerator::class)->record(
            $household,
            $food,
            CashflowType::Expense,
            450,
            CarbonImmutable::parse('2026-10-17'),
            'кофе',
            null,
            $user->id,
            $cash,
        );

        $before = Transaction::query()->where('household_id', $household->id)->count();

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('openQuick', 'expense')
            ->call('repeatLastExpense')
            ->assertSet('quickAmount', '4,50')
            ->assertSet('quickCategoryId', $food->id)
            ->assertSet('quickAccountId', $cash->id)
            ->assertSet('quickDate', '2026-10-18')
            ->assertSet('quickNote', '');

        $this->assertSame($before, Transaction::query()->where('household_id', $household->id)->count());

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('openQuick', 'expense')
            ->call('repeatLastExpense')
            ->call('saveQuick')
            ->assertHasNoErrors()
            ->assertSee('Записано 4,50 €, Питание')
            ->assertSee('Ещё расход');

        $this->assertSame($before + 1, Transaction::query()->where('household_id', $household->id)->count());
        $this->assertSame('2026-10-18', Transaction::query()->where('household_id', $household->id)->latest('id')->firstOrFail()->occurred_on->toDateString());
    }

    public function test_repeat_last_is_hidden_for_a_credit_line_and_for_set_aside(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $credit = $household->categories()->where('name', 'Кредит')->firstOrFail();
        $cash = $household->accounts()->where('name', 'Наличные')->firstOrFail();
        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::now($household->timezone));
        $line = app(PeriodGenerator::class)->addPlanLine($period, $credit, 'Платеж', 3000);
        $debt = Debt::query()->create([
            'household_id' => $household->id,
            'category_id' => $credit->id,
            'direction' => DebtDirection::Borrow,
            'kind' => DebtKind::Bank,
            'counterparty' => 'Банк',
        ]);
        DebtInstallment::query()->create([
            'debt_id' => $debt->id,
            'sequence' => 1,
            'due_on' => '2026-10-18',
            'principal_before_cents' => 10000,
            'principal_cents' => 3000,
            'interest_cents' => 0,
            'other_cents' => 0,
            'fee_cents' => 0,
            'total_cents' => 3000,
            'plan_line_id' => $line->id,
        ]);

        Transaction::query()->create([
            'household_id' => $household->id,
            'period_id' => $period->id,
            'category_id' => $credit->id,
            'plan_line_id' => $line->id,
            'account_id' => $cash->id,
            'type' => CashflowType::Expense,
            'amount_cents' => 3000,
            'occurred_on' => '2026-10-18',
            'created_by' => $user->id,
        ]);

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('openQuick', 'expense')
            ->assertDontSee('Как в прошлый раз')
            ->call('repeatLastExpense')
            ->assertSet('quickAmount', '');

        $setAside = Category::savingsPlanFor($household);
        Transaction::query()->create([
            'household_id' => $household->id,
            'period_id' => $period->id,
            'category_id' => $setAside->id,
            'account_id' => $cash->id,
            'type' => CashflowType::Expense,
            'amount_cents' => 1000,
            'occurred_on' => '2026-10-18',
            'created_by' => $user->id,
        ]);

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('openQuick', 'expense')
            ->assertDontSee('Как в прошлый раз');

        $mortgage = $household->categories()->where('name', 'Ипотека')->firstOrFail();
        Transaction::query()->create([
            'household_id' => $household->id,
            'period_id' => $period->id,
            'category_id' => $mortgage->id,
            'account_id' => $cash->id,
            'type' => CashflowType::Expense,
            'amount_cents' => 2000,
            'occurred_on' => '2026-10-18',
            'created_by' => $user->id,
        ]);

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('openQuick', 'expense')
            ->assertDontSee('Как в прошлый раз')
            ->call('repeatLastExpense')
            ->assertSet('quickAmount', '');
    }

    public function test_another_expense_keeps_category_and_account_and_income_keeps_the_full_form(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $food = $household->categories()->where('name', 'Питание')->firstOrFail();
        $cash = $household->accounts()->where('name', 'Наличные')->firstOrFail();

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('openQuick', 'expense')
            ->set('quickAmount', '2,00')
            ->set('quickCategoryId', $food->id)
            ->set('quickAccountId', $cash->id)
            ->call('saveQuick')
            ->assertHasNoErrors()
            ->call('startAnotherQuickExpense')
            ->assertSet('quickKind', 'expense')
            ->assertSet('quickAmount', '')
            ->assertSet('quickCategoryId', $food->id)
            ->assertSet('quickAccountId', $cash->id)
            ->assertSet('quickDate', '2026-10-18')
            ->call('openQuick', 'income')
            ->assertSet('quickAccountId', null)
            ->assertSee('Выберите счёт')
            ->assertSee('data-date-field', false)
            ->assertSee('Например, магазин')
            ->assertDontSee('Другая')
            ->assertDontSee('Подробнее');
    }

    public function test_short_expense_labels_are_latvian_when_the_browser_asks_for_latvian(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $food = $household->categories()->where('name', 'Питание')->firstOrFail();
        $cash = $household->accounts()->where('name', 'Наличные')->firstOrFail();

        app(PeriodGenerator::class)->record(
            $household,
            $food,
            CashflowType::Expense,
            450,
            CarbonImmutable::parse('2026-10-17'),
            null,
            null,
            $user->id,
            $cash,
        );

        $this->withHeader('Accept-Language', 'lv')
            ->actingAs($user)
            ->get('/budget?quick=expense')
            ->assertOk()
            ->assertSee('šodien, 18/10/2026', false)
            ->assertSee('Cita', false)
            ->assertSee('Vairāk', false)
            ->assertSee('Kā pagājušajā reizē:', false)
            ->assertDontSee('сегодня, 18/10/2026', false);
    }
}
