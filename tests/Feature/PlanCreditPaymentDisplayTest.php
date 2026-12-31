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
use App\Models\Debt;
use App\Models\Household;
use App\Models\PlanLine;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budget\DebtBook;
use App\Services\Budget\PeriodGenerator;
use App\Services\Budget\PeriodSummary;
use App\Support\EarlyPayoff;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PlanCreditPaymentDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_december_plan_names_an_early_payment_against_the_january_installment(): void
    {
        [$user, $debt, $account] = $this->januaryCredit();
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;
        $usual = (int) $line->amount_cents;

        $this->earlyPay($user, $debt, $account, '33,44');

        $payment = Transaction::query()->where('plan_line_id', $line->id)->firstOrFail();
        $december = app(PeriodGenerator::class)->periodFor($debt->household, CarbonImmutable::parse('2026-12-31'));
        $january = app(PeriodGenerator::class)->periodFor($debt->household, CarbonImmutable::parse('2027-01-15'));

        $this->assertSame('2026-12-31', $payment->occurred_on->toDateString());
        $this->assertSame((int) $december->id, (int) $payment->period_id);
        $this->assertSame((int) $january->id, (int) $line->period_id);
        $this->assertSame(1, PlanLine::query()->where('period_id', $january->id)->where('title', 'Январский')->count());
        $this->assertSame(0, PlanLine::query()->where('period_id', $december->id)->where('title', 'Январский')->count());

        $decemberPage = Livewire::actingAs($user)
            ->withQueryParams(['period' => $december->id])
            ->test(Dashboard::class)
            ->call('toggleCategory', $debt->category_id)
            ->assertSee('Январский')
            ->assertSee('31/12/2026')
            ->assertSee(Money::format(3_344))
            ->assertDontSee(Money::format($usual).' / '.Money::format($usual));

        $this->assertStringNotContainsString(
            $this->rowRatio(Money::format(3_344), Money::format($usual)),
            $decemberPage->html(),
        );

        $januaryPage = Livewire::actingAs($user)
            ->withQueryParams(['period' => $january->id])
            ->test(Dashboard::class)
            ->call('toggleCategory', $debt->category_id)
            ->assertSee('Январский')
            ->call('toggleDeals', $line->id)
            ->assertSee('31/12/2026')
            ->assertSee(Money::format(3_344));

        $this->assertStringContainsString(
            $this->rowRatio(Money::format(0), Money::format($usual)),
            $januaryPage->html(),
        );
        $this->assertStringNotContainsString(
            $this->rowRatio(Money::format(3_344), Money::format($usual)),
            $januaryPage->html(),
        );
        $this->assertSame($usual, $line->fresh()->installment->outstandingCents());
        $this->assertSame(
            $usual,
            app(PeriodSummary::class)->groups($january->fresh())->first(fn ($group) => $group->category->name === 'Кредит')->outstanding(),
        );
    }

    public function test_a_same_month_credit_payment_stays_on_that_credit_row(): void
    {
        [$user, $debt, $account] = $this->decemberCredit();
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;
        $usual = (int) $line->amount_cents;

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('startPay')
            ->set('payAccountId', $account->id)
            ->call('payLine')
            ->assertHasNoErrors();

        $period = app(PeriodGenerator::class)->periodFor($debt->household, CarbonImmutable::parse('2026-12-15'));

        $page = Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('toggleCategory', $debt->category_id)
            ->assertSee('Декабрьский')
            ->call('toggleDeals', $line->id)
            ->assertSee('15/12/2026')
            ->assertSee(Money::format($usual));

        $this->assertStringContainsString(
            $this->rowRatio(Money::format($usual), Money::format($usual)),
            $page->html(),
        );
        $this->assertSame(0, $line->fresh()->installment->outstandingCents());
    }

    public function test_a_partial_pay_ahead_still_covers_the_later_installment(): void
    {
        [$user, $debt, $account] = $this->januaryCredit();
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;
        $usual = (int) $line->amount_cents;

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openParts')
            ->set('operationAmount', '10,00')
            ->set('operationDate', '31.12.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $december = app(PeriodGenerator::class)->periodFor($debt->household, CarbonImmutable::parse('2026-12-31'));
        $january = app(PeriodGenerator::class)->periodFor($debt->household, CarbonImmutable::parse('2027-01-15'));

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $december->id])
            ->test(Dashboard::class)
            ->call('toggleCategory', $debt->category_id)
            ->assertSee('Январский')
            ->assertSee('31/12/2026')
            ->assertSee(Money::format(1_000));

        $januaryPage = Livewire::actingAs($user)
            ->withQueryParams(['period' => $january->id])
            ->test(Dashboard::class)
            ->call('toggleCategory', $debt->category_id)
            ->assertSee('Январский');

        $this->assertStringContainsString(
            $this->rowRatio(Money::format(1_000), Money::format($usual)),
            $januaryPage->html(),
        );
        $this->assertSame($usual - 1_000, $line->fresh()->installment->outstandingCents());
    }

    public function test_help_says_a_credit_payment_is_named_on_the_month_it_was_recorded(): void
    {
        $sentence = 'Платёж по кредиту из раздела долгов виден на плане того месяца, в котором его записали: название кредита, дата и сумма.';

        $this->get('/help')
            ->assertOk()
            ->assertSee($sentence)
            ->assertSee('Досрочная оплата на плане не считается оплатой этой строки: строка по-прежнему показывает полную сумму платежа.');

        $this->get('/contacts')
            ->assertOk()
            ->assertSee($sentence);

        $this->withHeader('Accept-Language', 'lv')
            ->get('/help')
            ->assertOk()
            ->assertSee('Kredīta maksājums no parādu sadaļas ir redzams tā mēneša plānā, kurā tas ierakstīts: kredīta nosaukums, datums un summa.', false);

        $this->withHeader('Accept-Language', 'en')
            ->get('/contacts')
            ->assertOk()
            ->assertSee('A credit payment from the debts section is shown on the plan of the month where it was recorded: the credit name, the date and the amount.', false);

        app()->setLocale('ru');
    }

    private function rowRatio(string $actual, string $planned): string
    {
        return $actual.'</span>'."\n".'            <span class="budget-plan">/ '.$planned;
    }

    private function earlyPay(User $user, Debt $debt, Account $account, string $amount): void
    {
        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->set('earlyEffect', EarlyPayoff::EFFECT_TERM)
            ->set('operationAmount', $amount)
            ->set('operationDate', '31.12.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();
    }

    /**
     * @return array{0: User, 1: Debt, 2: Account}
     */
    private function januaryCredit(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31 12:00:00', 'Europe/Riga'));
        [$user, $household, $category, $account] = $this->household();
        $debt = app(DebtBook::class)->place(
            $household,
            $category,
            'Январский',
            null,
            null,
            0,
            [
                ['sequence' => 1, 'due_on' => '2027-01-15', 'principal_before_cents' => 22_000, 'principal_cents' => 10_000, 'interest_cents' => 1_169, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 11_169],
                ['sequence' => 2, 'due_on' => '2027-02-15', 'principal_before_cents' => 12_000, 'principal_cents' => 10_000, 'interest_cents' => 800, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 10_800],
                ['sequence' => 3, 'due_on' => '2027-03-15', 'principal_before_cents' => 2_000, 'principal_cents' => 2_000, 'interest_cents' => 100, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 2_100],
            ],
            DebtDirection::Borrow,
            kind: DebtKind::Bank,
        );

        return [$user, $debt->fresh(), $account];
    }

    /**
     * @return array{0: User, 1: Debt, 2: Account}
     */
    private function decemberCredit(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'Europe/Riga'));
        [$user, $household, $category, $account] = $this->household();
        $debt = app(DebtBook::class)->place(
            $household,
            $category,
            'Декабрьский',
            null,
            null,
            0,
            [
                ['sequence' => 1, 'due_on' => '2026-12-15', 'principal_before_cents' => 9_000, 'principal_cents' => 5_312, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 5_312],
                ['sequence' => 2, 'due_on' => '2027-01-15', 'principal_before_cents' => 3_688, 'principal_cents' => 3_688, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 3_688],
            ],
            DebtDirection::Borrow,
            kind: DebtKind::Bank,
        );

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
        app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2026-12-15'));

        return [$user, $household, $category, $account];
    }
}
