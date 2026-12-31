<?php

namespace Tests\Feature;

use App\Enums\CashflowType;
use App\Enums\DebtDirection;
use App\Enums\InterestMode;
use App\Livewire\Budget\Dashboard;
use App\Livewire\Budget\DebtShow;
use App\Livewire\Budget\Settings;
use App\Models\Account;
use App\Models\BudgetPeriod;
use App\Models\Debt;
use App\Models\PlanLine;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budget\DebtBook;
use App\Services\Budget\PeriodGenerator;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CreditPlanPaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_paying_a_credit_from_the_debt_page_marks_one_plan_line_paid(): void
    {
        [$user, $debt, $line, $account, $period] = $this->schedule();
        $linesBefore = PlanLine::query()->where('period_id', $period->id)->where('title', $debt->counterparty)->count();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('chooseInstallment')
            ->set('payAccountId', $account->id)
            ->call('payLine')
            ->assertHasNoErrors()
            ->call('payLine');

        $this->assertSame(1, Transaction::query()->where('plan_line_id', $line->id)->count());
        $this->assertSame($linesBefore, PlanLine::query()->where('period_id', $period->id)->where('title', $debt->counterparty)->count());
        $this->assertNotNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('toggleCategory', $line->category_id)
            ->assertSee($debt->counterparty)
            ->assertSee(money((int) $line->amount_cents));
    }

    public function test_two_partial_payments_stay_on_one_plan_line(): void
    {
        [$user, $debt, $line, $account] = $this->schedule();

        $this->payAmount($user, $debt, $account, '10,00');
        $this->payAmount($user, $debt, $account, '10,00');

        $this->assertSame(2, Transaction::query()->where('plan_line_id', $line->id)->count());
        $this->assertSame(2_000, (int) Transaction::query()->where('plan_line_id', $line->id)->sum('amount_cents'));
        $this->assertSame(1, PlanLine::query()->whereKey($line->id)->count());
        $this->assertNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->assertSee('20,00 €')
            ->assertSee('из');
    }

    public function test_an_early_payment_keeps_one_transaction_and_shortens_the_schedule(): void
    {
        [$user, $debt, $line, $account, $period] = $this->schedule();
        $positiveBefore = $debt->installments()->where('total_cents', '>', 0)->count();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->set('earlyEffect', 'term')
            ->set('operationAmount', '80,00')
            ->set('operationDate', '15.11.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $this->assertSame(0, Transaction::query()->where('plan_line_id', $line->id)->count());
        $this->assertSame(8_000, (int) Transaction::query()->whereNull('plan_line_id')->value('amount_cents'));
        $this->assertSame(1, PlanLine::query()->where('period_id', $period->id)->where('title', $debt->counterparty)->count());
        $this->assertLessThan($positiveBefore, $debt->installments()->where('total_cents', '>', 0)->count());
    }

    public function test_a_repeated_partial_submit_does_not_add_a_second_fact(): void
    {
        [$user, $debt, $line, $account] = $this->schedule();

        $page = Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openParts')
            ->set('operationAmount', '10,00')
            ->set('operationDate', '15.11.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $page->call('addOperation');

        $this->assertSame(1, Transaction::query()->where('plan_line_id', $line->id)->count());

        $this->payAmount($user, $debt, $account, '10,00');

        $this->assertSame(2, Transaction::query()->where('plan_line_id', $line->id)->count());
    }

    public function test_paying_from_the_plan_and_from_the_credit_page_leave_the_same_schedule(): void
    {
        [$user, $fromPlan, $line, $account] = $this->schedule('План');
        [$user, $fromCredit, $otherLine, $otherAccount] = $this->schedule('Кредит');

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $line->period_id])
            ->test(Dashboard::class)
            ->call('payLine', $line->id)
            ->set('payAccountId', $account->id)
            ->call('payLine', $line->id)
            ->assertHasNoErrors();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $fromCredit])
            ->call('chooseInstallment')
            ->set('payAccountId', $otherAccount->id)
            ->call('payLine')
            ->assertHasNoErrors();

        $this->assertSame($this->scheduleState($fromPlan, $line), $this->scheduleState($fromCredit, $otherLine));

        [$user, $partialPlan, $partialLine, $partialAccount] = $this->schedule('ЧастиПлан');
        [$user, $partialCredit, $partialCreditLine, $partialCreditAccount] = $this->schedule('ЧастиКредит');

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $partialLine->period_id])
            ->test(Dashboard::class)
            ->call('toggleDetail', $partialLine->id)
            ->set('operationAmount', '10')
            ->set('operationDate', '15.11.2026')
            ->set('operationAccountId', $partialAccount->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $this->payAmount($user, $partialCredit, $partialCreditAccount, '10');

        $this->assertSame(
            $this->scheduleState($partialPlan, $partialLine),
            $this->scheduleState($partialCredit, $partialCreditLine),
        );
        $this->assertSame(1_000, $this->scheduleState($partialPlan, $partialLine)['paid_cents']);
        $this->assertNull($partialPlan->installments()->where('sequence', 1)->value('paid_transaction_id'));
    }

    public function test_a_plan_payment_and_a_debt_payment_see_the_same_single_fact(): void
    {
        [$user, $debt, $line, $account, $period] = $this->schedule();

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('payLine', $line->id)
            ->set('payAccountId', $account->id)
            ->call('payLine', $line->id)
            ->call('payLine', $line->id)
            ->assertHasNoErrors();

        $this->assertSame(1, Transaction::query()->where('plan_line_id', $line->id)->count());

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->assertSee('Оплачено 1 из 3')
            ->assertDontSee('wire:click="startPay" disabled', false)
            ->assertDontSee('Ближайший платёж стоит в следующем месяце.');

        [$user, $other, $otherLine, $otherAccount, $otherPeriod] = $this->schedule('Второй');
        $this->payFull($user, $other, $otherAccount);

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $otherPeriod->id])
            ->test(Dashboard::class)
            ->call('toggleCategory', $otherLine->category_id)
            ->assertDontSee('wire:click="payLine('.$otherLine->id.')"', false);

        $this->assertSame(1, Transaction::query()->where('plan_line_id', $otherLine->id)->count());
    }

    public function test_cancelling_the_last_credit_payment_restores_the_plan_and_schedule(): void
    {
        [$user, $debt, $line, $account, $period] = $this->schedule();
        $remainingBefore = $debt->fresh()->remainingCents();
        $cashBefore = (int) $account->fresh()->balance_cents;
        $scheduleBefore = $debt->installments()->orderBy('sequence')->get(['sequence', 'principal_before_cents', 'principal_cents', 'total_cents', 'plan_line_id'])->toArray();
        $this->payFull($user, $debt, $account);
        $payment = Transaction::query()->where('plan_line_id', $line->id)->firstOrFail();

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('toggleCategory', $line->category_id)
            ->call('toggleDeals', $line->id)
            ->assertSee('wire:click="deleteTransaction('.$payment->id.')"', false)
            ->call('deleteTransaction', $payment->id)
            ->assertDontSee('Удалить можно только последний платёж');

        $this->assertNull(Transaction::query()->find($payment->id));
        $this->assertSame($remainingBefore, $debt->fresh()->remainingCents());
        $this->assertSame($cashBefore, (int) $account->fresh()->balance_cents);
        $this->assertSame((int) $line->amount_cents, (int) $line->fresh()->amount_cents);
        $this->assertSame(0, Transaction::query()->where('plan_line_id', $line->id)->count());
        $this->assertNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));
        $this->assertSame($scheduleBefore, $debt->installments()->orderBy('sequence')->get(['sequence', 'principal_before_cents', 'principal_cents', 'total_cents', 'plan_line_id'])->toArray());

        $this->payFull($user, $debt->fresh(), $account);

        $this->assertSame(1, Transaction::query()->where('plan_line_id', $line->id)->count());
        $this->assertSame(1, PlanLine::query()->where('period_id', $period->id)->where('title', $debt->counterparty)->count());
    }

    public function test_an_earlier_credit_payment_cannot_be_deleted_while_a_later_one_exists(): void
    {
        [$user, $debt, $line, $account, $period] = $this->schedule();
        $this->payAmount($user, $debt, $account, '10,00');
        $this->payAmount($user, $debt, $account, '10,00');
        $facts = Transaction::query()->where('plan_line_id', $line->id)->orderBy('id')->get();
        $first = $facts->first();
        $last = $facts->last();
        $remaining = $debt->fresh()->remainingCents();
        $cash = (int) $account->fresh()->balance_cents;

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('toggleCategory', $line->category_id)
            ->call('toggleDeals', $line->id)
            ->assertDontSee('wire:click="deleteTransaction('.$first->id.')"', false)
            ->assertSee('wire:click="deleteTransaction('.$last->id.')"', false)
            ->call('deleteTransaction', $first->id)
            ->assertSee('Удалить можно только последний платёж по кредиту. Сначала отмените более поздние платежи.');

        $this->assertNotNull($first->fresh());
        $this->assertSame(2, Transaction::query()->where('plan_line_id', $line->id)->count());
        $this->assertSame($remaining, $debt->fresh()->remainingCents());
        $this->assertSame($cash, (int) $account->fresh()->balance_cents);

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('deleteTransaction', $last->id);

        $this->assertNull($last->fresh());
        $this->assertSame(1, Transaction::query()->where('plan_line_id', $line->id)->count());
        $this->assertGreaterThan($remaining, $debt->fresh()->remainingCents());
        $this->assertSame($cash + 1_000, (int) $account->fresh()->balance_cents);
        $this->assertSame(1_000, (int) Transaction::query()->where('plan_line_id', $line->id)->sum('amount_cents'));

        $this->payAmount($user, $debt->fresh(), $account, '10,00');

        $this->assertSame(2, Transaction::query()->where('plan_line_id', $line->id)->count());
        $this->assertSame(2_000, (int) Transaction::query()->where('plan_line_id', $line->id)->sum('amount_cents'));
    }

    public function test_cancelling_an_early_credit_payment_restores_the_shortened_schedule(): void
    {
        [$user, $debt, $line, $account] = $this->schedule();
        $remainingBefore = $debt->fresh()->remainingCents();
        $positiveBefore = $debt->installments()->where('total_cents', '>', 0)->count();
        $secondBefore = (int) $debt->installments()->where('sequence', 2)->value('principal_before_cents');
        $thirdTotalBefore = (int) $debt->installments()->where('sequence', 3)->value('total_cents');
        $cashBefore = (int) $account->fresh()->balance_cents;

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->set('earlyEffect', 'term')
            ->set('operationAmount', '80,00')
            ->set('operationDate', '15.11.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $payment = Transaction::query()->where('amount_cents', 8_000)->firstOrFail();
        $this->assertNull($payment->plan_line_id);
        $this->assertLessThan($positiveBefore, $debt->installments()->where('total_cents', '>', 0)->count());

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('deleteTransaction', $payment->id);

        $this->assertNull(Transaction::query()->find($payment->id));
        $this->assertSame($remainingBefore, $debt->fresh()->remainingCents());
        $this->assertSame($cashBefore, (int) $account->fresh()->balance_cents);
        $this->assertSame($positiveBefore, $debt->installments()->where('total_cents', '>', 0)->count());
        $this->assertSame($secondBefore, (int) $debt->installments()->where('sequence', 2)->value('principal_before_cents'));
        $this->assertSame($thirdTotalBefore, (int) $debt->installments()->where('sequence', 3)->value('total_cents'));
        $this->assertNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));
        $this->assertSame((int) $line->amount_cents, (int) $line->fresh()->amount_cents);
        $this->assertNull($debt->fresh()->prepay_log);
    }

    public function test_a_daily_credit_payment_stays_one_plan_fact(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-11-11 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $credit = $household->categories()->where('name', 'Кредит')->firstOrFail();
        $account = $household->accounts()->where('name', 'Luminor Debet')->firstOrFail();
        $rows = app(DebtBook::class)->draft(20_000, 'parts', 3, CarbonImmutable::parse('2026-11-11'), 38_400, CarbonImmutable::parse('2026-11-11'));
        $debt = app(DebtBook::class)->place($household, $credit, 'Creditea', null, null, 38_400, $rows, DebtDirection::Borrow, 38_400, 0, 'revolving');
        $debt->update([
            'interest_mode' => InterestMode::Daily,
            'principal_cents' => 20_000,
            'accrued_cents' => 0,
            'interest_through' => '2026-11-11',
        ]);
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;
        $principal = (int) $debt->fresh()->principal_cents;

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->call('chooseInstallment')
            ->set('payAccountId', $account->id)
            ->call('payLine')
            ->assertHasNoErrors()
            ->call('payLine');

        $this->assertSame(1, Transaction::query()->where('plan_line_id', $line->id)->count());
        $this->assertLessThan($principal, (int) $debt->fresh()->principal_cents);
        $payment = Transaction::query()->where('plan_line_id', $line->id)->firstOrFail();

        $principalAfter = (int) $debt->fresh()->principal_cents;
        $accruedAfter = (int) $debt->fresh()->accrued_cents;
        $cashAfter = (int) $account->fresh()->balance_cents;

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('deleteTransaction', $payment->id);

        $this->assertNull(Transaction::query()->find($payment->id));
        $this->assertSame($principal, (int) $debt->fresh()->principal_cents);
        $this->assertSame(0, (int) $debt->fresh()->accrued_cents);
        $this->assertSame($cashAfter + (int) $payment->amount_cents, (int) $account->fresh()->balance_cents);
        $this->assertSame(0, Transaction::query()->where('plan_line_id', $line->id)->count());
        $this->assertNotSame($principalAfter, $principal);
        $this->assertSame(0, $accruedAfter);

        $this->payFull($user, $debt->fresh(), $account);

        $this->assertSame(1, Transaction::query()->where('plan_line_id', $line->id)->count());
    }

    public function test_an_earlier_credit_payment_cannot_be_edited(): void
    {
        [$user, $debt, $line, $account, $period] = $this->schedule();
        $this->payAmount($user, $debt, $account, '10,00');
        $this->payAmount($user, $debt, $account, '10,00');
        $first = Transaction::query()->where('plan_line_id', $line->id)->orderBy('id')->firstOrFail();
        $remaining = $debt->fresh()->remainingCents();

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('toggleCategory', $line->category_id)
            ->call('toggleDeals', $line->id)
            ->assertDontSee('wire:click="editTransaction('.$first->id.')"', false)
            ->call('editTransaction', $first->id)
            ->assertSee('Удалить можно только последний платёж по кредиту. Сначала отмените более поздние платежи.')
            ->assertSet('editingTransactionId', null);

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->set('editingTransactionId', $first->id)
            ->set('editAmount', '5,00')
            ->set('editCategoryId', $line->category_id)
            ->set('editAccountId', $account->id)
            ->set('editDate', '15.11.2026')
            ->call('saveEditedTransaction')
            ->assertHasErrors('editAmount');

        $this->assertSame(1_000, (int) $first->fresh()->amount_cents);
        $this->assertSame($remaining, $debt->fresh()->remainingCents());
        $this->assertSame(2, Transaction::query()->where('plan_line_id', $line->id)->count());
    }

    public function test_the_last_credit_payment_can_still_be_edited(): void
    {
        [$user, $debt, $line, $account] = $this->schedule();
        $this->payAmount($user, $debt, $account, '10,00');
        $payment = Transaction::query()->where('plan_line_id', $line->id)->firstOrFail();

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('editTransaction', $payment->id)
            ->assertSet('editingTransactionId', $payment->id)
            ->set('editAmount', '12,00')
            ->set('editCategoryId', $line->category_id)
            ->set('editAccountId', $account->id)
            ->set('editDate', '15.11.2026')
            ->call('saveEditedTransaction')
            ->assertHasNoErrors();

        $this->assertSame(1_200, (int) $payment->fresh()->amount_cents);
        $this->assertSame(1, Transaction::query()->where('plan_line_id', $line->id)->count());
        $this->assertNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));
    }

    public function test_moving_an_earlier_credit_payment_to_the_plan_is_refused(): void
    {
        [$user, $debt, $line, $account] = $this->schedule();
        $this->payAmount($user, $debt, $account, '10,00');
        $this->payAmount($user, $debt, $account, '10,00');
        $first = Transaction::query()->where('plan_line_id', $line->id)->orderBy('id')->firstOrFail();
        $remaining = $debt->fresh()->remainingCents();
        $cash = (int) $account->fresh()->balance_cents;

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->set('editingTransactionId', $first->id)
            ->set('planMonth', '2026-12')
            ->call('moveTransactionToPlan')
            ->assertHasErrors('planMonth');

        $this->assertNotNull($first->fresh());
        $this->assertSame(2, Transaction::query()->where('plan_line_id', $line->id)->count());
        $this->assertSame($remaining, $debt->fresh()->remainingCents());
        $this->assertSame($cash, (int) $account->fresh()->balance_cents);
    }

    public function test_moving_the_last_credit_payment_to_the_plan_reopens_the_schedule(): void
    {
        [$user, $debt, $line, $account] = $this->schedule();
        $remainingBefore = $debt->fresh()->remainingCents();
        $cashBefore = (int) $account->fresh()->balance_cents;
        $linesBefore = PlanLine::query()->count();
        $this->payFull($user, $debt, $account);
        $payment = Transaction::query()->where('plan_line_id', $line->id)->firstOrFail();

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('editTransaction', $payment->id)
            ->set('planMonth', '2026-12')
            ->call('moveTransactionToPlan')
            ->assertHasNoErrors();

        $this->assertNull(Transaction::query()->find($payment->id));
        $this->assertSame($remainingBefore, $debt->fresh()->remainingCents());
        $this->assertSame($cashBefore, (int) $account->fresh()->balance_cents);
        $this->assertNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));
        $this->assertSame((int) $line->amount_cents, (int) $line->fresh()->amount_cents);
        $this->assertSame($linesBefore, PlanLine::query()->count());
        $this->assertSame(0, Transaction::query()->where('plan_line_id', $line->id)->count());
    }

    public function test_an_account_with_a_credit_payment_cannot_be_deleted(): void
    {
        [$user, $debt, $line, $account] = $this->schedule();
        $this->payFull($user, $debt, $account);
        $account->update(['balance_cents' => 0]);

        Livewire::actingAs($user)
            ->test(Settings::class)
            ->call('deleteAccount', $account->id)
            ->assertSee('На счёте есть платёж по кредиту, удалить его нельзя.');

        $this->assertNotNull($account->fresh());
        $this->assertSame(1, Transaction::query()->where('plan_line_id', $line->id)->count());
    }

    public function test_an_ordinary_budget_fact_can_still_be_deleted(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $food = $household->categories()->where('name', 'Питание')->firstOrFail();
        $cash = $household->accounts()->where('name', 'Наличные')->firstOrFail();
        $fact = app(PeriodGenerator::class)->record(
            $household,
            $food,
            CashflowType::Expense,
            1_200,
            CarbonImmutable::parse('2026-11-15'),
            'хлеб',
            null,
            $user->id,
            $cash,
        );

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('deleteTransaction', $fact->id)
            ->assertDontSee('Удалить можно только последний платёж');

        $this->assertNull(Transaction::query()->find($fact->id));
    }

    /**
     * @return array{0: User, 1: Debt, 2: PlanLine, 3: Account, 4: BudgetPeriod}
     */
    private function schedule(string $name = 'Банк'): array
    {
        if (User::query()->where('email', 'demo@budget.test')->doesntExist()) {
            $this->seed(DemoBudgetSeeder::class);
        }

        $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $credit = $household->categories()->where('name', 'Кредит')->firstOrFail();
        $account = $household->accounts()->where('name', 'Luminor Debet')->firstOrFail();
        $rows = [
            ['sequence' => 1, 'due_on' => '2026-11-15', 'principal_before_cents' => 9_000, 'principal_cents' => 3_000, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 3_000],
            ['sequence' => 2, 'due_on' => '2026-12-15', 'principal_before_cents' => 6_000, 'principal_cents' => 3_000, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 3_000],
            ['sequence' => 3, 'due_on' => '2027-01-15', 'principal_before_cents' => 3_000, 'principal_cents' => 3_000, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 3_000],
        ];
        $debt = app(DebtBook::class)->place($household, $credit, $name, $name.'-1', null, 0, $rows, DebtDirection::Borrow);
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;
        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2026-11-15'));

        return [$user, $debt, $line, $account, $period];
    }

    private function payFull(User $user, Debt $debt, Account $account): void
    {
        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('chooseInstallment')
            ->set('payAccountId', $account->id)
            ->call('payLine')
            ->assertHasNoErrors();
    }

    /**
     * @return array{remaining: int, paid_cents: int, linked: bool, period_is_current: bool, date: string, rows: list<array{sequence: int, total: int, principal: int, paid: bool, plan_amount: int|null}>}
     */
    private function scheduleState(Debt $debt, PlanLine $line): array
    {
        $debt->refresh();
        $line->refresh();
        $payment = Transaction::query()->where('plan_line_id', $line->id)->firstOrFail();

        return [
            'remaining' => $debt->remainingCents(),
            'paid_cents' => (int) Transaction::query()->where('plan_line_id', $line->id)->sum('amount_cents'),
            'linked' => (int) $payment->plan_line_id === (int) $line->id,
            'period_is_current' => (int) $payment->period_id === (int) $line->period_id,
            'date' => $payment->occurred_on->toDateString(),
            'rows' => $debt->installments()->orderBy('sequence')->get()->map(fn ($row): array => [
                'sequence' => (int) $row->sequence,
                'total' => (int) $row->total_cents,
                'principal' => (int) $row->principal_cents,
                'paid' => $row->paid_transaction_id !== null,
                'plan_amount' => $row->plan_line_id === null ? null : (int) PlanLine::query()->whereKey($row->plan_line_id)->value('amount_cents'),
            ])->all(),
        ];
    }

    private function payAmount(User $user, Debt $debt, Account $account, string $amount): void
    {
        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openParts')
            ->set('operationAmount', $amount)
            ->set('operationDate', '15.11.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();
    }
}
