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

        $payment = Transaction::query()->where('household_id', $debt->household_id)->where('amount_cents', 3_344)->firstOrFail();
        $this->assertNull($payment->plan_line_id);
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
            ->assertDontSee('31/12/2026')
            ->assertDontSee(Money::format(3_344));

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
            ->call('chooseInstallment')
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

    public function test_a_later_credit_payment_is_listed_under_the_credit_that_was_paid(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31 12:00:00', 'Europe/Riga'));
        [$user, $household, $category, $account] = $this->household();
        $creditea = $this->credit($household, $category, 'Creditea', '2026-12-12', 5_312, '2027-01-12', 11_169);
        $this->credit($household, $category, 'Inbank', '2026-12-15', 15_403, '2027-01-15', 15_403);
        $sms = $this->credit($household, $category, 'SMScredit', '2026-12-27', 7_032, '2027-01-27', 7_032);
        $decemberLine = $creditea->installments()->where('sequence', 1)->firstOrFail()->planLine;
        $smsLine = $sms->installments()->where('sequence', 1)->firstOrFail()->planLine;
        $januaryLine = $creditea->installments()->where('sequence', 2)->firstOrFail()->planLine;

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $creditea])
            ->call('chooseInstallment')
            ->set('payAccountId', $account->id)
            ->call('payLine')
            ->assertHasNoErrors();

        $this->earlyPay($user, $creditea->fresh(), $account, '33,44');

        $payment = Transaction::query()->where('household_id', $household->id)->where('amount_cents', 3_344)->firstOrFail();
        $this->assertNull($payment->plan_line_id);
        $december = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2026-12-31'));

        $page = Livewire::actingAs($user)
            ->withQueryParams(['period' => $december->id])
            ->test(Dashboard::class)
            ->call('toggleCategory', $category->id)
            ->call('toggleDeals', $decemberLine->id)
            ->assertSee('Creditea')
            ->assertSee('SMScredit')
            ->assertSee('31/12/2026')
            ->assertSee(Money::format(3_344));

        $html = $page->html();
        $crediteaAt = strpos($html, 'wire:key="line-'.$decemberLine->id.'"');
        $paymentAt = strpos($html, 'wire:key="deal-'.$payment->id.'"');
        $smsAt = strpos($html, 'wire:key="line-'.$smsLine->id.'"');

        $this->assertNotFalse($crediteaAt);
        $this->assertNotFalse($paymentAt);
        $this->assertNotFalse($smsAt);
        $this->assertTrue($crediteaAt < $paymentAt);
        $this->assertTrue($paymentAt < $smsAt);
        $this->assertStringContainsString(
            $this->rowRatio(Money::format(8_656), Money::format(5_312)),
            $html,
        );
        $this->assertStringContainsString('wire:key="line-'.$decemberLine->id.'" class="budget-nested budget-over-plan"', $html);
        $this->assertStringContainsString($this->rowRatio(Money::format(8_656), Money::format(27_747)), $html);
        $this->assertSame(11_169, $januaryLine->fresh()->installment->outstandingCents());
        $this->assertSame(0, Transaction::query()->where('plan_line_id', $januaryLine->id)->count());
        $this->assertSame((int) $creditea->id, (int) $januaryLine->fresh()->installment->debt_id);
        $this->assertSame(0, Transaction::query()->where('plan_line_id', $smsLine->id)->where('amount_cents', 3_344)->count());
    }

    public function test_credits_section_and_plan_row_payments_stay_on_the_paid_credit(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'Europe/Riga'));
        [$user, $household, $category, $account] = $this->household();
        $creditea = $this->credit($household, $category, 'Creditea', '2026-12-12', 5_312, '2027-01-12', 11_169);
        $inbank = $this->credit($household, $category, 'Inbank', '2026-12-15', 15_403, '2027-01-15', 15_403);
        $sms = $this->credit($household, $category, 'SMScredit', '2026-12-27', 7_032, '2027-01-27', 7_032);
        $crediteaLine = $creditea->installments()->where('sequence', 1)->firstOrFail()->planLine;
        $inbankLine = $inbank->installments()->where('sequence', 1)->firstOrFail()->planLine;
        $smsLine = $sms->installments()->where('sequence', 1)->firstOrFail()->planLine;
        $december = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2026-12-15'));

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $creditea])
            ->call('openParts')
            ->set('operationAmount', '10,00')
            ->set('operationDate', '15.12.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $crediteaPayment = Transaction::query()->where('plan_line_id', $crediteaLine->id)->firstOrFail();

        $this->assertSame(1_000, (int) $crediteaPayment->amount_cents);
        $this->assertSame((int) $creditea->id, (int) $crediteaLine->fresh()->installment->debt_id);
        $this->assertSame(0, Transaction::query()->where('plan_line_id', $smsLine->id)->count());
        $this->assertSame(7_032, $sms->installments()->where('sequence', 1)->firstOrFail()->outstandingCents());

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $december->id])
            ->test(Dashboard::class)
            ->call('toggleDetail', $smsLine->id)
            ->set('operationAmount', '12,00')
            ->set('operationDate', '15.12.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $smsPayment = Transaction::query()->where('plan_line_id', $smsLine->id)->firstOrFail();

        $this->assertSame(1_200, (int) $smsPayment->amount_cents);
        $this->assertSame((int) $sms->id, (int) $smsLine->fresh()->installment->debt_id);
        $this->assertSame(1, Transaction::query()->where('plan_line_id', $crediteaLine->id)->count());
        $this->assertSame(1_000, (int) Transaction::query()->where('plan_line_id', $crediteaLine->id)->sum('amount_cents'));
        $this->assertSame(4_312, $creditea->installments()->where('sequence', 1)->firstOrFail()->outstandingCents());
        $this->assertSame(5_832, $sms->installments()->where('sequence', 1)->firstOrFail()->outstandingCents());
        $this->assertSame(0, Transaction::query()->where('plan_line_id', $crediteaLine->id)->where('amount_cents', 1_200)->count());
        $this->assertSame(0, Transaction::query()->where('plan_line_id', $smsLine->id)->where('amount_cents', 1_000)->count());
        $this->assertSame(15_403, $inbank->installments()->where('sequence', 1)->firstOrFail()->outstandingCents());
        $this->assertSame(0, Transaction::query()->where('plan_line_id', $inbankLine->id)->count());

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $december->id])
            ->test(Dashboard::class)
            ->call('payLine', $inbankLine->id)
            ->set('payAccountId', $account->id)
            ->call('payLine', $inbankLine->id)
            ->assertHasNoErrors();

        $inbankPayment = Transaction::query()->where('plan_line_id', $inbankLine->id)->firstOrFail();

        $this->assertSame(15_403, (int) $inbankPayment->amount_cents);
        $this->assertSame((int) $inbank->id, (int) $inbankLine->fresh()->installment->debt_id);
        $this->assertSame(0, $inbank->installments()->where('sequence', 1)->firstOrFail()->outstandingCents());
        $this->assertSame(4_312, $creditea->installments()->where('sequence', 1)->firstOrFail()->outstandingCents());
        $this->assertSame(5_832, $sms->installments()->where('sequence', 1)->firstOrFail()->outstandingCents());
        $this->assertSame(1, Transaction::query()->where('plan_line_id', $crediteaLine->id)->count());
        $this->assertSame(1, Transaction::query()->where('plan_line_id', $smsLine->id)->count());
        $this->assertSame(0, Transaction::query()->where('plan_line_id', $crediteaLine->id)->whereKey($inbankPayment->id)->count());
        $this->assertSame(0, Transaction::query()->where('plan_line_id', $smsLine->id)->whereKey($inbankPayment->id)->count());

        $crediteaPage = Livewire::actingAs($user)
            ->withQueryParams(['period' => $december->id])
            ->test(Dashboard::class)
            ->call('toggleCategory', $category->id)
            ->call('toggleDeals', $crediteaLine->id)
            ->assertSee(Money::format(1_000));

        $crediteaHtml = $crediteaPage->html();
        $crediteaAt = strpos($crediteaHtml, 'wire:key="line-'.$crediteaLine->id.'"');
        $crediteaDealAt = strpos($crediteaHtml, 'wire:key="deal-'.$crediteaPayment->id.'"');
        $inbankAt = strpos($crediteaHtml, 'wire:key="line-'.$inbankLine->id.'"');

        $this->assertNotFalse($crediteaAt);
        $this->assertNotFalse($crediteaDealAt);
        $this->assertNotFalse($inbankAt);
        $this->assertTrue($crediteaAt < $crediteaDealAt);
        $this->assertTrue($crediteaDealAt < $inbankAt);
        $this->assertStringNotContainsString('wire:key="deal-'.$smsPayment->id.'"', $crediteaHtml);
        $this->assertStringNotContainsString('wire:key="deal-'.$inbankPayment->id.'"', $crediteaHtml);

        $smsPage = Livewire::actingAs($user)
            ->withQueryParams(['period' => $december->id])
            ->test(Dashboard::class)
            ->call('toggleCategory', $category->id)
            ->call('toggleDeals', $smsLine->id)
            ->assertSee(Money::format(1_200));

        $smsHtml = $smsPage->html();
        $smsAt = strpos($smsHtml, 'wire:key="line-'.$smsLine->id.'"');
        $smsDealAt = strpos($smsHtml, 'wire:key="deal-'.$smsPayment->id.'"');

        $this->assertNotFalse($smsAt);
        $this->assertNotFalse($smsDealAt);
        $this->assertTrue($smsAt < $smsDealAt);
        $this->assertStringNotContainsString('wire:key="deal-'.$crediteaPayment->id.'"', $smsHtml);
        $this->assertStringNotContainsString('wire:key="deal-'.$inbankPayment->id.'"', $smsHtml);

        $inbankPage = Livewire::actingAs($user)
            ->withQueryParams(['period' => $december->id])
            ->test(Dashboard::class)
            ->call('toggleCategory', $category->id)
            ->call('toggleDeals', $inbankLine->id)
            ->assertSee(Money::format(15_403));

        $inbankHtml = $inbankPage->html();
        $inbankAt = strpos($inbankHtml, 'wire:key="line-'.$inbankLine->id.'"');
        $inbankDealAt = strpos($inbankHtml, 'wire:key="deal-'.$inbankPayment->id.'"');
        $smsAt = strpos($inbankHtml, 'wire:key="line-'.$smsLine->id.'"');

        $this->assertNotFalse($inbankAt);
        $this->assertNotFalse($inbankDealAt);
        $this->assertNotFalse($smsAt);
        $this->assertTrue($inbankAt < $inbankDealAt);
        $this->assertTrue($inbankDealAt < $smsAt);
        $this->assertStringNotContainsString('wire:key="deal-'.$crediteaPayment->id.'"', $inbankHtml);
        $this->assertStringNotContainsString('wire:key="deal-'.$smsPayment->id.'"', $inbankHtml);
    }

    public function test_help_says_a_credit_payment_is_named_on_the_month_it_was_recorded(): void
    {
        $sentence = 'Платёж по кредиту из раздела долгов виден под этим кредитом на плане того месяца, в котором его записали: название кредита, дата и сумма.';

        $this->get('/help')
            ->assertOk()
            ->assertSee($sentence)
            ->assertSee('Добровольный платёж на плане стоит у строки этого кредита на дату оплаты и входит в факт этой строки.')
            ->assertSee('Если факт больше плана строки, строка показывает перерасход.');

        $this->get('/contacts')
            ->assertOk()
            ->assertSee($sentence);

        $this->withHeader('Accept-Language', 'lv')
            ->get('/help')
            ->assertOk()
            ->assertSee('Kredīta maksājums no parādu sadaļas ir redzams zem šī kredīta tā mēneša plānā, kurā tas ierakstīts: kredīta nosaukums, datums un summa.', false);

        $this->withHeader('Accept-Language', 'en')
            ->get('/contacts')
            ->assertOk()
            ->assertSee('A credit payment from the debts section is shown under that credit on the plan of the month where it was recorded: the credit name, the date and the amount.', false);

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

    private function credit(
        Household $household,
        Category $category,
        string $name,
        string $decemberDue,
        int $decemberCents,
        string $januaryDue,
        int $januaryCents,
    ): Debt {
        return app(DebtBook::class)->place(
            $household,
            $category,
            $name,
            null,
            null,
            0,
            [
                ['sequence' => 1, 'due_on' => $decemberDue, 'principal_before_cents' => $decemberCents + ($januaryCents * 2), 'principal_cents' => $decemberCents, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => $decemberCents],
                ['sequence' => 2, 'due_on' => $januaryDue, 'principal_before_cents' => $januaryCents * 2, 'principal_cents' => $januaryCents, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => $januaryCents],
                ['sequence' => 3, 'due_on' => '2027-02-12', 'principal_before_cents' => $januaryCents, 'principal_cents' => $januaryCents, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => $januaryCents],
            ],
            DebtDirection::Borrow,
            kind: DebtKind::Bank,
        )->fresh();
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
