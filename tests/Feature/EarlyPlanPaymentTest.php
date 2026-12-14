<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Livewire\Budget\Dashboard;
use App\Livewire\Budget\PropertyObjectForm;
use App\Models\Account;
use App\Models\BudgetPeriod;
use App\Models\Category;
use App\Models\Household;
use App\Models\PlanLine;
use App\Models\PlanTemplate;
use App\Models\PropertyContract;
use App\Models\PropertyObject;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budget\PeriodGenerator;
use App\Services\Budget\PeriodSummary;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class EarlyPlanPaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_march_plan_line_paid_in_february_moves_to_february_as_paid(): void
    {
        [$user, $household, $account, $march, $line] = $this->marchTax();
        $february = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2027-02-10'));

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $march->id])
            ->test(Dashboard::class)
            ->assertSee('Записать')
            ->assertSet('operationDate', '2027-02-10')
            ->call('toggleDetail', $line->id)
            ->set('operationAmount', '120,00')
            ->set('operationDate', '10.02.2027')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $line->refresh();
        $payment = Transaction::query()->where('plan_line_id', $line->id)->firstOrFail();

        $this->assertSame((int) $february->id, (int) $line->period_id);
        $this->assertSame((int) $march->id, (int) $line->origin_period_id);
        $this->assertSame('2027-03-15', $line->expected_on->toDateString());
        $this->assertSame((int) $february->id, (int) $payment->period_id);
        $this->assertSame('2027-02-10', $payment->occurred_on->toDateString());
        $this->assertSame(0, $march->planLines()->whereKey($line->id)->count());
        $this->assertSame(1, $february->planLines()->whereKey($line->id)->count());
        $this->assertSame(12_000, app(PeriodSummary::class)->figures($february)->plannedExpense);
        $this->assertSame(12_000, app(PeriodSummary::class)->figures($february)->actualExpense);
        $this->assertSame(0, app(PeriodSummary::class)->figures($march)->plannedExpense);
        $this->assertSame(0, app(PeriodSummary::class)->figures($march)->actualExpense);
        $this->assertSame(1, PlanLine::query()->where('title', 'Налог на недвижимость')->count());

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $march->id])
            ->test(Dashboard::class)
            ->assertDontSee('Налог на недвижимость')
            ->assertDontSee('Записать');

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $february->id])
            ->test(Dashboard::class)
            ->assertSee('Налог на недвижимость');
    }

    public function test_the_object_contract_shows_the_early_payment_date_as_paid(): void
    {
        [$user, $household, $account, $march, $line, $object] = $this->marchTax(withObject: true);
        $february = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2027-02-10'));

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $march->id])
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->set('operationAmount', '120,00')
            ->set('operationDate', '10.02.2027')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        Livewire::actingAs($user)
            ->test(PropertyObjectForm::class, ['propertyObject' => $object->fresh()])
            ->assertSee('10.02.2027')
            ->assertSee('оплачен')
            ->assertDontSee('15.03.2027');

        $this->assertSame((int) $february->id, (int) $line->fresh()->period_id);
        $this->assertSame($object->id, (int) $object->planLines()->whereKey($line->id)->value('plan_lines.id'));
    }

    public function test_deleting_the_early_payment_returns_the_line_to_march_as_pending(): void
    {
        [$user, $household, $account, $march, $line] = $this->marchTax();
        $february = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2027-02-10'));

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $march->id])
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->set('operationAmount', '120,00')
            ->set('operationDate', '10.02.2027')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $payment = Transaction::query()->where('plan_line_id', $line->id)->firstOrFail();

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $february->id])
            ->test(Dashboard::class)
            ->call('deleteTransaction', $payment->id)
            ->assertHasNoErrors();

        $line->refresh();

        $this->assertSame((int) $march->id, (int) $line->period_id);
        $this->assertNull($line->origin_period_id);
        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame(0, $line->transactions()->count());
        $this->assertSame(12_000, app(PeriodSummary::class)->figures($march)->plannedExpense);
        $this->assertSame(0, app(PeriodSummary::class)->figures($february)->plannedExpense);
    }

    public function test_changing_the_early_payment_category_returns_the_line_to_march(): void
    {
        [$user, $household, $account, $march, $line] = $this->marchTax();
        $february = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2027-02-10'));
        $other = Category::query()->create([
            'household_id' => $household->id,
            'type' => CashflowType::Expense,
            'name' => 'Прочее',
            'sort' => 20,
        ]);

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $march->id])
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->set('operationAmount', '120,00')
            ->set('operationDate', '10.02.2027')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $payment = Transaction::query()->where('plan_line_id', $line->id)->firstOrFail();

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $february->id])
            ->test(Dashboard::class)
            ->call('editTransaction', $payment->id)
            ->set('editCategoryId', $other->id)
            ->call('saveEditedTransaction')
            ->assertHasNoErrors();

        $line->refresh();
        $payment->refresh();

        $this->assertNull($payment->plan_line_id);
        $this->assertSame((int) $other->id, (int) $payment->category_id);
        $this->assertSame((int) $march->id, (int) $line->period_id);
        $this->assertNull($line->origin_period_id);
        $this->assertSame(0, $line->transactions()->count());
    }

    public function test_copying_february_onto_march_does_not_recreate_the_early_paid_line(): void
    {
        [$user, $household, $account, $march, $line] = $this->marchTax();
        $february = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2027-02-10'));

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $march->id])
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->set('operationAmount', '120,00')
            ->set('operationDate', '10.02.2027')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $template = PlanTemplate::query()->create([
            'household_id' => $household->id,
            'category_id' => $line->category_id,
            'title' => 'Налог на недвижимость',
            'amount_cents' => 12_000,
            'expected_day' => 15,
            'active' => true,
        ]);
        $line->update(['template_id' => $template->id]);

        app(PeriodGenerator::class)->copyPlanOntoNext($february);
        app(PeriodGenerator::class)->placeTemplate($template, $february);

        $this->assertSame(0, $march->planLines()->where('title', 'Налог на недвижимость')->count());
        $this->assertSame(1, PlanLine::query()->where('title', 'Налог на недвижимость')->count());
        $this->assertSame((int) $february->id, (int) $line->fresh()->period_id);
    }

    public function test_a_later_payment_leaves_the_march_line_unpaid(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-04-10 12:00:00', 'Europe/Riga'));
        [$user, $household, $account, $march, $line] = $this->marchTax(travel: false);
        $april = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2027-04-10'));

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $march->id])
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->set('operationAmount', '120,00')
            ->set('operationDate', '10.04.2027')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $payment = Transaction::query()->firstOrFail();
        $line->refresh();

        $this->assertNull($payment->plan_line_id);
        $this->assertSame((int) $april->id, (int) $payment->period_id);
        $this->assertSame((int) $march->id, (int) $line->period_id);
        $this->assertNull($line->origin_period_id);
        $this->assertSame(0, $line->transactions()->count());
    }

    public function test_saving_the_object_contract_again_keeps_the_early_payment_in_february(): void
    {
        [$user, $household, $account, $march, $line, $object] = $this->marchTax(withObject: true);
        $february = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2027-02-10'));
        $contract = PropertyContract::query()->where('property_object_id', $object->id)->firstOrFail();

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $march->id])
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->set('operationAmount', '120,00')
            ->set('operationDate', '10.02.2027')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        Livewire::actingAs($user)
            ->test(PropertyObjectForm::class, ['propertyObject' => $object->fresh()])
            ->call('editContract', $contract->id)
            ->assertSet('contractParts.0.date', '2027-03-15')
            ->set('contractTitle', 'Налог')
            ->call('saveContract')
            ->assertHasNoErrors();

        $line->refresh();

        $this->assertSame((int) $february->id, (int) $line->period_id);
        $this->assertSame((int) $march->id, (int) $line->origin_period_id);
        $this->assertSame('Налог', $line->title);
        $this->assertSame(0, $march->planLines()->where('title', 'Налог')->count());
        $this->assertSame(1, PlanLine::query()->whereIn('title', ['Налог', 'Налог на недвижимость'])->count());
    }

    public function test_calendar_realignment_leaves_the_early_paid_line_in_february(): void
    {
        [$user, $household, $account, $march, $line] = $this->marchTax();
        $february = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2027-02-10'));

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $march->id])
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->set('operationAmount', '120,00')
            ->set('operationDate', '10.02.2027')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        app(PeriodGenerator::class)->useCalendarMonths($household->fresh());
        $line->refresh();

        $this->assertSame((int) $february->id, (int) $line->period_id);
        $this->assertSame((int) $march->id, (int) $line->origin_period_id);
        $this->assertSame(0, $march->planLines()->whereKey($line->id)->count());
    }

    public function test_a_partial_early_payment_leaves_the_line_pending_in_march(): void
    {
        [$user, $household, $account, $march, $line, $object] = $this->marchTax(withObject: true);
        $february = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2027-02-10'));

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $march->id])
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->set('operationAmount', '30,00')
            ->set('operationDate', '10.02.2027')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $line->refresh();
        $payment = Transaction::query()->where('plan_line_id', $line->id)->firstOrFail();

        $this->assertSame((int) $march->id, (int) $line->period_id);
        $this->assertNull($line->origin_period_id);
        $this->assertSame((int) $february->id, (int) $payment->period_id);
        $this->assertSame(3_000, (int) $payment->amount_cents);
        $this->assertSame(12_000, app(PeriodSummary::class)->figures($march)->plannedExpense);
        $this->assertSame(3_000, app(PeriodSummary::class)->figures($february)->actualExpense);

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $march->id])
            ->test(Dashboard::class)
            ->assertSee('Налог на недвижимость');

        Livewire::actingAs($user)
            ->test(PropertyObjectForm::class, ['propertyObject' => $object->fresh()])
            ->assertSee('15.03.2027')
            ->assertDontSee('оплачен');

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $march->id])
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->set('operationAmount', '90,00')
            ->set('operationDate', '11.02.2027')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $line->refresh();

        $this->assertSame((int) $february->id, (int) $line->period_id);
        $this->assertSame((int) $march->id, (int) $line->origin_period_id);
        $this->assertSame(0, $march->planLines()->whereKey($line->id)->count());
        $this->assertSame(12_000, app(PeriodSummary::class)->figures($february)->plannedExpense);
        $this->assertSame(12_000, app(PeriodSummary::class)->figures($february)->actualExpense);
        $this->assertSame(0, app(PeriodSummary::class)->figures($march)->plannedExpense);
    }

    public function test_a_same_month_payment_keeps_the_line_in_that_month(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-03-10 12:00:00', 'Europe/Riga'));
        [$user, , $account, $march, $line] = $this->marchTax(travel: false);

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $march->id])
            ->test(Dashboard::class)
            ->assertSet('operationDate', '2027-03-10')
            ->call('toggleDetail', $line->id)
            ->set('operationAmount', '120,00')
            ->set('operationDate', '10.03.2027')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $line->refresh();

        $this->assertSame((int) $march->id, (int) $line->period_id);
        $this->assertNull($line->origin_period_id);
        $this->assertSame(1, $line->transactions()->count());
    }

    /**
     * @return array{0: User, 1: Household, 2: Account, 3: BudgetPeriod, 4: PlanLine, 5?: PropertyObject}
     */
    private function marchTax(bool $withObject = false, bool $travel = true): array
    {
        if ($travel) {
            $this->travelTo(CarbonImmutable::parse('2027-02-10 12:00:00', 'Europe/Riga'));
        }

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
            'name' => 'Налог на недвижимость',
            'sort' => 10,
        ]);
        $account = Account::query()->create([
            'household_id' => $household->id,
            'name' => 'Дебетная карта',
            'kind' => 'card',
            'role' => AccountRole::Operating,
            'balance_cents' => 500_000,
            'sort' => 10,
        ]);
        $periods = app(PeriodGenerator::class);
        $periods->periodFor($household, CarbonImmutable::parse('2027-02-10'));
        $march = $periods->periodFor($household, CarbonImmutable::parse('2027-03-15'));
        $line = $periods->addPlanLine(
            $march,
            $category,
            'Налог на недвижимость',
            12_000,
            CarbonImmutable::parse('2027-03-15'),
        );

        if (! $withObject) {
            return [$user, $household, $account, $march, $line];
        }

        $object = PropertyObject::query()->create([
            'household_id' => $household->id,
            'name' => 'Квартира',
            'kind' => 'apartment',
            'label' => 'Бривибас 1',
            'category_id' => $category->id,
        ]);
        $object->planLines()->sync([$line->id]);
        $contract = PropertyContract::query()->create([
            'property_object_id' => $object->id,
            'title' => 'Налог на недвижимость',
        ]);
        $contract->planLines()->sync([$line->id]);

        return [$user, $household, $account, $march, $line, $object];
    }
}
