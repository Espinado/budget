<?php

namespace Tests\Feature;

use App\Enums\DebtDirection;
use App\Enums\InterestMode;
use App\Livewire\Budget\DebtShow;
use App\Models\Account;
use App\Models\Debt;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budget\DebtBook;
use App\Support\EarlyPayoff;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class EarlyPrepayKeepsInstallmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_partial_early_payment_keeps_the_next_installment_and_shortens_the_term(): void
    {
        [$user, $debt, $account] = $this->dailyCredit();
        $next = $debt->installments()->where('sequence', 1)->firstOrFail();
        $usual = (int) $next->total_cents;
        $openBefore = $debt->installments()->where('total_cents', '>', 0)->whereNull('paid_transaction_id')->count();
        $principalBefore = (int) $debt->fresh()->principal_cents;
        $laterBefore = (int) $debt->installments()->where('sequence', 2)->value('total_cents');

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->set('earlyEffect', EarlyPayoff::EFFECT_TERM)
            ->set('operationAmount', '20,00')
            ->set('operationDate', '20.11.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors()
            ->assertSee(Money::format($usual))
            ->assertDontSee('Оплачено 20,00 € из '.Money::format($usual));

        $debt->refresh()->load('installments.planLine.transactions');
        $current = $debt->installments->firstWhere('sequence', 1);
        $openAfter = $debt->installments->filter(fn ($row): bool => (int) $row->total_cents > 0 && $row->paid_transaction_id === null)->count();
        $payment = Transaction::query()->where('amount_cents', 2_000)->where('household_id', $user->currentHousehold()->id)->firstOrFail();

        $this->assertSame($usual, (int) $current->total_cents);
        $this->assertSame($usual, $current->outstandingCents());
        $this->assertSame(0, $current->paidCents());
        $this->assertNull($current->paid_transaction_id);
        $this->assertSame(2_000, (int) $payment->amount_cents);
        $this->assertNull($payment->plan_line_id);
        $this->assertLessThan($principalBefore, (int) $debt->principal_cents);
        $this->assertLessThanOrEqual($openBefore, $openAfter);
        $this->assertSame($laterBefore, (int) $debt->installments->firstWhere('sequence', 2)->total_cents);
        $this->assertSame($usual, (int) $current->planLine->amount_cents);
    }

    public function test_paying_the_kept_installment_after_a_partial_prepayment_closes_that_row(): void
    {
        [$user, $debt, $account] = $this->dailyCredit();
        $usual = (int) $debt->installments()->where('sequence', 1)->value('total_cents');

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->set('earlyEffect', EarlyPayoff::EFFECT_TERM)
            ->set('operationAmount', '20,00')
            ->set('operationDate', '20.11.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $this->travelTo(CarbonImmutable::parse('2026-11-21 12:00:00', 'Europe/Riga'));

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->call('chooseInstallment')
            ->set('payAccountId', $account->id)
            ->set('operationAmount', Money::toInput($usual))
            ->call('confirmPay')
            ->assertHasNoErrors();

        $current = $debt->fresh()->installments()->where('sequence', 1)->firstOrFail();
        $following = $debt->fresh()->installments()->where('sequence', 2)->firstOrFail();

        $this->assertNotNull($current->paid_transaction_id);
        $this->assertSame($usual, $current->paidCents());
        $this->assertSame(1, Transaction::query()->where('plan_line_id', $current->plan_line_id)->count());
        $this->assertNull(Transaction::query()->where('amount_cents', 2_000)->value('plan_line_id'));
        $this->assertSame((int) $following->total_cents, $following->outstandingCents());
    }

    public function test_reduce_payment_keeps_the_open_installment_and_recasts_later_payments(): void
    {
        [$user, $debt, $account] = $this->dailyCredit();
        $usual = (int) $debt->installments()->where('sequence', 1)->value('total_cents');
        $later = (int) $debt->installments()->where('sequence', 2)->value('total_cents');
        $openBefore = $debt->installments()->where('total_cents', '>', 0)->count();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->set('earlyEffect', EarlyPayoff::EFFECT_PAYMENT)
            ->set('operationAmount', '20,00')
            ->set('operationDate', '20.11.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $current = $debt->fresh()->installments()->where('sequence', 1)->firstOrFail();
        $next = $debt->fresh()->installments()->where('sequence', 2)->firstOrFail();

        $this->assertSame($usual, $current->outstandingCents());
        $this->assertNotSame($later, (int) $next->total_cents);
        $this->assertSame($openBefore, $debt->fresh()->installments()->where('total_cents', '>', 0)->count());
    }

    public function test_a_partial_pay_button_still_reduces_the_installment(): void
    {
        [$user, $debt, $account] = $this->dailyCredit();
        $usual = (int) $debt->installments()->where('sequence', 1)->value('total_cents');

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('chooseInstallment')
            ->set('payAccountId', $account->id)
            ->set('operationAmount', '20,00')
            ->call('confirmPay')
            ->assertHasNoErrors()
            ->assertSee('Оплачено 20,00 € из '.Money::format($usual));

        $current = $debt->fresh()->installments()->where('sequence', 1)->firstOrFail();

        $this->assertSame(2_000, $current->paidCents());
        $this->assertSame($usual - 2_000, $current->outstandingCents());
    }

    public function test_help_says_an_early_payment_does_not_reduce_the_next_installment(): void
    {
        $this->get('/help')
            ->assertOk()
            ->assertSee('Добровольный платёж идёт вне графика на текущую дату, уменьшает долг и не оплачивает плановую строку.')
            ->assertSee('Даже если он меньше ближайшего платежа, сумма ближайшего платежа не уменьшается.');

        $this->get('/contacts')
            ->assertOk()
            ->assertSee('Добровольный платёж идёт вне графика на текущую дату, уменьшает долг и не оплачивает плановую строку.');

        $this->withHeader('Accept-Language', 'lv')
            ->get('/help')
            ->assertOk()
            ->assertSee('Brīvprātīgs maksājums ir ārpus grafika pašreizējā datumā, samazina parādu un neapmaksā plānoto rindu.', false);

        $this->withHeader('Accept-Language', 'en')
            ->get('/contacts')
            ->assertOk()
            ->assertSee('A voluntary payment is outside the schedule on the current date, reduces the loan and does not pay the planned row.', false);

        app()->setLocale('ru');
    }

    /**
     * @return array{0: User, 1: Debt, 2: Account}
     */
    private function dailyCredit(): array
    {
        $this->seed(DemoBudgetSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $credit = $household->categories()->where('name', 'Кредит')->firstOrFail();
        $account = $household->accounts()->where('name', 'Luminor Debet')->firstOrFail();
        $book = app(DebtBook::class);
        $rows = $book->draft(100_000, 'fixed', 4, CarbonImmutable::parse('2026-11-20'), 12_000, CarbonImmutable::parse('2026-11-20'));
        $debt = $book->place(
            $household,
            $credit,
            'Январь',
            'JAN-PREPAY',
            null,
            12_000,
            $rows,
            DebtDirection::Borrow,
            12_000,
            0,
            'fixed',
        );
        $debt->update([
            'interest_mode' => InterestMode::Daily,
            'principal_cents' => 100_000,
            'accrued_cents' => 0,
            'interest_through' => '2026-11-20',
        ]);

        return [$user, $debt->fresh()->load('installments.planLine'), $account];
    }
}
