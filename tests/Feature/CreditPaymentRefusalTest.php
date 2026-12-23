<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Enums\DebtDirection;
use App\Enums\DebtKind;
use App\Livewire\Budget\Dashboard;
use App\Models\Account;
use App\Models\Category;
use App\Models\Debt;
use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budget\DebtBook;
use App\Services\Budget\PeriodGenerator;
use App\Support\EarlyPayoff;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CreditPaymentRefusalTest extends TestCase
{
    use RefreshDatabase;

    public function test_quick_credit_payment_above_the_close_quote_is_a_form_error(): void
    {
        [$user, $debt, $account] = $this->inbankReadyToClose();
        $quote = app(EarlyPayoff::class)->quote($debt->fresh()->load('installments.planLine.transactions'));
        $tooMuchCents = $quote['total_cents'] + 10_000;

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('openQuick', 'expense')
            ->set('quickCategoryId', $debt->category_id)
            ->set('quickAccountId', $account->id)
            ->set('quickDate', '13/12/2026')
            ->set('quickAmount', Money::toInput($tooMuchCents))
            ->call('saveQuick')
            ->assertHasErrors(['quickAmount']);

        $this->assertSame(0, Transaction::query()->where('amount_cents', $tooMuchCents)->count());
        $this->assertSame($quote['principal_cents'], app(EarlyPayoff::class)->quote($debt->fresh())['principal_cents']);
    }

    public function test_plan_line_payment_above_the_close_quote_is_a_form_error(): void
    {
        [$user, $debt, $account] = $this->inbankReadyToClose();
        $this->travelTo(CarbonImmutable::parse('2027-01-16 12:00:00', 'Europe/Riga'));
        app(PeriodGenerator::class)->periodFor($debt->household, CarbonImmutable::parse('2027-01-16'));
        $quote = app(EarlyPayoff::class)->quote($debt->fresh()->load('installments.planLine.transactions', 'household'));
        $line = $debt->installments()->where('sequence', 2)->firstOrFail()->planLine;
        $line->update(['amount_cents' => $quote['total_cents'] + 10_000]);

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $line->period_id])
            ->test(Dashboard::class)
            ->call('payLine', $line->id)
            ->set('payAccountId', $account->id)
            ->call('payLine', $line->id)
            ->assertHasErrors();

        $this->assertSame(
            1,
            Transaction::query()->where('household_id', $debt->household_id)->where('category_id', $debt->category_id)->count(),
        );
    }

    /**
     * @return array{0: User, 1: Debt, 2: Account}
     */
    private function inbankReadyToClose(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 12:00:00', 'Europe/Riga'));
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
        app(PeriodGenerator::class)->record($household, $category, CashflowType::Expense, 15_403, CarbonImmutable::parse('2026-12-15'), null, $line, $user->id, $account);

        return [$user, $debt->fresh(), $account];
    }
}
