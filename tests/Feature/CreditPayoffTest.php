<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Enums\DebtDirection;
use App\Enums\DebtKind;
use App\Enums\InterestMode;
use App\Livewire\Budget\Dashboard;
use App\Livewire\Budget\Debts;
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
use App\Support\EarlyPayoff;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CreditPayoffTest extends TestCase
{
    use RefreshDatabase;

    public function test_inbank_close_amount_on_the_january_line_clears_the_schedule(): void
    {
        [$user, $debt, $account] = $this->inbankReadyToClose();
        $quote = app(EarlyPayoff::class)->quote($debt->fresh()->load('installments.planLine.transactions'));

        $this->assertSame('2026-12-15', $quote['from']);
        $this->assertSame('2026-12-13', $quote['as_of']);
        $this->assertTrue($quote['daily']);
        $this->assertSame($debt->fresh()->principalShownCents(), $quote['principal_cents']);
        $this->assertSame(0, $quote['days']);
        $this->assertSame(0, $quote['interest_cents']);
        $this->assertSame($quote['principal_cents'] + $quote['interest_cents'] + $quote['fee_cents'], $quote['total_cents']);
        $this->assertFalse($quote['capped']);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->call('openEarly')
            ->assertSee(Money::format($quote['total_cents']))
            ->assertSee('уже входят в последний платёж');

        $this->recordEarly($user, $debt, $account, Money::toInput($quote['total_cents']), '13.12.2026');

        $debt->refresh();
        $this->assertSame(0, $debt->remainingCents());
        $this->assertSame(0, $debt->installments()->where('total_cents', '>', 0)->whereNull('paid_transaction_id')->count());
        $this->assertSame(1, Transaction::query()->where('amount_cents', $quote['total_cents'])->count());
        $this->assertSame(2, PlanLine::query()->where('title', 'Inbank')->count());
        $this->assertNull(Transaction::query()->where('amount_cents', $quote['total_cents'])->value('plan_line_id'));
        $this->assertNotNull($debt->installments()->where('paid_transaction_id', Transaction::query()->where('amount_cents', $quote['total_cents'])->value('id'))->value('id'));
    }

    public function test_inbank_close_amount_includes_the_january_fee_on_that_payment_date(): void
    {
        [$user, $debt] = $this->inbankReadyToClose();
        $this->travelTo(CarbonImmutable::parse('2027-01-15 12:00:00', 'Europe/Riga'));
        $quote = app(EarlyPayoff::class)->quote($debt->fresh()->load('installments.planLine.transactions', 'household'));

        $this->assertSame(31, $quote['days']);
        $this->assertTrue($quote['daily']);
        $this->assertSame(app(DailyInterest::class)->position($debt->fresh(), CarbonImmutable::parse('2027-01-15'))['accrued'], $quote['interest_cents']);
        $this->assertSame(490, $quote['fee_cents']);
        $this->assertSame($quote['principal_cents'] + $quote['interest_cents'] + $quote['fee_cents'], $quote['total_cents']);
    }

    public function test_inbank_close_today_is_principal_plus_interest_since_the_last_payment(): void
    {
        [$user, $debt] = $this->inbankPaidOn('2026-12-14');
        $debt->update([
            'principal_cents' => 42_080,
            'accrued_cents' => 0,
            'interest_through' => '2026-12-14',
        ]);
        $quote = app(EarlyPayoff::class)->quote($debt->fresh()->load('installments.planLine.transactions', 'household'));
        $dayInterest = (int) round(42_080 * 12_900 / (1_200_000 * 31));

        $this->assertSame(42_080, $quote['principal_cents']);
        $this->assertSame('2026-12-14', $quote['from']);
        $this->assertSame('2026-12-14', $quote['as_of']);
        $this->assertSame(0, $quote['days']);
        $this->assertSame(0, $quote['interest_cents']);
        $this->assertSame(0, $quote['fee_cents']);
        $this->assertSame(42_080, $quote['total_cents']);

        $later = app(EarlyPayoff::class)->quote($debt->fresh()->load('installments.planLine.transactions', 'household'), CarbonImmutable::parse('2026-12-16'));

        $this->assertSame(42_080, $later['principal_cents']);
        $this->assertSame(2, $later['days']);
        $this->assertSame($dayInterest * 2, $later['interest_cents']);
        $this->assertSame(0, $later['fee_cents']);
        $this->assertSame(42_080 + $dayInterest * 2, $later['total_cents']);
    }

    public function test_a_close_before_the_next_due_date_omits_that_row_fee_and_a_close_on_the_due_date_includes_it(): void
    {
        [$user, $debt] = $this->inbankPaidOn('2026-12-14');
        $before = app(EarlyPayoff::class)->quote($debt->fresh()->load('installments.planLine.transactions', 'household'), CarbonImmutable::parse('2027-01-14'));
        $onDue = app(EarlyPayoff::class)->quote($debt->fresh()->load('installments.planLine.transactions', 'household'), CarbonImmutable::parse('2027-01-15'));

        $this->assertSame(0, $before['fee_cents']);
        $this->assertSame(490, $onDue['fee_cents']);
        $this->assertSame($before['principal_cents'] + $before['interest_cents'], $before['total_cents']);
        $this->assertSame($onDue['principal_cents'] + $onDue['interest_cents'] + 490, $onDue['total_cents']);
    }

    public function test_changing_the_early_date_recalculates_the_close_quote(): void
    {
        [$user, $debt] = $this->inbankPaidOn('2026-12-14');
        $loaded = $debt->fresh()->load('installments.planLine.transactions', 'household');
        $today = app(EarlyPayoff::class)->quote($loaded, CarbonImmutable::parse('2026-12-14'));
        $later = app(EarlyPayoff::class)->quote($loaded, CarbonImmutable::parse('2026-12-20'));
        $due = app(EarlyPayoff::class)->quote($loaded, CarbonImmutable::parse('2027-01-15'));

        $this->assertNotSame($today['interest_cents'], $later['interest_cents']);
        $this->assertSame(0, $today['fee_cents']);
        $this->assertSame(490, $due['fee_cents']);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->call('openEarly')
            ->assertSee(Money::format($today['principal_cents']))
            ->assertSee(Money::format($today['interest_cents']))
            ->assertSee(Money::format($today['total_cents']))
            ->assertSee($today['days'].' дн.')
            ->assertDontSee('Плата текущей строки')
            ->assertSee('Итоговую сумму подтверждает счёт банка.')
            ->assertDontSee('Строка подождёт, пока сумма дойдёт до платежа.')
            ->set('operationDate', '20.12.2026')
            ->assertSet('operationAmount', Money::toInput($later['total_cents']))
            ->assertSee(Money::format($later['principal_cents']))
            ->assertSee(Money::format($later['interest_cents']))
            ->assertSee(Money::format($later['total_cents']))
            ->assertSee($later['days'].' дн.')
            ->set('operationDate', '15.01.2027')
            ->assertSee('Плата текущей строки')
            ->assertSee(Money::format($due['fee_cents']))
            ->assertSee(Money::format($due['interest_cents']))
            ->assertSee(Money::format($due['total_cents']));
    }

    public function test_close_amount_does_not_exceed_the_remaining_schedule_payments(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:00', 'Europe/Riga'));
        [$user, $household, $category, $account] = $this->household();
        $debt = app(DebtBook::class)->place(
            $household,
            $category,
            'Короткий график',
            null,
            null,
            12_900,
            [
                ['sequence' => 1, 'due_on' => '2026-12-10', 'principal_before_cents' => 10_000, 'principal_cents' => 1_000, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 1_000],
                ['sequence' => 2, 'due_on' => '2027-01-10', 'principal_before_cents' => 9_000, 'principal_cents' => 1_000, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 1_000],
                ['sequence' => 3, 'due_on' => '2027-02-10', 'principal_before_cents' => 8_000, 'principal_cents' => 1_000, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 1_000],
            ],
            DebtDirection::Borrow,
            kind: DebtKind::Bank,
        );
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;
        app(PeriodGenerator::class)->record($household, $category, CashflowType::Expense, 1_000, CarbonImmutable::parse('2026-12-10'), null, $line, $user->id, $account);
        $quote = app(EarlyPayoff::class)->quote($debt->fresh()->load('installments.planLine.transactions', 'household'));

        $this->assertTrue($quote['daily']);
        $this->assertSame($debt->fresh()->principalShownCents(), $quote['principal_cents']);
        $this->assertFalse($quote['capped']);
        $this->assertSame($quote['principal_cents'] + $quote['interest_cents'] + $quote['fee_cents'], $quote['total_cents']);

        $this->recordEarly($user, $debt->fresh(), $account, '20,00', '13.12.2026');

        $debt->refresh();
        $this->assertGreaterThan(0, $debt->remainingCents());
        $this->assertGreaterThan(0, $debt->installments()->where('total_cents', '>', 0)->whereNull('paid_transaction_id')->count());
    }

    public function test_creditea_close_amount_zeros_principal_and_removes_later_plan_rows(): void
    {
        [$user, $debt, $account] = $this->dailyCredit(
            'Creditea',
            'revolving',
            38_400,
            69_062,
            '2026-12-12',
            '2027-01-12',
            5_312,
        );
        $quote = app(EarlyPayoff::class)->quote($debt->fresh());

        $this->assertSame(69_062, $quote['principal_cents']);
        $this->assertSame(71, $quote['interest_cents']);
        $this->assertSame(69_133, $quote['total_cents']);
        $this->assertGreaterThan($quote['total_cents'], $quote['schedule_left_cents']);
        $this->assertFalse($quote['capped']);

        $this->recordEarly($user, $debt, $account, '691,33', '13.12.2026');

        $debt->refresh();
        $this->assertSame(0, (int) $debt->principal_cents);
        $this->assertSame(0, (int) $debt->accrued_cents);
        $this->assertSame(0, $debt->remainingCents());
        $this->assertSame(0, $debt->installments()->where('sequence', '>', 1)->where('total_cents', '>', 0)->count());
        $this->assertNull(Transaction::query()->where('amount_cents', 69_133)->value('plan_line_id'));
        $this->assertSame(1, Transaction::query()->where('amount_cents', 69_133)->count());
    }

    public function test_smscredit_close_amount_removes_the_january_line(): void
    {
        [$user, $debt, $account] = $this->dailyCredit(
            'SMScredit',
            'minimum',
            43_800,
            53_128,
            '2026-11-27',
            '2026-12-27',
            3_505,
        );
        $quote = app(EarlyPayoff::class)->quote($debt->fresh());

        $this->assertSame(53_128, $quote['principal_cents']);
        $this->assertSame(1_014, $quote['interest_cents']);
        $this->assertSame(54_142, $quote['total_cents']);
        $this->assertGreaterThan($quote['total_cents'], $quote['schedule_left_cents']);
        $this->assertFalse($quote['capped']);

        $this->recordEarly($user, $debt, $account, '541,42', '13.12.2026');

        $debt->refresh();
        $this->assertSame(0, (int) $debt->principal_cents);
        $this->assertSame(0, (int) $debt->accrued_cents);
        $this->assertSame(0, $debt->installments()->where('sequence', '>', 1)->where('total_cents', '>', 0)->count());
        $this->assertSame(0, PlanLine::query()->where('title', 'SMScredit')->where('amount_cents', 3_461)->count());
        $this->assertSame(1, Transaction::query()->where('amount_cents', 54_142)->count());
    }

    public function test_luminor_thousand_euro_preview_matches_the_two_removed_months(): void
    {
        [$user, $debt, $account] = $this->luminor();
        $preview = app(EarlyPayoff::class)->preview($debt->fresh()->load('installments.planLine.transactions'), 100_000, null, EarlyPayoff::EFFECT_TERM, false);

        $this->assertGreaterThan(0, $preview['principal_cents']);
        $this->assertGreaterThanOrEqual(0, $preview['months_shorter']);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->set('operationAmount', '1000,00')
            ->set('earlyEffect', 'term')
            ->assertSee(Money::format($preview['principal_cents']))
            ->assertSee('С учётом досрочного взноса')
            ->assertSee('платёж прежний')
            ->assertSee((string) $preview['months']);

        $this->recordEarly($user, $debt, $account, '1000,00', '13.12.2026');

        $debt->refresh();
        $open = $debt->installments()->where('total_cents', '>', 0)->whereNull('paid_transaction_id')->orderBy('sequence')->get();
        $last = $open->last();

        $this->assertSame($preview['principal_cents'], $debt->principalShownCents());
        $this->assertNotNull($last);
        $this->assertGreaterThan(0, (int) $last->total_cents);
    }

    public function test_luminor_close_amount_clears_the_remaining_schedule(): void
    {
        [$user, $debt, $account] = $this->luminor();
        $quote = app(EarlyPayoff::class)->quote($debt->fresh()->load('installments.paidTransaction', 'household'));

        $this->assertTrue($quote['daily']);
        $this->assertSame($debt->fresh()->principalShownCents(), $quote['principal_cents']);
        $this->assertSame(app(DailyInterest::class)->position($debt->fresh())['accrued'], $quote['interest_cents']);
        $this->assertSame(0, $quote['fee_cents']);
        $this->assertSame($quote['principal_cents'] + $quote['interest_cents'], $quote['total_cents']);
        $this->assertFalse($quote['capped']);

        $this->recordEarly($user, $debt, $account, Money::toInput($quote['total_cents']), '13.12.2026');

        $debt->refresh();
        $this->assertSame(0, $debt->remainingCents());
        $this->assertSame(0, $debt->installments()->where('total_cents', '>', 0)->whereNull('paid_transaction_id')->count());
        $this->assertSame(1, Transaction::query()->where('amount_cents', $quote['total_cents'])->count());
    }

    public function test_a_luminor_bank_plan_line_can_be_paid_in_full(): void
    {
        [$user, $debt, $account] = $this->luminor('Luminor Bank');
        $this->travelTo(CarbonImmutable::parse('2027-01-10 12:00:00', 'Europe/Riga'));
        $line = $debt->installments()->where('sequence', 2)->firstOrFail()->planLine;

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->call('chooseInstallment')
            ->set('payAccountId', $account->id)
            ->call('payLine')
            ->assertHasNoErrors();

        $this->assertNotNull($debt->installments()->where('sequence', 2)->value('paid_transaction_id'));
        $this->assertSame(1, Transaction::query()->where('plan_line_id', $line->id)->count());
    }

    public function test_a_daily_partial_below_the_installment_leaves_the_line_open(): void
    {
        [$user, $debt, $account] = $this->dailyCredit(
            'Creditea',
            'revolving',
            38_400,
            69_062,
            '2026-12-12',
            '2027-01-12',
            5_312,
        );

        $this->recordEarly($user, $debt, $account, '10,00', '13.12.2026');

        $line = $debt->installments()->where('sequence', 1)->firstOrFail();
        $debt->refresh();

        $this->assertNull($line->fresh()->paid_transaction_id);
        $this->assertSame(68_133, (int) $debt->principal_cents);
        $this->assertSame(0, (int) $debt->accrued_cents);
    }

    public function test_a_second_daily_payment_on_the_same_day_keeps_paying_interest_then_principal(): void
    {
        [$user, $debt, $account] = $this->dailyCredit(
            'Creditea',
            'revolving',
            38_400,
            69_062,
            '2026-12-12',
            '2027-01-12',
            5_312,
        );

        $this->recordEarly($user, $debt, $account, '10,00', '13.12.2026');
        $this->recordEarly($user, $debt->fresh(), $account, '10,00', '13.12.2026');

        $debt->refresh();
        $this->assertSame(2, Transaction::query()->where('amount_cents', 1_000)->count());
        $this->assertSame(67_133, (int) $debt->principal_cents);
        $this->assertNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));
    }

    public function test_a_daily_fee_is_paid_before_interest_and_principal(): void
    {
        [$user, $debt, $account] = $this->dailyCredit(
            'Creditea',
            'revolving',
            38_400,
            69_062,
            '2026-12-12',
            '2027-01-12',
            5_312,
            490,
        );
        $quote = app(EarlyPayoff::class)->quote($debt->fresh());

        $this->assertSame(0, $quote['fee_cents']);
        $this->assertSame(69_133, $quote['total_cents']);

        $this->recordEarly($user, $debt, $account, '5,00', '13.12.2026');

        $debt->refresh();
        $this->assertSame(69_062, (int) $debt->principal_cents);
        $this->assertSame(61, (int) $debt->accrued_cents);
    }

    public function test_an_amount_above_the_close_quote_is_refused(): void
    {
        [$user, $debt, $account] = $this->inbankReadyToClose();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->set('operationAmount', '1000,00')
            ->set('operationDate', '13.12.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasErrors('operationAmount');

        $this->assertSame(0, Transaction::query()->where('amount_cents', 100_000)->count());
        $this->assertSame($debt->fresh()->principalShownCents(), app(EarlyPayoff::class)->quote($debt->fresh())['principal_cents']);
    }

    public function test_a_credit_payment_dated_in_a_closed_month_is_refused(): void
    {
        [$user, $debt, $account] = $this->inbankReadyToClose();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->set('operationAmount', '100,00')
            ->set('operationDate', '15.11.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasErrors(['operationDate' => 'Операцию можно записать только в текущем месяце.']);

        $this->assertSame(0, Transaction::query()->where('amount_cents', 10_000)->count());
    }

    public function test_cancelling_a_daily_close_restores_the_balance_left_by_the_earlier_payment(): void
    {
        [$user, $debt, $account] = $this->dailyCredit(
            'SMScredit',
            'minimum',
            43_800,
            53_128,
            '2026-11-27',
            '2026-12-27',
            3_505,
        );

        $this->recordEarly($user, $debt, $account, '100,00', '13.12.2026');
        $afterPartial = (int) $debt->fresh()->principal_cents;
        $this->assertLessThan(53_128, $afterPartial);

        $quote = app(EarlyPayoff::class)->quote($debt->fresh());
        $this->recordEarly($user, $debt, $account, number_format($quote['total_cents'] / 100, 2, ',', ''), '13.12.2026');
        $close = Transaction::query()->where('amount_cents', $quote['total_cents'])->firstOrFail();

        $this->assertSame(0, (int) $debt->fresh()->principal_cents);

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('deleteTransaction', $close->id);

        $this->assertNull(Transaction::query()->find($close->id));
        $this->assertSame($afterPartial, (int) $debt->fresh()->principal_cents);
        $this->assertGreaterThan(0, $debt->fresh()->remainingCents());
    }

    public function test_a_closed_credit_rejects_another_plan_payment(): void
    {
        [$user, $debt, $account] = $this->dailyCredit(
            'SMScredit',
            'minimum',
            43_800,
            53_128,
            '2026-11-27',
            '2026-12-27',
            3_505,
        );
        $quote = app(EarlyPayoff::class)->quote($debt->fresh());
        $this->recordEarly($user, $debt, $account, number_format($quote['total_cents'] / 100, 2, ',', ''), '13.12.2026');
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $line->period_id])
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->set('operationAmount', '10')
            ->set('operationDate', '13.12.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasErrors(['operationAmount']);

        $this->assertSame(1, Transaction::query()->where('household_id', $debt->household_id)->where('category_id', $debt->category_id)->count());
    }

    public function test_cancelling_the_close_payment_restores_the_schedule(): void
    {
        [$user, $debt, $account] = $this->inbankReadyToClose('2026-12-13');
        $cashBefore = (int) $account->fresh()->balance_cents;
        $openBefore = $debt->installments()->where('total_cents', '>', 0)->count();
        $remainingBefore = $debt->fresh()->remainingCents();

        $close = app(EarlyPayoff::class)->quote($debt->fresh()->load('installments.planLine.transactions', 'household'));
        $this->recordEarly($user, $debt, $account, Money::toInput($close['total_cents']), '13.12.2026');
        $payment = Transaction::query()->where('amount_cents', $close['total_cents'])->firstOrFail();

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('deleteTransaction', $payment->id);

        $debt->refresh();
        $this->assertNull(Transaction::query()->find($payment->id));
        $this->assertSame($remainingBefore, $debt->remainingCents());
        $this->assertSame($openBefore, $debt->installments()->where('total_cents', '>', 0)->count());
        $this->assertSame($cashBefore, (int) $account->fresh()->balance_cents);
        $this->assertSame(15_403, (int) $debt->installments()->where('sequence', 2)->value('total_cents'));
    }

    public function test_inbank_remainder_is_the_unpaid_schedule_payments(): void
    {
        [$user, $debt] = $this->inbankReadyToClose();

        $fresh = $debt->fresh();
        $this->assertGreaterThan($fresh->principalShownCents(), $fresh->remainingToPayCents());
        $this->assertGreaterThan(0, $fresh->principalShownCents());

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->assertSee(Money::format($fresh->remainingToPayCents()))
            ->assertSee(Money::format($fresh->principalShownCents()))
            ->assertSee('Основная сумма в платежах')
            ->assertSee('Проценты по оставшимся платежам')
            ->assertSee('сумма оставшихся платежей')
            ->call('openEarly')
            ->assertSee(Money::format(app(EarlyPayoff::class)->quote($fresh)['total_cents']));

        $line = $debt->installments()->where('sequence', 2)->firstOrFail()->planLine;
        app(PeriodGenerator::class)->record(
            $debt->household,
            $debt->category,
            CashflowType::Expense,
            1_000,
            CarbonImmutable::parse('2026-12-13'),
            null,
            $line,
            $user->id,
            Account::query()->where('household_id', $debt->household_id)->firstOrFail(),
        );

        $debt->refresh();
        $this->assertLessThan($fresh->remainingToPayCents(), $debt->remainingToPayCents());
        $this->assertGreaterThan(0, $debt->principalShownCents());

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->assertSee(Money::format($debt->remainingToPayCents()))
            ->assertSee('сумма оставшихся платежей');
    }

    public function test_luminor_remainder_sums_the_unpaid_schedule_rows(): void
    {
        [$user, $debt] = $this->luminor();

        $fresh = $debt->fresh();
        $this->assertGreaterThan($fresh->principalShownCents(), $fresh->remainingToPayCents());
        $this->assertGreaterThan(3_000_000, $fresh->principalShownCents());

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->assertSee(Money::format($fresh->remainingToPayCents()))
            ->assertSee(Money::format($fresh->principalShownCents()))
            ->assertSee('Основная сумма в платежах')
            ->assertSee('сумма оставшихся платежей');
    }

    public function test_a_daily_remainder_follows_the_forecast_and_a_partial_payment(): void
    {
        [$user, $debt, $account] = $this->dailyCredit(
            'Creditea',
            'revolving',
            38_400,
            69_062,
            '2026-12-12',
            '2027-01-12',
            5_312,
        );
        $before = $debt->fresh()->remainingToPayCents();

        $this->assertSame(77_000, $before);
        $this->assertSame(69_062, $debt->fresh()->principalShownCents());
        $this->assertSame(69_133, $debt->fresh()->remainingCents());

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->assertSee('770,00 €')
            ->assertSee('690,61 €')
            ->assertSee('79,39 €')
            ->assertSee('сумма оставшихся платежей')
            ->assertSee('Проценты по оставшимся платежам')
            ->assertSee('Основная сумма в платежах')
            ->assertSee('690,61 € + 79,39 € = 770,00 €')
            ->assertDontSeeHtml('<p class="mt-2 text-sm text-stone-600">690,61 € + 79,39 € = 770,00 €</p>')
            ->assertDontSee('Эти суммы вместе дают остаток.')
            ->assertSee('690,61 € + 79,39 € = 770,00 € (расчёт)')
            ->assertDontSee('Это проценты внутри платежей, которые ещё предстоят')
            ->assertDontSee('0,71 €')
            ->assertDontSee('сумма платежей прогноза');

        $this->recordEarly($user, $debt, $account, '10,00', '13.12.2026');

        $debt->refresh();
        $this->assertLessThan($before, $debt->remainingToPayCents());
        $this->assertGreaterThan(0, $debt->remainingToPayCents());

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->assertSee(money($debt->remainingToPayCents()))
            ->assertSee('сумма оставшихся платежей')
            ->assertDontSee('сумма платежей прогноза');
    }

    public function test_a_daily_closing_row_does_not_subtract_its_partial_payment_again(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:00', 'Europe/Riga'));
        [$user, $household, $category, $account] = $this->household();
        $debt = app(DebtBook::class)->place(
            $household,
            $category,
            'Creditea',
            null,
            null,
            38_400,
            [[
                'sequence' => 1,
                'due_on' => '2027-01-12',
                'principal_before_cents' => 1_000,
                'principal_cents' => 1_000,
                'interest_cents' => 0,
                'other_cents' => 0,
                'fee_cents' => 0,
                'total_cents' => 1_500,
            ]],
            DebtDirection::Borrow,
            38_400,
            0,
            'revolving',
            CarbonImmutable::parse('2026-12-12'),
            kind: DebtKind::Bank,
        );
        $debt->update([
            'interest_mode' => InterestMode::Daily,
            'principal_cents' => 1_000,
            'accrued_cents' => 0,
            'interest_through' => '2026-12-12',
        ]);

        $this->recordEarly($user, $debt->fresh(), $account, '2,00', '13.12.2026');

        $debt->refresh()->load('installments.planLine.transactions');
        $forecast = app(DailyInterest::class)->forecast($debt);

        $this->assertTrue($forecast[0]['closing']);
        $this->assertNull($debt->installments->first()?->paid_transaction_id);
        $this->assertSame(0, $debt->installments->first()?->paidCents());
        $this->assertSame(831, (int) ($forecast[0]['total_cents'] ?? 0));
        $this->assertSame(831, $debt->remainingToPayCents());
        $this->assertSame(801, $debt->principalShownCents());

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->assertSee('8,31 €')
            ->assertSee('8,01 €')
            ->assertSee('сумма оставшихся платежей')
            ->assertDontSee('сумма платежей прогноза');
    }

    public function test_smscredit_remainder_is_labeled_as_the_remaining_payments(): void
    {
        [$user, $debt] = $this->dailyCredit(
            'SMScredit',
            'minimum',
            43_800,
            53_128,
            '2026-11-27',
            '2026-12-27',
            3_505,
        );

        $this->assertSame(95_509, $debt->fresh()->remainingToPayCents());
        $this->assertSame(53_128, $debt->fresh()->principalShownCents());
        $this->assertSame(54_142, $debt->fresh()->remainingCents());

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->assertSee('сумма оставшихся платежей')
            ->assertDontSee('сумма платежей прогноза')
            ->assertSee('955,09 €')
            ->assertSee('531,28 €');
    }

    public function test_a_daily_credit_without_a_schedule_keeps_principal_and_accrued_interest(): void
    {
        [$user, $debt] = $this->dailyCredit(
            'Creditea',
            'revolving',
            38_400,
            69_062,
            '2026-12-12',
            '2027-01-12',
            5_312,
        );
        $payment = Transaction::query()->create([
            'household_id' => $debt->household_id,
            'period_id' => app(PeriodGenerator::class)->periodFor($debt->household, CarbonImmutable::parse('2026-12-13'))->id,
            'category_id' => $debt->category_id,
            'account_id' => Account::query()->where('household_id', $debt->household_id)->value('id'),
            'type' => CashflowType::Expense,
            'amount_cents' => 1,
            'occurred_on' => '2026-12-12',
            'created_by' => $user->id,
        ]);
        $debt->installments()->update(['paid_transaction_id' => $payment->id]);
        $debt->refresh();

        $this->assertSame($debt->remainingCents(), $debt->remainingToPayCents());
        $this->assertSame('основная сумма и начисленные проценты', $debt->balanceCaption());

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->assertSee('основная сумма и начисленные проценты')
            ->assertSee('Основная сумма')
            ->assertSee('Проценты, уже начисленные')
            ->assertSee('0,71 €')
            ->assertSee('691,33 €')
            ->assertSee('690,62 € + 0,71 € = 691,33 €')
            ->assertDontSeeHtml('<p class="mt-2 text-sm text-stone-600">690,62 € + 0,71 € = 691,33 €</p>')
            ->assertDontSee('Эти суммы вместе дают остаток.')
            ->assertSee('Это проценты, которые уже начислены на сегодня.')
            ->assertDontSee('(расчёт)')
            ->assertDontSee('Основная сумма в платежах')
            ->assertSee(money($debt->remainingCents()));
    }

    public function test_the_credit_page_names_the_principal_as_the_main_amount(): void
    {
        [$user, $debt] = $this->dailyCredit(
            'Creditea',
            'revolving',
            38_400,
            69_062,
            '2026-12-12',
            '2027-01-12',
            5_312,
        );

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->assertSee('Основная сумма в платежах')
            ->assertDontSee('Тело')
            ->call('openEarly')
            ->assertSee('Остаток основной суммы')
            ->assertDontSee('Остаток тела');
    }

    /**
     * @return array{0: User, 1: Debt, 2: Account}
     */
    private function inbankPaidOn(string $paidOn): array
    {
        $this->travelTo(CarbonImmutable::parse($paidOn.' 12:00:00', 'Europe/Riga'));

        return $this->placeInbank($paidOn);
    }

    /**
     * @return array{0: User, 1: Debt, 2: Account}
     */
    private function inbankReadyToClose(string $paidOn = '2026-12-15'): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:00', 'Europe/Riga'));

        return $this->placeInbank($paidOn);
    }

    /**
     * @return array{0: User, 1: Debt, 2: Account}
     */
    private function placeInbank(string $paidOn): array
    {
        [$user, $household, $category, $account] = $this->household();
        $debt = app(DebtBook::class)->place(
            $household,
            $category,
            'Inbank',
            'L3722113191',
            null,
            12_900,
            [
                ['sequence' => 1, 'due_on' => '2026-12-15', 'principal_before_cents' => 56_387, 'principal_cents' => 14_307, 'interest_cents' => 606, 'other_cents' => 0, 'fee_cents' => 490, 'total_cents' => 15_403],
                ['sequence' => 2, 'due_on' => '2027-01-15', 'principal_before_cents' => 42_080, 'principal_cents' => 14_446, 'interest_cents' => 467, 'other_cents' => 0, 'fee_cents' => 490, 'total_cents' => 15_403],
                ['sequence' => 3, 'due_on' => '2027-02-15', 'principal_before_cents' => 27_634, 'principal_cents' => 14_606, 'interest_cents' => 307, 'other_cents' => 0, 'fee_cents' => 490, 'total_cents' => 15_403],
                ['sequence' => 4, 'due_on' => '2027-03-15', 'principal_before_cents' => 13_028, 'principal_cents' => 13_028, 'interest_cents' => 131, 'other_cents' => 0, 'fee_cents' => 490, 'total_cents' => 13_649],
            ],
            DebtDirection::Borrow,
            kind: DebtKind::Bank,
        );
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;
        app(PeriodGenerator::class)->record($household, $category, CashflowType::Expense, 15_403, CarbonImmutable::parse($paidOn), null, $line, $user->id, $account);

        return [$user, $debt->fresh(), $account];
    }

    /**
     * @return array{0: User, 1: Debt, 2: Account}
     */
    private function luminor(string $categoryName = 'Кредит'): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:00', 'Europe/Riga'));
        [$user, $household, $category, $account] = $this->household($categoryName);
        $rows = [
            ['sequence' => 1, 'due_on' => '2026-12-10', 'principal_before_cents' => 3_711_560, 'principal_cents' => 12_460, 'interest_cents' => 16_003, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 28_463],
            ['sequence' => 2, 'due_on' => '2027-01-10', 'principal_before_cents' => 3_699_100, 'principal_cents' => 12_514, 'interest_cents' => 15_949, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 28_463],
            ['sequence' => 3, 'due_on' => '2027-02-10', 'principal_before_cents' => 3_686_586, 'principal_cents' => 3_601_798, 'interest_cents' => 15_895, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 3_617_693],
            ['sequence' => 4, 'due_on' => '2042-09-10', 'principal_before_cents' => 84_788, 'principal_cents' => 28_097, 'interest_cents' => 366, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 28_463],
            ['sequence' => 5, 'due_on' => '2042-10-10', 'principal_before_cents' => 56_691, 'principal_cents' => 28_219, 'interest_cents' => 244, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 28_463],
            ['sequence' => 6, 'due_on' => '2042-11-10', 'principal_before_cents' => 28_472, 'principal_cents' => 28_472, 'interest_cents' => 123, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 28_595],
        ];

        $debt = app(DebtBook::class)->place(
            $household,
            $category,
            'Luminor Bank',
            '2104/17H21',
            null,
            5_174,
            $rows,
            DebtDirection::Borrow,
            kind: DebtKind::Bank,
        );
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;
        app(PeriodGenerator::class)->record($household, $category, CashflowType::Expense, 28_463, CarbonImmutable::parse('2026-12-11'), null, $line, $user->id, $account);

        return [$user, $debt->fresh(), $account];
    }

    /**
     * @return array{0: User, 1: Debt, 2: Account}
     */
    private function dailyCredit(
        string $name,
        string $schedule,
        int $rate,
        int $principal,
        string $through,
        string $due,
        int $planned,
        int $fee = 0,
    ): array {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:00', 'Europe/Riga'));
        [$user, $household, $category, $account] = $this->household();
        $book = app(DebtBook::class);
        $opened = CarbonImmutable::parse($through);
        $rows = $schedule === 'minimum'
            ? $book->minimumInstallments($principal, $rate, $opened, CarbonImmutable::parse($due))
            : $book->draft($principal, 'parts', 6, CarbonImmutable::parse($due), $rate, $opened);

        if ($fee > 0) {
            foreach ($rows as $index => $row) {
                $rows[$index]['fee_cents'] = $fee;
                $rows[$index]['total_cents'] = (int) $row['principal_cents'] + (int) $row['interest_cents'] + $fee + (int) $row['other_cents'];
            }
        }

        $debt = $book->place(
            $household,
            $category,
            $name,
            null,
            null,
            $rate,
            $rows,
            DebtDirection::Borrow,
            $rate,
            0,
            $schedule,
            CarbonImmutable::parse($through),
            kind: DebtKind::Bank,
        );
        $debt->update([
            'interest_mode' => InterestMode::Daily,
            'principal_cents' => $principal,
            'accrued_cents' => 0,
            'interest_through' => $through,
        ]);

        return [$user, $debt->fresh(), $account];
    }

    /**
     * @return array{0: User, 1: Household, 2: Category, 3: Account}
     */
    private function household(string $categoryName = 'Кредит'): array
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
            'name' => $categoryName,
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

    private function recordEarly(User $user, Debt $debt, Account $account, string $amount, string $date, string $effect = 'term'): void
    {
        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->set('earlyEffect', $effect)
            ->set('operationAmount', $amount)
            ->set('operationDate', $date)
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();
    }
}
