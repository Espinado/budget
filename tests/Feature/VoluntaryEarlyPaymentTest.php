<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Enums\DebtDirection;
use App\Enums\DebtKind;
use App\Livewire\Budget\Dashboard;
use App\Livewire\Budget\DebtShow;
use App\Models\Account;
use App\Models\Category;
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

class VoluntaryEarlyPaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_voluntary_payment_counts_in_each_credit_row_fact_and_marks_overspend(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31 12:00:00', 'Europe/Riga'));
        [$user, $household, $category, $account] = $this->household();
        $creditea = $this->credit($household, $category, 'Creditea', 5_312, 11_169);
        $inbank = $this->credit($household, $category, 'Inbank', 15_403, 15_403);
        $crediteaLine = $creditea->installments()->where('sequence', 1)->firstOrFail()->planLine;
        $inbankLine = $inbank->installments()->where('sequence', 1)->firstOrFail()->planLine;
        $januaryLine = $creditea->installments()->where('sequence', 2)->firstOrFail()->planLine;

        $this->payInstallment($user, $creditea, $account);
        $this->payInstallment($user, $inbank, $account);
        $this->voluntaryPay($user, $creditea->fresh(), $account, '33,44');
        $this->voluntaryPay($user, $inbank->fresh(), $account, '10,00');

        $crediteaPayment = Transaction::query()->where('household_id', $household->id)->where('amount_cents', 3_344)->firstOrFail();
        $inbankPayment = Transaction::query()->where('household_id', $household->id)->where('amount_cents', 1_000)->firstOrFail();
        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2026-12-31'));

        $this->assertNull($crediteaPayment->plan_line_id);
        $this->assertNull($inbankPayment->plan_line_id);
        $this->assertSame('2026-12-31', $crediteaPayment->occurred_on->toDateString());
        $this->assertSame(11_169, $januaryLine->fresh()->installment->outstandingCents());
        $this->assertNull($januaryLine->fresh()->installment->paid_transaction_id);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $creditea->fresh()])
            ->assertSee('Оплатить')
            ->assertSee('111,69 €');

        $html = Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('toggleCategory', $category->id)
            ->html();

        $this->assertStringContainsString($this->rowRatio(Money::format(8_656), Money::format(5_312)), $html);
        $this->assertStringContainsString($this->rowRatio(Money::format(16_403), Money::format(15_403)), $html);
        $this->assertStringContainsString('wire:key="line-'.$crediteaLine->id.'" class="budget-nested budget-over-plan"', $html);
        $this->assertStringContainsString('wire:key="line-'.$inbankLine->id.'" class="budget-nested budget-over-plan"', $html);
        $this->assertMatchesRegularExpression('/budget-parent budget-over-plan[\s\S]{0,1200}Кредит/', $html);
    }

    public function test_the_credit_card_opens_one_pay_button_with_three_actions(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31 12:00:00', 'Europe/Riga'));
        [$user, $household, $category, $account] = $this->household();
        $debt = $this->credit($household, $category, 'Creditea', 5_312, 11_169);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->assertSee('Оплатить')
            ->assertDontSee('Досрочно')
            ->call('startPay')
            ->assertSee('Добровольный платёж')
            ->assertSee('Закрыть кредит полностью')
            ->assertSee('Оплатить ежемесячный платёж')
            ->call('chooseVoluntary')
            ->assertSet('operationDate', '2026-12-31')
            ->set('operationAmount', '33,44')
            ->assertSee('Сократить срок')
            ->assertSee('Уменьшить платёж');
    }

    private function payInstallment(User $user, $debt, Account $account): void
    {
        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('chooseInstallment')
            ->set('payAccountId', $account->id)
            ->call('payLine')
            ->assertHasNoErrors();
    }

    private function voluntaryPay(User $user, $debt, Account $account, string $amount): void
    {
        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('chooseVoluntary')
            ->set('earlyEffect', EarlyPayoff::EFFECT_TERM)
            ->set('operationAmount', $amount)
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();
    }

    private function rowRatio(string $actual, string $planned): string
    {
        return $actual.'</span>'."\n".'            <span class="budget-plan">/ '.$planned;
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
        app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2026-12-15'));

        return [$user, $household, $category, $account];
    }

    private function credit(Household $household, Category $category, string $name, int $decemberCents, int $januaryCents)
    {
        return app(DebtBook::class)->place(
            $household,
            $category,
            $name,
            null,
            null,
            0,
            [
                ['sequence' => 1, 'due_on' => '2026-12-12', 'principal_before_cents' => $decemberCents + ($januaryCents * 2), 'principal_cents' => $decemberCents, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => $decemberCents],
                ['sequence' => 2, 'due_on' => '2027-01-12', 'principal_before_cents' => $januaryCents * 2, 'principal_cents' => $januaryCents, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => $januaryCents],
                ['sequence' => 3, 'due_on' => '2027-02-12', 'principal_before_cents' => $januaryCents, 'principal_cents' => $januaryCents, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => $januaryCents],
            ],
            DebtDirection::Borrow,
            kind: DebtKind::Bank,
        )->fresh();
    }
}
