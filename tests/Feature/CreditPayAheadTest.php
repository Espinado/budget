<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Enums\DebtDirection;
use App\Enums\DebtKind;
use App\Enums\InterestMode;
use App\Livewire\Budget\Dashboard;
use App\Livewire\Budget\DebtShow;
use App\Models\Account;
use App\Models\Category;
use App\Models\Debt;
use App\Models\Household;
use App\Models\PlanLine;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budget\DebtBook;
use App\Services\Budget\PeriodGenerator;
use App\Services\Budget\PeriodSummary;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CreditPayAheadTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_overdue_line_paid_from_the_plan_matches_the_credit_page(): void
    {
        [$planUser, $fromPlan, $account] = $this->overdueCredit();
        [$creditUser, $fromCredit, $otherAccount] = $this->overdueCredit();
        $planLine = $fromPlan->installments()->where('sequence', 1)->firstOrFail()->planLine;

        Livewire::actingAs($planUser)
            ->withQueryParams(['period' => $planLine->period_id])
            ->test(Dashboard::class)
            ->call('payLine', $planLine->id)
            ->set('payAccountId', $account->id)
            ->call('payLine', $planLine->id)
            ->assertHasNoErrors();

        Livewire::actingAs($creditUser)
            ->test(DebtShow::class, ['debt' => $fromCredit])
            ->call('chooseInstallment')
            ->set('payAccountId', $otherAccount->id)
            ->call('payLine')
            ->assertHasNoErrors();

        $planPayment = Transaction::query()->where('plan_line_id', $planLine->id)->firstOrFail();
        $creditLine = $fromCredit->installments()->where('sequence', 1)->firstOrFail();
        $creditPayment = Transaction::query()->where('plan_line_id', $creditLine->plan_line_id)->firstOrFail();

        $this->assertSame($this->aheadState($fromPlan), $this->aheadState($fromCredit));
        $this->assertSame('2026-12-13', $planPayment->occurred_on->toDateString());
        $this->assertSame($planPayment->occurred_on->toDateString(), $creditPayment->occurred_on->toDateString());
        $this->assertSame('2026-12-01', $planPayment->period->starts_on->toDateString());
        $this->assertSame($planPayment->period->starts_on->toDateString(), $creditPayment->period->starts_on->toDateString());
        $this->assertSame((int) $planLine->id, (int) $planPayment->plan_line_id);
        $this->assertSame((int) $creditLine->plan_line_id, (int) $creditPayment->plan_line_id);
        $this->assertSame(1, Transaction::query()->where('plan_line_id', $planLine->id)->count());
        $this->assertSame(1, Transaction::query()->where('plan_line_id', $creditLine->plan_line_id)->count());
        $this->assertNotSame((int) $planLine->period_id, (int) $planPayment->period_id);
    }

    public function test_a_next_month_line_paid_from_the_plan_matches_the_credit_page(): void
    {
        [$planUser, $fromPlan, $account] = $this->scheduleCredit();
        [$creditUser, $fromCredit, $otherAccount] = $this->scheduleCredit();
        $planLine = $fromPlan->installments()->where('sequence', 1)->firstOrFail()->planLine;

        Livewire::actingAs($planUser)
            ->withQueryParams(['period' => $planLine->period_id])
            ->test(Dashboard::class)
            ->call('payLine', $planLine->id)
            ->set('payAccountId', $account->id)
            ->call('payLine', $planLine->id)
            ->assertHasNoErrors();

        Livewire::actingAs($creditUser)
            ->test(DebtShow::class, ['debt' => $fromCredit])
            ->call('chooseInstallment')
            ->set('payAccountId', $otherAccount->id)
            ->call('payLine')
            ->assertHasNoErrors();

        $planPayment = Transaction::query()->where('plan_line_id', $planLine->id)->firstOrFail();
        $creditLine = $fromCredit->installments()->where('sequence', 1)->firstOrFail();
        $creditPayment = Transaction::query()->where('plan_line_id', $creditLine->plan_line_id)->firstOrFail();
        $december = app(PeriodGenerator::class)->periodFor($fromPlan->household, CarbonImmutable::parse('2026-12-13'));

        $this->assertSame($this->aheadState($fromPlan), $this->aheadState($fromCredit));
        $this->assertSame('2026-12-13', $planPayment->occurred_on->toDateString());
        $this->assertSame($planPayment->occurred_on->toDateString(), $creditPayment->occurred_on->toDateString());
        $this->assertSame((int) $december->id, (int) $planPayment->period_id);
        $this->assertSame($planPayment->period->starts_on->toDateString(), $creditPayment->period->starts_on->toDateString());
        $this->assertSame((int) $planLine->id, (int) $planPayment->plan_line_id);
        $this->assertSame((int) $creditLine->plan_line_id, (int) $creditPayment->plan_line_id);
        $this->assertSame(1, Transaction::query()->where('plan_line_id', $planLine->id)->count());
        $this->assertSame(1, Transaction::query()->where('plan_line_id', $creditLine->plan_line_id)->count());
    }

    public function test_an_overdue_line_is_described_as_an_earlier_month(): void
    {
        [$user, $debt] = $this->overdueCredit();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->assertDontSee('Ближайший платёж стоит в более раннем месяце.')
            ->assertDontSee('Ближайший платёж стоит в прошлом месяце.')
            ->assertDontSee('Ближайший платёж стоит в следующем месяце.')
            ->assertDontSee('wire:click="startPay" disabled', false);
    }

    public function test_a_line_from_two_months_ago_is_not_described_as_last_month(): void
    {
        [$user, $debt] = $this->overdueCredit();
        $this->travelTo(CarbonImmutable::parse('2027-01-13 12:00:00', 'Europe/Riga'));

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->assertDontSee('Ближайший платёж стоит в более раннем месяце.')
            ->assertDontSee('Ближайший платёж стоит в прошлом месяце.');
    }

    public function test_a_schedule_credit_can_pay_the_next_month_line_from_the_credit_page(): void
    {
        [$user, $debt, $account] = $this->scheduleCredit();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->assertDontSee('wire:click="startPay" disabled', false)
            ->assertDontSee('wire:click="openParts"', false)
            ->assertDontSee('Ближайший платёж стоит в следующем месяце.')
            ->assertDontSee('Этот платёж ещё не в текущем месяце.')
            ->call('chooseInstallment')
            ->set('payAccountId', $account->id)
            ->call('payLine')
            ->assertHasNoErrors();

        $line = $debt->installments()->where('sequence', 1)->firstOrFail();
        $payment = Transaction::query()->where('plan_line_id', $line->plan_line_id)->firstOrFail();
        $december = app(PeriodGenerator::class)->periodFor($debt->household, CarbonImmutable::parse('2026-12-13'));

        $this->assertSame('2026-12-13', $payment->occurred_on->toDateString());
        $this->assertSame((int) $december->id, (int) $payment->period_id);
        $this->assertSame(1, Transaction::query()->where('plan_line_id', $line->plan_line_id)->count());
        $this->assertNotNull($line->fresh()->paid_transaction_id);
        $this->assertSame(1, PlanLine::query()->where('title', 'Inbank')->where('period_id', $line->planLine->period_id)->count());

        $january = app(PeriodGenerator::class)->periodFor($debt->household, CarbonImmutable::parse('2027-01-15'));
        $decemberGroup = app(PeriodSummary::class)->groups($december)->first(fn ($group) => $group->category->name === 'Кредит');
        $januaryGroup = app(PeriodSummary::class)->groups($january)->first(fn ($group) => $group->category->name === 'Кредит');

        $this->assertSame(15_403, $decemberGroup->actual);
        $this->assertSame(0, $decemberGroup->planned);
        $this->assertTrue($decemberGroup->transactions->contains('id', $payment->id));
        $this->assertSame(0, $januaryGroup->actual);
        $this->assertTrue($januaryGroup->transactions->contains('id', $payment->id));
        $this->assertSame(0, app(PeriodSummary::class)->unbookedNet($january->fresh()));
    }

    public function test_partial_payments_ahead_accumulate_on_the_same_next_month_line(): void
    {
        [$user, $debt, $account] = $this->scheduleCredit();
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;

        $this->payPart($user, $debt, $account, '10,00');
        $this->payPart($user, $debt, $account, '10,00');

        $this->assertSame(2, Transaction::query()->where('plan_line_id', $line->id)->count());
        $this->assertNull($line->installment()->firstOrFail()->paid_transaction_id);
        $this->assertSame(2_000, (int) Transaction::query()->where('plan_line_id', $line->id)->sum('amount_cents'));
    }

    public function test_a_daily_credit_can_pay_the_next_month_line_ahead(): void
    {
        [$user, $debt, $account] = $this->dailyCredit();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->assertDontSee('wire:click="startPay" disabled', false)
            ->assertDontSee('Ближайший платёж стоит в следующем месяце.')
            ->call('chooseInstallment')
            ->set('payAccountId', $account->id)
            ->call('payLine')
            ->assertHasNoErrors();

        $line = $debt->installments()->where('sequence', 1)->firstOrFail();
        $payment = Transaction::query()->where('plan_line_id', $line->plan_line_id)->firstOrFail();

        $this->assertSame('2026-12-13', $payment->occurred_on->toDateString());
        $this->assertNotNull($line->fresh()->paid_transaction_id);
        $this->assertSame(1, Transaction::query()->where('amount_cents', (int) $line->total_cents)->count());
        $this->assertLessThan(69_062, (int) $debt->fresh()->principal_cents);
    }

    public function test_an_early_payment_uses_the_same_current_month_date_as_pay_and_parts(): void
    {
        [$user, $debt, $account] = $this->scheduleCredit();
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->set('operationAmount', '100,00')
            ->set('operationDate', '13.12.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $payment = Transaction::query()->where('amount_cents', 10_000)->firstOrFail();
        $december = app(PeriodGenerator::class)->periodFor($debt->household, CarbonImmutable::parse('2026-12-13'));

        $this->assertNull($payment->plan_line_id);
        $this->assertSame('2026-12-13', $payment->occurred_on->toDateString());
        $this->assertSame((int) $december->id, (int) $payment->period_id);
        $this->assertSame(0, Transaction::query()->where('plan_line_id', $line->id)->count());
        $this->assertNull($line->installment()->firstOrFail()->paid_transaction_id);
    }

    public function test_an_overdue_credit_payment_can_be_cancelled_from_the_current_month(): void
    {
        [$user, $debt, $account] = $this->overdueCredit();
        $december = app(PeriodGenerator::class)->periodFor($debt->household, CarbonImmutable::parse('2026-12-13'));

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('chooseInstallment')
            ->set('payAccountId', $account->id)
            ->call('payLine')
            ->assertHasNoErrors();

        $payment = Transaction::query()->where('amount_cents', 3_000)->firstOrFail();

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $december->id])
            ->test(Dashboard::class)
            ->call('toggleCategory', $debt->category_id)
            ->assertSee('wire:click="deleteTransaction('.$payment->id.')"', false)
            ->call('deleteTransaction', $payment->id);

        $this->assertNull(Transaction::query()->find($payment->id));
        $this->assertNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));
        $this->assertSame(9_000, $debt->fresh()->remainingCents());
    }

    public function test_cancelling_the_pay_ahead_payment_reopens_the_next_month_line(): void
    {
        [$user, $debt, $account] = $this->scheduleCredit();
        $cashBefore = (int) $account->fresh()->balance_cents;
        $remainingBefore = $debt->remainingCents();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('chooseInstallment')
            ->set('payAccountId', $account->id)
            ->call('payLine')
            ->assertHasNoErrors();

        $payment = Transaction::query()->where('amount_cents', 15_403)->firstOrFail();

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('deleteTransaction', $payment->id);

        $this->assertNull(Transaction::query()->find($payment->id));
        $this->assertNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));
        $this->assertSame($remainingBefore, $debt->fresh()->remainingCents());
        $this->assertSame($cashBefore, (int) $account->fresh()->balance_cents);
    }

    /**
     * @return array{0: User, 1: Debt, 2: Account}
     */
    /**
     * @return array{remaining: int, paid: bool, total: int, rows: list<array{sequence: int, total: int, principal: int, paid: bool}>}
     */
    private function aheadState(Debt $debt): array
    {
        $debt->refresh();
        $first = $debt->installments()->where('sequence', 1)->firstOrFail();

        return [
            'remaining' => $debt->remainingCents(),
            'paid' => $first->paid_transaction_id !== null,
            'total' => (int) $first->total_cents,
            'rows' => $debt->installments()->orderBy('sequence')->get()->map(fn ($row): array => [
                'sequence' => (int) $row->sequence,
                'total' => (int) $row->total_cents,
                'principal' => (int) $row->principal_cents,
                'paid' => $row->paid_transaction_id !== null,
            ])->all(),
        ];
    }

    /**
     * @return array{0: User, 1: Debt, 2: Account}
     */
    private function overdueCredit(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:00', 'Europe/Riga'));
        [$user, $household, $category, $account] = $this->household();
        $debt = app(DebtBook::class)->place(
            $household,
            $category,
            'Просрочка',
            null,
            null,
            0,
            [
                ['sequence' => 1, 'due_on' => '2026-11-15', 'principal_before_cents' => 9_000, 'principal_cents' => 3_000, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 3_000],
                ['sequence' => 2, 'due_on' => '2026-12-15', 'principal_before_cents' => 6_000, 'principal_cents' => 3_000, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 3_000],
            ],
            DebtDirection::Borrow,
            kind: DebtKind::Bank,
        );

        return [$user, $debt->fresh(), $account];
    }

    private function scheduleCredit(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:00', 'Europe/Riga'));
        [$user, $household, $category, $account] = $this->household();
        $debt = app(DebtBook::class)->place(
            $household,
            $category,
            'Inbank',
            'L3722113191',
            null,
            12_900,
            [
                ['sequence' => 1, 'due_on' => '2027-01-15', 'principal_before_cents' => 42_080, 'principal_cents' => 14_446, 'interest_cents' => 467, 'other_cents' => 0, 'fee_cents' => 490, 'total_cents' => 15_403],
                ['sequence' => 2, 'due_on' => '2027-02-15', 'principal_before_cents' => 27_634, 'principal_cents' => 14_606, 'interest_cents' => 307, 'other_cents' => 0, 'fee_cents' => 490, 'total_cents' => 15_403],
                ['sequence' => 3, 'due_on' => '2027-03-15', 'principal_before_cents' => 13_028, 'principal_cents' => 13_028, 'interest_cents' => 131, 'other_cents' => 0, 'fee_cents' => 490, 'total_cents' => 13_649],
            ],
            DebtDirection::Borrow,
            kind: DebtKind::Bank,
        );

        return [$user, $debt->fresh(), $account];
    }

    /**
     * @return array{0: User, 1: Debt, 2: Account}
     */
    private function dailyCredit(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:00', 'Europe/Riga'));
        [$user, $household, $category, $account] = $this->household();
        $opened = CarbonImmutable::parse('2026-12-12');
        $rows = app(DebtBook::class)->draft(69_062, 'parts', 6, CarbonImmutable::parse('2027-01-12'), 38_400, $opened);
        $debt = app(DebtBook::class)->place(
            $household,
            $category,
            'Creditea',
            null,
            null,
            38_400,
            $rows,
            DebtDirection::Borrow,
            38_400,
            0,
            'revolving',
            $opened,
            kind: DebtKind::Bank,
        );
        $debt->update([
            'interest_mode' => InterestMode::Daily,
            'principal_cents' => 69_062,
            'accrued_cents' => 0,
            'interest_through' => '2026-12-12',
        ]);

        return [$user, $debt->fresh(), $account];
    }

    /**
     * @return array{0: User, 1: Household, 2: Category, 3: Account}
     */
    private function household(): array
    {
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
            'name' => 'Кредит',
            'sort' => 10,
        ]);
        $account = Account::query()->create([
            'household_id' => $household->id,
            'name' => 'Дебетная карта',
            'kind' => 'card',
            'role' => AccountRole::Operating,
            'balance_cents' => 5_000_000,
            'sort' => 10,
        ]);
        app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2026-12-13'));

        return [$user, $household, $category, $account];
    }

    private function payPart(User $user, Debt $debt, Account $account, string $amount): void
    {
        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->call('openParts')
            ->set('operationAmount', $amount)
            ->set('operationDate', '13.12.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();
    }
}
