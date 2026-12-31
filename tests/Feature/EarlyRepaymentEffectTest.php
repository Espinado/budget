<?php

namespace Tests\Feature;

use App\Enums\DebtDirection;
use App\Enums\InterestMode;
use App\Livewire\Budget\Dashboard;
use App\Livewire\Budget\DebtShow;
use App\Models\Account;
use App\Models\Debt;
use App\Models\PlanLine;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budget\DebtBook;
use App\Services\Budget\PeriodGenerator;
use App\Support\CreditCalculator;
use App\Support\DailyInterest;
use App\Support\EarlyPayoff;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class EarlyRepaymentEffectTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_default_early_choice_shortens_the_term_and_keeps_the_payment(): void
    {
        [$user, $debt, $line, $account] = $this->zeroRateLoan();
        $preview = app(EarlyPayoff::class)->preview(
            $debt->fresh()->load('installments.planLine.transactions'),
            8_000,
            CarbonImmutable::parse('2026-11-15'),
            null,
            false,
        );

        $this->assertTrue($preview['applies']);
        $this->assertSame(EarlyPayoff::EFFECT_TERM, $preview['effect']);
        $this->assertSame(1_000, $preview['principal_cents']);
        $this->assertSame(1, $preview['months']);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->set('operationAmount', '80,00')
            ->assertSee('Сократить срок')
            ->assertSee('Уменьшить платёж')
            ->assertSee('С учётом досрочного взноса')
            ->assertSee('платёж прежний')
            ->set('earlyEffect', 'payment')
            ->assertSee('срок прежний')
            ->set('earlyEffect', 'term')
            ->set('operationDate', '15.11.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors()
            ->assertSee('График пересчитан: сокращён срок')
            ->tap(fn ($page) => $this->assertScheduleNoticeLivesInTooltip($page->html()));

        $debt->refresh();
        $open = $debt->installments()->where('total_cents', '>', 0)->whereNull('paid_transaction_id')->orderBy('sequence')->get();

        $this->assertCount(1, $open);
        $this->assertSame($preview['payment_cents'], (int) $open[0]->total_cents);
        $this->assertSame(0, Transaction::query()->where('plan_line_id', $line->id)->count());
        $this->assertNull(Transaction::query()->where('amount_cents', 8_000)->value('plan_line_id'));
    }

    public function test_shortening_the_term_keeps_the_next_payment_and_undo_restores_the_schedule(): void
    {
        [$user, $debt, $line, $account] = $this->zeroRateLoan();
        $before = $this->snapshot($debt);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->set('earlyEffect', 'term')
            ->set('operationAmount', '80,00')
            ->set('operationDate', '15.11.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $open = $debt->fresh()->installments()->where('total_cents', '>', 0)->whereNull('paid_transaction_id')->orderBy('sequence')->get();
        $this->assertCount(1, $open);
        $this->assertSame(1_000, (int) $open[0]->total_cents);

        $payment = Transaction::query()->where('amount_cents', 8_000)->firstOrFail();
        $this->assertNull($payment->plan_line_id);

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('deleteTransaction', $payment->id);

        $this->assertSame($before, $this->snapshot($debt->fresh()));
    }

    public function test_a_plan_overpayment_uses_the_remembered_choice_and_edit_or_delete_restores_the_schedule(): void
    {
        [$user, $debt, $line, $account] = $this->zeroRateLoan();
        $before = $this->snapshot($debt);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->set('earlyEffect', 'term');

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $line->period_id])
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->set('operationAmount', '80')
            ->set('operationDate', '15.11.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors()
            ->assertDontSee('График пересчитан: сокращён срок')
            ->assertDontSee('Пояснение: пересчёт после оплаты')
            ->assertSee('10,00 €');

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->assertSee('График пересчитан: сокращён срок')
            ->tap(fn ($page) => $this->assertScheduleNoticeLivesInTooltip($page->html()));

        $open = $debt->fresh()->installments()->where('total_cents', '>', 0)->whereNull('paid_transaction_id')->get();
        $this->assertCount(1, $open);
        $this->assertSame(1, PlanLine::query()->where('title', $debt->counterparty)->where('amount_cents', '>', 0)->whereDoesntHave('transactions')->count());

        $payment = Transaction::query()->where('plan_line_id', $line->id)->firstOrFail();

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $line->period_id])
            ->test(Dashboard::class)
            ->call('editTransaction', $payment->id)
            ->set('editAmount', '30,00')
            ->set('editDate', '15.11.2026')
            ->set('editCategoryId', $line->category_id)
            ->set('editAccountId', $account->id)
            ->call('saveEditedTransaction')
            ->assertHasNoErrors();

        $restored = $this->snapshot($debt->fresh());
        $this->assertSame(6_000, $restored['remaining']);
        $this->assertSame($before['rows'][1], $restored['rows'][1]);
        $this->assertSame($before['rows'][2], $restored['rows'][2]);
        $this->assertNotNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $line->period_id])
            ->test(Dashboard::class)
            ->call('editTransaction', $payment->id)
            ->set('editAmount', '80,00')
            ->set('editDate', '15.11.2026')
            ->set('editCategoryId', $line->category_id)
            ->set('editAccountId', $account->id)
            ->call('saveEditedTransaction')
            ->assertHasNoErrors();

        $this->assertCount(1, $debt->fresh()->installments()->where('total_cents', '>', 0)->whereNull('paid_transaction_id')->get());

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('deleteTransaction', $payment->id);

        $this->assertSame($before, $this->snapshot($debt->fresh()));
        $this->assertNull($debt->fresh()->prepay_log);
    }

    public function test_a_plan_overpayment_without_a_choice_shortens_the_term(): void
    {
        [$user, $debt, $line, $account] = $this->zeroRateLoan();
        $preview = app(EarlyPayoff::class)->preview(
            $debt->fresh()->load('installments.planLine.transactions'),
            8_000,
            CarbonImmutable::parse('2026-11-15'),
        );

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $line->period_id])
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->set('operationAmount', '80')
            ->set('operationDate', '15.11.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors()
            ->assertDontSee('График пересчитан: сокращён срок')
            ->assertDontSee('Пояснение: пересчёт после оплаты');

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->assertSee('График пересчитан: сокращён срок')
            ->tap(fn ($page) => $this->assertScheduleNoticeLivesInTooltip($page->html()));

        $open = $debt->fresh()->installments()->where('total_cents', '>', 0)->whereNull('paid_transaction_id')->orderBy('sequence')->get();

        $this->assertCount(1, $open);
        $this->assertSame($preview['payment_cents'], (int) $open[0]->total_cents);
        $this->assertSame(1, Transaction::query()->where('plan_line_id', $line->id)->count());
    }

    public function test_editing_a_credit_payment_onto_another_category_is_not_capped_by_the_old_payoff(): void
    {
        [$user, $debt, $line, $account] = $this->zeroRateLoan();
        $food = $user->currentHousehold()->categories()->where('name', 'Питание')->firstOrFail();

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $line->period_id])
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->set('operationAmount', '30')
            ->set('operationDate', '15.11.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $payment = Transaction::query()->where('plan_line_id', $line->id)->firstOrFail();

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $line->period_id])
            ->test(Dashboard::class)
            ->call('editTransaction', $payment->id)
            ->set('editAmount', '100,00')
            ->set('editDate', '15.11.2026')
            ->set('editCategoryId', $food->id)
            ->set('editAccountId', $account->id)
            ->call('saveEditedTransaction')
            ->assertHasNoErrors();

        $payment->refresh();
        $this->assertNull($payment->plan_line_id);
        $this->assertSame($food->id, (int) $payment->category_id);
        $this->assertSame(10_000, (int) $payment->amount_cents);
        $this->assertNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));
        $this->assertSame(9_000, $debt->fresh()->remainingCents());

        $later = app(PeriodGenerator::class)->record(
            $user->currentHousehold(),
            $line->category,
            $payment->type,
            3_000,
            CarbonImmutable::parse('2026-11-15'),
            null,
            $line->fresh(),
            $user->id,
            $account,
        );

        app(PeriodGenerator::class)->revise(
            $later,
            $line->category,
            10_000,
            CarbonImmutable::parse('2026-12-15'),
            null,
            $account,
        );

        $later->refresh();
        $this->assertNull($later->plan_line_id);
        $this->assertSame('2026-12-15', $later->occurred_on->toDateString());
        $this->assertNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));
    }

    public function test_a_plan_amount_below_the_payment_waits_and_a_closing_amount_needs_no_choice(): void
    {
        [$user, $debt, $line, $account] = $this->zeroRateLoan();
        $before = $this->snapshot($debt);

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $line->period_id])
            ->test(Dashboard::class)
            ->call('toggleDetail', $line->id)
            ->set('operationAmount', '10')
            ->set('operationDate', '15.11.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $after = $this->snapshot($debt->fresh());
        $forecast = app(DailyInterest::class)->forecast($debt->fresh(['installments.planLine.transactions', 'household']));
        $this->assertNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));
        $this->assertSame(8_000, $debt->fresh()->principalShownCents());
        $this->assertSame($forecast[1]['principal_before_cents'], $after['rows'][1]['principal_before']);
        $this->assertSame($forecast[2]['total_cents'], $after['rows'][2]['total']);
        $this->assertNotSame($before['rows'], $after['rows']);

        $quote = app(EarlyPayoff::class)->quote($debt->fresh()->load('installments.planLine.transactions'));
        $close = Money::toInput($quote['total_cents']);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->call('openEarly')
            ->set('operationAmount', $close)
            ->assertDontSee('wire:click="$set(\'earlyEffect\', \'payment\')"', false)
            ->assertSee('Кредит закроется.');
    }

    public function test_reducing_the_payment_matches_the_term_change_annuity_and_keeps_a_leasing_buyout(): void
    {
        [$user, $debt, $account] = $this->annuityLoan(20_000);
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;
        $principal = (int) $debt->installments()->where('sequence', 2)->value('principal_before_cents');
        $extra = 10_000;
        $balance = $principal - $extra;
        $payment = app(CreditCalculator::class)->annuity($balance - 20_000, 3, 6_000)
            + app(CreditCalculator::class)->interest(20_000, 6_000);
        $amount = Money::toInput((int) $line->amount_cents + $extra);

        $preview = app(EarlyPayoff::class)->preview(
            $debt->fresh()->load('installments.planLine.transactions'),
            (int) $line->amount_cents + $extra,
            CarbonImmutable::parse('2026-11-10'),
            EarlyPayoff::EFFECT_PAYMENT,
            false,
        );

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->set('earlyEffect', 'payment')
            ->set('operationAmount', $amount)
            ->set('operationDate', '10.11.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $open = $debt->fresh()->installments()->where('total_cents', '>', 0)->whereNull('paid_transaction_id')->orderBy('sequence')->get();

        $this->assertCount(5, $open);
        $this->assertSame($preview['payment_cents'], (int) $open[0]->total_cents);
        $this->assertNotSame($payment, (int) $open[0]->total_cents);
        $this->assertSame(20_000, (int) $debt->fresh()->residual_cents);
        $this->assertSame((int) $open->last()->principal_before_cents, (int) $open->last()->principal_cents);
        $this->assertGreaterThan(0, (int) $open->last()->interest_cents);
        $this->assertSame($preview['last_on'], $open->last()->due_on->toDateString());
    }

    public function test_a_past_date_uses_the_rate_already_logged_for_the_remaining_payments(): void
    {
        [$user, $debt, $account] = $this->annuityLoan();
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('toggleConditions')
            ->set('conditionOn', '01.11.2026')
            ->set('rateFixed', '5')
            ->call('saveConditions')
            ->assertHasNoErrors();

        $debt->refresh();
        $extra = 5_000;
        $balance = (int) $debt->installments()->where('sequence', 2)->value('principal_before_cents') - $extra;
        $payment = app(CreditCalculator::class)->annuity($balance, 3, 5_000);
        $preview = app(EarlyPayoff::class)->preview(
            $debt->fresh()->load('installments.planLine.transactions'),
            (int) $line->fresh()->amount_cents + $extra,
            CarbonImmutable::parse('2026-11-10'),
            EarlyPayoff::EFFECT_PAYMENT,
            false,
        );

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->call('openEarly')
            ->set('earlyEffect', 'payment')
            ->set('operationAmount', Money::toInput((int) $line->fresh()->amount_cents + $extra))
            ->set('operationDate', '10.11.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $current = $debt->fresh()->installments()->where('sequence', 1)->firstOrFail();
        $next = $debt->fresh()->installments()->where('sequence', 2)->firstOrFail();
        $this->assertSame(5_000, $debt->fresh()->annualRateOn(CarbonImmutable::parse('2026-12-10')));
        $this->assertSame((int) $line->fresh()->amount_cents, (int) $current->total_cents);
        $this->assertLessThan((int) $line->fresh()->amount_cents, (int) $next->total_cents);
        $this->assertNotSame($payment, (int) $next->total_cents);
        $this->assertSame(4, $debt->installments()->where('total_cents', '>', 0)->whereNull('paid_transaction_id')->count());
        $this->assertNull($current->paid_transaction_id);
    }

    public function test_a_daily_credit_keeps_the_planned_payment_count_when_the_payment_is_reduced(): void
    {
        [$user, $debt, $account] = $this->dailyLoan();
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;
        $before = $debt->installments()->where('total_cents', '>', 0)->count();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->set('earlyEffect', 'payment')
            ->set('operationAmount', Money::toInput((int) $line->amount_cents + 2_000))
            ->set('operationDate', '20.11.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $open = $debt->fresh()->installments()->where('total_cents', '>', 0)->whereNull('paid_transaction_id')->count();
        $this->assertSame($before, $open);
        $this->assertSame((int) $line->amount_cents, (int) $debt->installments()->where('sequence', 1)->value('total_cents'));
        $this->assertLessThan((int) $line->amount_cents, (int) $debt->installments()->where('sequence', 2)->value('total_cents'));
        $this->assertNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));
    }

    public function test_help_names_the_default_choice_in_russian_and_latvian(): void
    {
        $this->get('/help')
            ->assertSee('Сократить срок')
            ->assertSee('По умолчанию сокращается срок, платёж остаётся.')
            ->assertSee('Добровольный платёж идёт вне графика на текущую дату, уменьшает долг и не оплачивает плановую строку.')
            ->assertSee('Выбор меняется в форме оплаты.')
            ->assertSee('После такой оплаты на карточке кредита остаётся значок «i».')
            ->assertDontSee('После такой оплаты на строке плана и на карточке кредита остаётся значок «i».')
            ->assertDontSee('После такой оплаты план и карточка показывают новый платёж и сколько платежей осталось.');

        $this->withHeader('Accept-Language', 'lv')
            ->get('/help')
            ->assertSee('Saīsināt termiņu', false)
            ->assertSee('Pēc noklusējuma saīsinās termiņš, maksājums paliek.', false)
            ->assertSee('Brīvprātīgs maksājums ir ārpus grafika pašreizējā datumā, samazina parādu un neapmaksā plānoto rindu.', false)
            ->assertSee('Pēc šāda maksājuma kredīta kartītē paliek ikona «i».', false)
            ->assertDontSee('Pēc šāda maksājuma plāna rindā un kredīta kartītē paliek ikona «i».', false)
            ->assertDontSee('Pēc šāda maksājuma plāns un kartīte rāda jauno maksājumu un cik maksājumu palicis.', false);

        $this->withHeader('Accept-Language', 'en')
            ->get('/help')
            ->assertSee('After such a payment the credit card keeps the “i” mark.', false)
            ->assertDontSee('After such a payment the plan row and the credit card keep the “i” mark.', false)
            ->assertDontSee('After such a payment the plan and the card show the new payment and how many payments are left.', false);

        app()->setLocale('ru');
    }

    private function assertScheduleNoticeLivesInTooltip(string $html): void
    {
        $this->assertStringContainsString('Пояснение: пересчёт после оплаты', $html);
        $this->assertMatchesRegularExpression('/class="forecast-bubble"[^>]*>\s*<dl>[^<]*График пересчитан:/u', $html);

        $visible = preg_replace('/<div class="forecast-bubble"[^>]*>.*?<\/div>/su', '', $html) ?? $html;
        $this->assertStringNotContainsString('График пересчитан:', $visible);
    }

    /**
     * @return array{0: User, 1: Debt, 2: PlanLine, 3: Account}
     */
    private function zeroRateLoan(): array
    {
        $this->seed(DemoBudgetSeeder::class);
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
        $debt = app(DebtBook::class)->place($household, $credit, 'Ноль', 'ZERO-1', null, 0, $rows, DebtDirection::Borrow);
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;
        app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2026-11-15'));

        return [$user, $debt, $line, $account];
    }

    /**
     * @return array{0: User, 1: Debt, 2: Account}
     */
    private function annuityLoan(int $residualCents = 0): array
    {
        $this->seed(DemoBudgetSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $credit = $household->categories()->where('name', 'Кредит')->firstOrFail();
        $account = $household->accounts()->where('name', 'Luminor Debet')->firstOrFail();
        $book = app(DebtBook::class);
        $rows = $book->draft(100_000, 'fixed', 4, CarbonImmutable::parse('2026-11-10'), 6_000, CarbonImmutable::parse('2026-11-10'), 0, 0, $residualCents);
        $debt = $book->place($household, $credit, 'Аннуитет', 'ANN-1', null, 6_000, $rows, DebtDirection::Borrow, 6_000, 0, 'fixed', residualCents: $residualCents);

        return [$user, $debt->load('installments.planLine'), $account];
    }

    /**
     * @return array{0: User, 1: Debt, 2: Account}
     */
    private function dailyLoan(): array
    {
        $this->seed(DemoBudgetSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $credit = $household->categories()->where('name', 'Кредит')->firstOrFail();
        $account = $household->accounts()->where('name', 'Luminor Debet')->firstOrFail();
        $book = app(DebtBook::class);
        $rows = $book->draft(10_000, 'parts', 3, CarbonImmutable::parse('2026-11-20'), 12_000, CarbonImmutable::parse('2026-11-20'));
        $debt = $book->place($household, $credit, 'Дни', 'DAY-EARLY', null, 12_000, $rows, DebtDirection::Borrow, 12_000, 0, 'revolving');
        $debt->update([
            'interest_mode' => InterestMode::Daily,
            'principal_cents' => 10_000,
            'accrued_cents' => 0,
            'interest_through' => '2026-11-20',
        ]);

        return [$user, $debt->fresh()->load('installments.planLine'), $account];
    }

    /**
     * @return array{remaining: int, rows: list<array{sequence: int, total: int, principal_before: int, plan: int|null}>}
     */
    private function snapshot(Debt $debt): array
    {
        return [
            'remaining' => $debt->fresh()->remainingCents(),
            'rows' => $debt->installments()->orderBy('sequence')->get()->map(fn ($row): array => [
                'sequence' => (int) $row->sequence,
                'total' => (int) $row->total_cents,
                'principal_before' => (int) $row->principal_before_cents,
                'plan' => $row->plan_line_id === null ? null : (int) PlanLine::query()->whereKey($row->plan_line_id)->value('amount_cents'),
            ])->all(),
        ];
    }
}
