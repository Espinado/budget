<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Enums\DebtDirection;
use App\Enums\DebtKind;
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
use App\Support\DailyInterest;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DebtPartialPaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_partial_payments_complete_the_installment_and_advance_the_credit(): void
    {
        [$user, $debt, $line, $account] = $this->schedule();

        $this->pay($user, $line, $account, 10_000, '2026-12-10');

        $installment = $debt->installments()->where('sequence', 1)->firstOrFail();
        $this->assertNull($installment->paid_transaction_id);
        $this->assertSame(18_463, $installment->outstandingCents());
        $this->assertLessThan(3_711_560, $debt->fresh()->principalShownCents());
        $this->assertSame(
            app(DailyInterest::class)->position($debt->fresh())['total'],
            $debt->fresh()->remainingCents(),
        );

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->assertSee('10/12/2026')
            ->assertSee('184,63 €')
            ->assertDontSee('10/12/2026 · 184,63 €')
            ->assertSee('Оплачено 100,00 € из 284,63 €');

        $closing = $this->pay($user, $line, $account, 18_463, '2026-12-11');

        $installment->refresh();
        $this->assertSame($closing->id, (int) $installment->paid_transaction_id);
        $this->assertSame(
            app(DailyInterest::class)->position($debt->fresh())['total'],
            $debt->fresh()->remainingCents(),
        );

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->assertSee('10/01/2027')
            ->assertSee('284,63 €')
            ->assertDontSee('10/01/2027 · 284,63 €')
            ->assertDontSee('Оплачено 100,00 € из 284,63 €');
    }

    public function test_three_partial_payments_match_the_luminor_total(): void
    {
        [$user, $debt, $line, $account] = $this->schedule();

        $this->pay($user, $line, $account, 911, '2026-12-10');
        $this->pay($user, $line, $account, 157, '2026-12-10');
        $closing = $this->pay($user, $line, $account, 27_395, '2026-12-11');

        $installment = $debt->installments()->where('sequence', 1)->firstOrFail();
        $this->assertSame(3, $line->transactions()->count());
        $this->assertSame(28_463, $installment->paidCents());
        $this->assertSame($closing->id, (int) $installment->paid_transaction_id);
        $this->assertSame(
            app(DailyInterest::class)->position($debt->fresh())['total'],
            $debt->fresh()->remainingCents(),
        );
    }

    public function test_existing_partial_payments_are_reconciled_when_the_credit_is_opened(): void
    {
        [$user, $debt, $line, $account] = $this->schedule();
        $payments = collect([
            ['amount_cents' => 911, 'occurred_on' => '2026-12-10'],
            ['amount_cents' => 157, 'occurred_on' => '2026-12-10'],
            ['amount_cents' => 27_395, 'occurred_on' => '2026-12-11'],
        ])->map(fn (array $payment): Transaction => Transaction::query()->create([
            'household_id' => $line->period->household_id,
            'period_id' => $line->period_id,
            'category_id' => $line->category_id,
            'plan_line_id' => $line->id,
            'account_id' => $account->id,
            'type' => CashflowType::Expense,
            ...$payment,
            'created_by' => $user->id,
        ]));

        $this->assertNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->assertSee('10/01/2027')
            ->assertSee('284,63 €')
            ->assertDontSee('10/01/2027 · 284,63 €');

        $this->assertSame(
            $payments->last()->id,
            (int) $debt->installments()->where('sequence', 1)->value('paid_transaction_id'),
        );
        $this->assertSame(
            app(DailyInterest::class)->position($debt->fresh())['total'],
            $debt->fresh()->remainingCents(),
        );
    }

    public function test_underpayment_keeps_the_installment_open_with_the_remaining_progress(): void
    {
        [$user, $debt, $line, $account] = $this->schedule();

        $this->pay($user, $line, $account, 14_000, '2026-12-10');
        $this->pay($user, $line, $account, 14_462, '2026-12-11');

        $installment = $debt->installments()->where('sequence', 1)->firstOrFail();
        $this->assertNull($installment->paid_transaction_id);
        $this->assertSame(28_462, $installment->paidCents());
        $this->assertSame(1, $installment->outstandingCents());
        $this->assertLessThan(3_711_560, $debt->fresh()->principalShownCents());
        $this->assertSame(
            app(DailyInterest::class)->position($debt->fresh())['total'],
            $debt->fresh()->remainingCents(),
        );

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->assertSee('10/12/2026')
            ->assertSee('0,01 €')
            ->assertDontSee('10/12/2026 · 0,01 €')
            ->assertSee('Оплачено 284,62 € из 284,63 €');
    }

    public function test_overpayment_uses_the_existing_early_repayment_rule(): void
    {
        [$user, $debt, $line, $account] = $this->schedule();

        $this->pay($user, $line, $account, 10_000, '2026-12-10');
        $closing = $this->pay($user, $line, $account, 20_000, '2026-12-11');

        $paid = $debt->installments()->where('sequence', 1)->firstOrFail();
        $next = $debt->installments()->where('sequence', 2)->firstOrFail();
        $this->assertSame($closing->id, (int) $paid->paid_transaction_id);
        $this->assertSame(30_000, $paid->paidCents());
        $forecast = app(DailyInterest::class)->forecast($debt->fresh(['installments.planLine.transactions', 'household']));
        $this->assertSame($forecast[0]['principal_before_cents'], (int) $next->principal_before_cents);
        $this->assertSame(
            app(DailyInterest::class)->position($debt->fresh())['total'],
            $debt->fresh()->remainingCents(),
        );
    }

    public function test_removing_an_earlier_part_reopens_the_installment_and_reverses_the_overpayment(): void
    {
        [$user, $debt, $line, $account] = $this->schedule();
        $first = $this->pay($user, $line, $account, 10_000, '2026-12-10');
        $this->pay($user, $line, $account, 20_000, '2026-12-11');

        app(DebtBook::class)->reopen($first);
        $first->delete();

        $paid = $debt->installments()->where('sequence', 1)->firstOrFail();
        $next = $debt->installments()->where('sequence', 2)->firstOrFail();
        $this->assertNull($paid->paid_transaction_id);
        $this->assertSame(20_000, $paid->paidCents());
        $this->assertSame(8_463, $paid->outstandingCents());
        $forecast = collect(app(DailyInterest::class)->forecast($debt->fresh(['installments.planLine.transactions', 'household'])))
            ->firstWhere('id', $next->id);
        $this->assertSame($forecast['principal_before_cents'], (int) $next->fresh()->principal_before_cents);
        $this->assertSame(
            app(DailyInterest::class)->position($debt->fresh())['total'],
            $debt->fresh()->remainingCents(),
        );
    }

    public function test_editing_a_partial_payment_reconciles_the_marker_and_overpayment(): void
    {
        [$user, $debt, $line, $account] = $this->schedule();
        $this->pay($user, $line, $account, 10_000, '2026-12-10');
        $closing = $this->pay($user, $line, $account, 20_000, '2026-12-11');

        app(PeriodGenerator::class)->revise(
            $closing,
            $line->category,
            10_000,
            CarbonImmutable::parse('2026-12-11'),
            null,
            $account,
        );

        $installment = $debt->installments()->where('sequence', 1)->firstOrFail();
        $next = $debt->installments()->where('sequence', 2)->firstOrFail();
        $this->assertNull($installment->paid_transaction_id);
        $this->assertSame(20_000, $installment->paidCents());
        $this->assertSame(8_463, $installment->outstandingCents());
        $forecast = collect(app(DailyInterest::class)->forecast($debt->fresh(['installments.planLine.transactions', 'household'])))
            ->firstWhere('id', $next->id);
        $this->assertSame($forecast['principal_before_cents'], (int) $next->fresh()->principal_before_cents);
        $this->assertSame(
            app(DailyInterest::class)->position($debt->fresh())['total'],
            $debt->fresh()->remainingCents(),
        );

        app(PeriodGenerator::class)->revise(
            $closing,
            $line->category,
            20_000,
            CarbonImmutable::parse('2026-12-11'),
            null,
            $account,
        );

        $installment->refresh();
        $next->refresh();
        $this->assertSame($closing->id, (int) $installment->paid_transaction_id);
        $forecast = app(DailyInterest::class)->forecast($debt->fresh(['installments.planLine.transactions', 'household']));
        $this->assertSame($forecast[0]['principal_before_cents'], (int) $next->principal_before_cents);
        $this->assertSame(
            app(DailyInterest::class)->position($debt->fresh())['total'],
            $debt->fresh()->remainingCents(),
        );
    }

    public function test_payments_on_both_sides_of_a_month_boundary_share_the_due_period(): void
    {
        [$user, $debt, $line, $account] = $this->schedule(15);

        $november = $this->pay($user, $line, $account, 10_000, '2026-11-30');
        $december = $this->pay($user, $line, $account, 18_463, '2026-12-01');

        $installment = $debt->installments()->where('sequence', 1)->firstOrFail();
        $this->assertSame($line->period_id, $november->period_id);
        $this->assertSame($line->period_id, $december->period_id);
        $this->assertSame($december->id, (int) $installment->paid_transaction_id);
        $this->assertSame(
            app(DailyInterest::class)->position($debt->fresh())['total'],
            $debt->fresh()->remainingCents(),
        );
    }

    /**
     * @return array{User, Debt, PlanLine, Account}
     */
    private function schedule(int $anchorDay = 1): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 12:00:00', 'Europe/Riga'));

        $household = Household::query()->create([
            'name' => 'Наша семья',
            'currency' => 'EUR',
            'timezone' => 'Europe/Riga',
            'anchor_day' => $anchorDay,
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
        $debt = app(DebtBook::class)->place(
            $household,
            $category,
            'Luminor Bank',
            'LUMINOR-PARTS',
            null,
            3_000,
            $this->installments(),
            DebtDirection::Borrow,
            kind: DebtKind::Bank,
        );
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine()->firstOrFail();

        return [$user, $debt, $line, $account];
    }

    private function pay(User $user, PlanLine $line, Account $account, int $cents, string $date): Transaction
    {
        return app(PeriodGenerator::class)->record(
            $line->period->household,
            $line->category,
            CashflowType::Expense,
            $cents,
            CarbonImmutable::parse($date),
            null,
            $line,
            $user->id,
            $account,
        );
    }

    /**
     * @return list<array{sequence: int, due_on: string, principal_before_cents: int, principal_cents: int, interest_cents: int, other_cents: int, fee_cents: int, total_cents: int}>
     */
    private function installments(): array
    {
        return [
            ['sequence' => 1, 'due_on' => '2026-12-10', 'principal_before_cents' => 3_711_560, 'principal_cents' => 20_000, 'interest_cents' => 8_463, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 28_463],
            ['sequence' => 2, 'due_on' => '2027-01-10', 'principal_before_cents' => 3_691_560, 'principal_cents' => 20_000, 'interest_cents' => 8_463, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 28_463],
            ['sequence' => 3, 'due_on' => '2027-02-10', 'principal_before_cents' => 3_671_560, 'principal_cents' => 20_000, 'interest_cents' => 8_463, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 28_463],
        ];
    }
}
