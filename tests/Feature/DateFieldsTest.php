<?php

namespace Tests\Feature;

use App\Enums\CashflowType;
use App\Enums\DebtDirection;
use App\Livewire\Budget\Dashboard;
use App\Livewire\Budget\Debts;
use App\Livewire\Budget\DebtShow;
use App\Livewire\Budget\PropertyObjectForm;
use App\Livewire\Budget\Settings;
use App\Livewire\Budget\Statistics;
use App\Models\Debt;
use App\Models\Household;
use App\Models\PropertyObject;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budget\DebtBook;
use App\Services\Budget\PeriodGenerator;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DateFieldsTest extends TestCase
{
    use RefreshDatabase;

    public function test_budget_forms_open_with_today_and_a_calendar_input(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 23:30:00', 'UTC'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::now($household->timezone));
        $line = $period->planLines()->whereNotNull('expected_on')->firstOrFail();
        $cigarettes = $household->categories()->where('name', 'Сигареты')->firstOrFail();
        $cash = $household->accounts()->where('name', 'Наличные')->firstOrFail();
        app(PeriodGenerator::class)->record(
            $household,
            $cigarettes,
            CashflowType::Expense,
            450,
            CarbonImmutable::parse('2026-12-10'),
            null,
            null,
            $user->id,
            $cash,
        );
        $transaction = Transaction::query()->where('household_id', $household->id)->latest('id')->firstOrFail();

        $page = Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->assertSet('entryDate', '2026-12-14')
            ->assertSet('quickDate', '')
            ->call('openQuick', 'expense')
            ->assertSet('quickDate', '2026-12-14')
            ->assertSee('сегодня, 14/12/2026')
            ->call('revealQuickDate')
            ->assertSee('data-date-field', false)
            ->assertDontSee('type="date"', false)
            ->call('closeQuick')
            ->call('openTransfer')
            ->assertSet('transferDate', '2026-12-14')
            ->call('closeTransfer')
            ->call('togglePlan')
            ->assertSet('newPlanDate', '')
            ->call('editLine', $line->id)
            ->assertSet('lineDate', $line->expected_on->toDateString())
            ->call('editTransaction', $transaction->id)
            ->assertSet('editDate', $transaction->occurred_on->toDateString());

        $this->assertStringContainsString('data-date-field', $page->html());
        $this->assertStringNotContainsString('type="date"', $page->html());
        $this->assertStringContainsString('placeholder="дд/мм/гггг"', $page->html());
    }

    public function test_month_end_keeps_the_calendar_day_in_riga(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-01-31 22:30:00', 'UTC'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::now($household->timezone));

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('openQuick', 'income')
            ->assertSet('quickDate', '2026-02-01')
            ->assertSee('data-date-field', false)
            ->assertDontSee('type="date"', false);
    }

    public function test_debt_dates_default_or_stay_empty_when_the_form_opens(): void
    {
        [$user, $debt] = $this->loan('2026-10-25');

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->call('openNew')
            ->assertSet('newDate', '')
            ->assertSet('newEnd', '')
            ->assertSet('newReset', '')
            ->assertSee('data-date-field', false)
            ->assertDontSee('type="date"', false);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->assertSet('conditionOn', '2026-10-25')
            ->assertSee('data-date-field', false)
            ->assertDontSee('type="date"', false)
            ->call('openEarly')
            ->assertSet('operationDate', '2026-10-25')
            ->call('openParts')
            ->assertSet('operationDate', '2026-10-25');
    }

    public function test_optional_repeating_dates_keep_the_stored_day_or_stay_empty(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        $page = Livewire::actingAs($user)->test(Settings::class);

        foreach ($page->get('templateDates') as $date) {
            $this->assertTrue($date === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date) === 1);
        }

        if ($page->get('templateCategoryIds') !== []) {
            $page->assertSee('data-date-field', false);
            $page->assertDontSee('type="date"', false);
        }
    }

    public function test_statistics_custom_range_keeps_the_period_bounds(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        Livewire::actingAs($user)
            ->test(Statistics::class)
            ->assertSet('from', '2026-10-01')
            ->assertSet('to', '2026-10-31')
            ->call('setRange', 'custom')
            ->assertSet('from', '2026-10-01')
            ->assertSet('to', '2026-10-31')
            ->assertSee('data-date-field', false)
            ->assertDontSee('type="date"', false);
    }

    public function test_property_expense_opens_on_today_and_an_edited_contract_keeps_its_dates(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-25 12:00:00', 'Europe/Riga'));
        [$user] = $this->family();

        Livewire::actingAs($user)
            ->test(PropertyObjectForm::class)
            ->set('name', 'Квартира')
            ->set('kind', 'apartment')
            ->set('label', 'Бривибас 1')
            ->call('save')
            ->assertRedirect();

        $object = PropertyObject::query()->firstOrFail();

        Livewire::actingAs($user)
            ->test(PropertyObjectForm::class, ['propertyObject' => $object])
            ->call('openExpense')
            ->assertSet('expenseDate', '2026-11-25')
            ->assertSee('data-date-field', false)
            ->assertDontSee('type="date"', false)
            ->call('openContract')
            ->assertSet('contractParts.0.date', '2026-11-25');
    }

    public function test_dotted_dates_still_save_to_the_database_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $cigarettes = $household->categories()->where('name', 'Сигареты')->firstOrFail();
        $cash = $household->accounts()->where('name', 'Наличные')->firstOrFail();

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('openQuick', 'expense')
            ->set('quickCategoryId', $cigarettes->id)
            ->set('quickAccountId', $cash->id)
            ->set('quickAmount', '4,50')
            ->set('quickDate', '18/10/2026')
            ->call('saveQuick')
            ->assertHasNoErrors();

        $this->assertSame(
            '2026-10-18',
            Transaction::query()->where('amount_cents', 450)->latest('id')->firstOrFail()->occurred_on->toDateString(),
        );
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
        $debt = $book->place($household, $credit, 'Срок', 'DATE-FIELDS', null, 6_000, $rows, DebtDirection::Borrow, 6_000, 0, 'fixed');

        return [$user, $debt];
    }

    /**
     * @return array{0: User, 1: Household}
     */
    private function family(): array
    {
        $household = Household::query()->create([
            'name' => 'Наша',
            'currency' => 'EUR',
            'timezone' => 'Europe/Riga',
            'anchor_day' => 1,
        ]);
        $user = User::factory()->create();
        $household->users()->attach($user->id, ['role' => 'owner']);

        return [$user, $household];
    }
}
