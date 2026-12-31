<?php

namespace Tests\Feature;

use App\Enums\DebtDirection;
use App\Enums\InterestMode;
use App\Livewire\Budget\Dashboard;
use App\Livewire\Budget\DebtShow;
use App\Models\Account;
use App\Models\Debt;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budget\DebtBook;
use App\Services\Budget\PeriodGenerator;
use App\Support\DailyInterest;
use App\Support\EarlyPayoff;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class EarlyForecastPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_partial_amount_previews_the_forecast_and_an_empty_amount_restores_it(): void
    {
        [$user, $debt] = $this->dailyCredit('Карта', 'revolving', 38_400);
        $before = app(DailyInterest::class)->forecast($debt->fresh(['installments.planLine.transactions', 'household']), CarbonImmutable::parse('2026-11-20'));
        $preview = app(EarlyPayoff::class)->preview(
            $debt->fresh()->load(['installments.planLine.transactions', 'household']),
            2_000,
            CarbonImmutable::parse('2026-11-20'),
            EarlyPayoff::EFFECT_TERM,
            false,
        );

        $this->assertFalse($preview['closes']);
        $this->assertNotSame($before[0]['principal_before_cents'], $preview['forecast'][0]['principal_before_cents']);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->set('operationAmount', '20,00')
            ->assertSee('С учётом досрочного взноса')
            ->assertSee('Сократить срок')
            ->assertSee('Уменьшить платёж')
            ->assertSee('платёж прежний')
            ->assertSee(Money::format($preview['forecast'][0]['principal_before_cents']))
            ->set('earlyEffect', 'payment')
            ->assertSee($this->paymentChoice($before, app(DebtBook::class)->previewEarlyForecast(
                $debt->fresh()->load(['installments.planLine.transactions', 'household']),
                2_000,
                CarbonImmutable::parse('2026-11-20'),
                EarlyPayoff::EFFECT_PAYMENT,
                false,
            )))
            ->set('earlyEffect', 'term')
            ->set('operationAmount', '')
            ->assertDontSee('С учётом досрочного взноса')
            ->assertSee(Money::format($before[0]['principal_before_cents']))
            ->set('operationAmount', '20,00')
            ->call('cancelOperation')
            ->assertDontSee('С учётом досрочного взноса');
    }

    public function test_each_credit_shape_offers_both_modes_and_saves_the_chosen_schedule(): void
    {
        $shapes = [
            ['Аннуитет', 'fixed', 6_000, 0, 0],
            ['Карта', 'revolving', 38_400, 0, 0],
            ['Потребительский', 'minimum', 43_800, 0, 0],
            ['Лизинг', 'fixed', 6_000, 20_000, 0],
            ['Переменная', 'fixed', 5_174, 0, 2_794],
        ];

        foreach ($shapes as [$name, $schedule, $rate, $residual, $euribor]) {
            [$user, $debt, $account] = $this->dailyCredit($name, $schedule, $rate, $residual, $euribor);
            $loaded = $debt->fresh()->load(['installments.planLine.transactions', 'household']);
            $term = app(DebtBook::class)->previewEarlyForecast($loaded, 2_000, CarbonImmutable::parse('2026-11-20'), EarlyPayoff::EFFECT_TERM, false);
            $payment = app(DebtBook::class)->previewEarlyForecast($loaded, 2_000, CarbonImmutable::parse('2026-11-20'), EarlyPayoff::EFFECT_PAYMENT, false);

            $this->assertNotSame([], $term, $name);
            $this->assertNotSame([], $payment, $name);
            $this->assertSame($term[0]['principal_before_cents'], $payment[0]['principal_before_cents'], $name);

            Livewire::actingAs($user)
                ->test(DebtShow::class, ['debt' => $debt])
                ->call('openEarly')
                ->set('operationAmount', '20,00')
                ->assertSee('Сократить срок')
                ->assertSee('Уменьшить платёж')
                ->set('earlyEffect', 'payment')
                ->assertSee('срок прежний')
                ->set('operationDate', '20.11.2026')
                ->set('operationAccountId', $account->id)
                ->call('addOperation')
                ->assertHasNoErrors();

            $saved = app(DailyInterest::class)->forecast($debt->fresh(['installments.planLine.transactions', 'household']), CarbonImmutable::parse('2026-11-20'));
            $this->assertSame($payment[0]['principal_before_cents'], $saved[0]['principal_before_cents'], $name);
            $this->assertSame(count($payment), count($saved), $name);
            $this->assertSame(array_column($payment, 'total_cents'), array_column($saved, 'total_cents'), $name);

            [$user, $termDebt, $termAccount] = $this->dailyCredit($name.' срок', $schedule, $rate, $residual, $euribor);
            $termLoaded = $termDebt->fresh()->load(['installments.planLine.transactions', 'household']);
            $termPreview = app(DebtBook::class)->previewEarlyForecast($termLoaded, 2_000, CarbonImmutable::parse('2026-11-20'), EarlyPayoff::EFFECT_TERM, false);
            $covered = (int) $termLoaded->installments->firstWhere('sequence', 1)->total_cents + 2_000;
            $coveredTerm = app(DebtBook::class)->previewEarlyForecast($termLoaded, $covered, CarbonImmutable::parse('2026-11-20'), EarlyPayoff::EFFECT_TERM, false);
            $coveredPayment = app(DebtBook::class)->previewEarlyForecast($termLoaded, $covered, CarbonImmutable::parse('2026-11-20'), EarlyPayoff::EFFECT_PAYMENT, false);

            Livewire::actingAs($user)
                ->test(DebtShow::class, ['debt' => $termDebt])
                ->call('openEarly')
                ->set('operationAmount', '20,00')
                ->set('earlyEffect', 'term')
                ->set('operationDate', '20.11.2026')
                ->set('operationAccountId', $termAccount->id)
                ->call('addOperation')
                ->assertHasNoErrors();

            $termSaved = app(DailyInterest::class)->forecast($termDebt->fresh(['installments.planLine.transactions', 'household']), CarbonImmutable::parse('2026-11-20'));
            $this->assertSame(array_column($termPreview, 'total_cents'), array_column($termSaved, 'total_cents'), $name.' term');

            foreach ([['term', EarlyPayoff::EFFECT_TERM, $coveredTerm], ['payment', EarlyPayoff::EFFECT_PAYMENT, $coveredPayment]] as [$label, $effect, $preview]) {
                [$user, $coveredDebt, $coveredAccount] = $this->dailyCredit($name.' '.$label.' covered', $schedule, $rate, $residual, $euribor);
                Livewire::actingAs($user)
                    ->test(DebtShow::class, ['debt' => $coveredDebt])
                    ->call('openEarly')
                    ->set('operationAmount', Money::toInput($covered))
                    ->set('earlyEffect', $effect)
                    ->set('operationDate', '20.11.2026')
                    ->set('operationAccountId', $coveredAccount->id)
                    ->call('addOperation')
                    ->assertHasNoErrors();

                $coveredSaved = app(DailyInterest::class)->forecast($coveredDebt->fresh(['installments.planLine.transactions', 'household']), CarbonImmutable::parse('2026-11-20'));
                $this->assertSame(array_column($preview, 'total_cents'), array_column($coveredSaved, 'total_cents'), $name.' '.$label.' covered');
            }
        }
    }

    public function test_a_full_close_hides_the_mode_choice(): void
    {
        [$user, $debt] = $this->dailyCredit('Закрытие', 'fixed', 12_000);
        $quote = app(EarlyPayoff::class)->quote($debt->fresh()->load(['installments.planLine.transactions', 'household']));

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->assertSet('operationAmount', Money::toInput($quote['total_cents']))
            ->assertDontSee('wire:click="$set(\'earlyEffect\', \'term\')"', false)
            ->assertSee('Кредит закроется.');
    }

    public function test_pay_still_records_a_partial_installment_without_the_early_choice(): void
    {
        [$user, $debt, $account] = $this->dailyCredit('Оплата', 'fixed', 12_000);
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;
        $later = (int) $debt->installments()->where('sequence', 2)->value('total_cents');

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('chooseInstallment')
            ->set('payAccountId', $account->id)
            ->set('operationAmount', '10,00')
            ->call('confirmPay')
            ->assertHasNoErrors()
            ->assertDontSee('С учётом досрочного взноса');

        $this->assertSame(1_000, (int) $line->transactions()->value('amount_cents'));
        $this->assertNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));
        $this->assertSame($later, (int) $debt->installments()->where('sequence', 2)->value('total_cents'));
    }

    public function test_a_schedule_credit_still_offers_both_modes_after_the_current_payment_is_covered(): void
    {
        [$user, $debt, $account] = $this->dailyCredit('График', 'fixed', 12_000);
        $debt->update([
            'interest_mode' => InterestMode::Schedule,
            'principal_cents' => null,
            'accrued_cents' => 0,
            'interest_through' => null,
        ]);
        $debt = $debt->fresh()->load(['installments.planLine.transactions', 'household']);
        $line = $debt->installments->firstWhere('sequence', 1)->planLine;
        $amount = (int) $line->amount_cents + 2_000;
        $term = app(DebtBook::class)->previewEarlyForecast($debt, $amount, CarbonImmutable::parse('2026-11-20'), EarlyPayoff::EFFECT_TERM, false);
        $payment = app(DebtBook::class)->previewEarlyForecast($debt, $amount, CarbonImmutable::parse('2026-11-20'), EarlyPayoff::EFFECT_PAYMENT, false);

        $this->assertNotSame([], $term);
        $this->assertNotSame([], $payment);
        $this->assertNotSame(array_column($term, 'total_cents'), array_column($payment, 'total_cents'));

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->set('operationAmount', Money::toInput($amount))
            ->assertSee('Сократить срок')
            ->assertSee('Уменьшить платёж')
            ->assertSee('С учётом досрочного взноса')
            ->set('earlyEffect', 'payment')
            ->assertSee('срок прежний')
            ->set('operationDate', '20.11.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $saved = $debt->fresh()->installments()->where('total_cents', '>', 0)->whereNull('paid_transaction_id')->orderBy('sequence')->get();
        $this->assertSame(array_column($payment, 'total_cents'), $saved->pluck('total_cents')->map(fn ($cents) => (int) $cents)->all());
    }

    public function test_editing_an_open_early_payment_keeps_the_reduced_later_payment(): void
    {
        [$user, $debt, $account] = $this->dailyCredit('Правка', 'fixed', 12_000);
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;
        $before = app(DailyInterest::class)->forecast($debt->fresh(['installments.planLine.transactions', 'household']), CarbonImmutable::parse('2026-11-20'));

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->set('earlyEffect', 'payment')
            ->set('operationAmount', '200,00')
            ->set('operationDate', '20.11.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $payment = Transaction::query()->where('amount_cents', 20_000)->whereNull('plan_line_id')->firstOrFail();

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $line->period_id])
            ->test(Dashboard::class)
            ->call('editTransaction', $payment->id)
            ->set('editAmount', '201,00')
            ->set('editDate', '20.11.2026')
            ->set('editCategoryId', $line->category_id)
            ->set('editAccountId', $account->id)
            ->call('saveEditedTransaction')
            ->assertHasNoErrors();

        [, $fresh, $freshAccount] = $this->dailyCredit('Правка заново', 'fixed', 12_000);
        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $fresh])
            ->call('openEarly')
            ->set('earlyEffect', 'payment')
            ->set('operationAmount', '201,00')
            ->set('operationDate', '20.11.2026')
            ->set('operationAccountId', $freshAccount->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $edited = app(DailyInterest::class)->forecast($debt->fresh(['installments.planLine.transactions', 'household']), CarbonImmutable::parse('2026-11-20'));
        $recorded = app(DailyInterest::class)->forecast($fresh->fresh(['installments.planLine.transactions', 'household']), CarbonImmutable::parse('2026-11-20'));

        $this->assertSame(20_100, (int) $payment->fresh()->amount_cents);
        $this->assertNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));
        $this->assertSame(array_column($recorded, 'total_cents'), array_column($edited, 'total_cents'));
        $this->assertNotSame(array_column($before, 'total_cents'), array_column($edited, 'total_cents'));
    }

    public function test_replaying_a_later_open_early_payment_keeps_the_chosen_schedule(): void
    {
        [$user, $debt, $account] = $this->dailyCredit('Повтор', 'revolving', 38_400);
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;
        $before = app(DailyInterest::class)->forecast($debt->fresh(['installments.planLine.transactions', 'household']), CarbonImmutable::parse('2026-11-20'));
        $household = $user->currentHousehold();

        app(PeriodGenerator::class)->record(
            $household,
            $line->category,
            $line->category->type,
            1_000,
            CarbonImmutable::parse('2026-11-20'),
            null,
            $line,
            $user->id,
            $account,
        );

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->call('openEarly')
            ->set('earlyEffect', 'payment')
            ->set('operationAmount', '200,00')
            ->set('operationDate', '20.11.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $first = Transaction::query()->where('plan_line_id', $line->id)->orderBy('id')->firstOrFail();
        app(DebtBook::class)->reopen($first);
        $first->delete();

        [, $fresh, $freshAccount] = $this->dailyCredit('Повтор заново', 'revolving', 38_400);
        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $fresh])
            ->call('openEarly')
            ->set('earlyEffect', 'payment')
            ->set('operationAmount', '200,00')
            ->set('operationDate', '20.11.2026')
            ->set('operationAccountId', $freshAccount->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $replayed = app(DailyInterest::class)->forecast($debt->fresh(['installments.planLine.transactions', 'household']), CarbonImmutable::parse('2026-11-20'));
        $recorded = app(DailyInterest::class)->forecast($fresh->fresh(['installments.planLine.transactions', 'household']), CarbonImmutable::parse('2026-11-20'));

        $this->assertSame(array_column($recorded, 'total_cents'), array_column($replayed, 'total_cents'));
        $this->assertNotSame(array_column($before, 'total_cents'), array_column($replayed, 'total_cents'));
        $this->assertNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));
    }

    public function test_the_latvian_preview_names_the_early_payment(): void
    {
        [$user, $debt] = $this->dailyCredit('Karte', 'revolving', 38_400);
        app()->setLocale('lv');

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->set('operationAmount', '20,00')
            ->assertSee('Ņemot vērā pirmstermiņa iemaksu')
            ->assertSee('Saīsināt termiņu')
            ->assertSee('Samazināt maksājumu');

        app()->setLocale('ru');
    }

    /**
     * @param  list<array<string, mixed>>  $before
     * @param  list<array<string, mixed>>  $after
     */
    private function paymentChoice(array $before, array $after): string
    {
        $from = (int) ($before[0]['total_cents'] ?? 0);
        $to = (int) ($after[0]['total_cents'] ?? 0);

        if ($from === $to) {
            foreach ($after as $index => $row) {
                $prior = (int) ($before[$index]['total_cents'] ?? 0);
                $next = (int) ($row['total_cents'] ?? 0);

                if ($prior > 0 && $next !== $prior) {
                    $from = $prior;
                    $to = $next;
                    break;
                }
            }
        }

        return 'Платёж '.money($from).' → '.money($to).', срок прежний';
    }

    /**
     * @return array{0: User, 1: Debt, 2: Account}
     */
    private function dailyCredit(string $name, string $schedule, int $rate, int $residual = 0, int $euribor = 0): array
    {
        if (User::query()->where('email', 'demo@budget.test')->doesntExist()) {
            $this->seed(DemoBudgetSeeder::class);
        }

        $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $credit = $household->categories()->where('name', 'Кредит')->firstOrFail();
        $account = $household->accounts()->where('name', 'Luminor Debet')->firstOrFail();
        $book = app(DebtBook::class);
        $rows = $book->draft(100_000, $schedule === 'minimum' ? 'minimum' : 'fixed', 4, CarbonImmutable::parse('2026-11-20'), $rate, CarbonImmutable::parse('2026-11-20'), 0, 0, $residual);
        $debt = $book->place(
            $household,
            $credit,
            $name,
            $name.'-1',
            null,
            $rate,
            $rows,
            DebtDirection::Borrow,
            $rate - $euribor,
            $euribor,
            $schedule,
            residualCents: $residual,
            euriborTenorMonths: $euribor > 0 ? 3 : null,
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
