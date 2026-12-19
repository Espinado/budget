<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Enums\DebtDirection;
use App\Enums\DebtKind;
use App\Enums\InterestMode;
use App\Livewire\Budget\DebtShow;
use App\Models\Account;
use App\Models\Category;
use App\Models\Debt;
use App\Models\Household;
use App\Models\PlanLine;
use App\Models\User;
use App\Services\Budget\DebtBook;
use App\Services\Budget\PeriodGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DebtPaymentDayTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_form_shows_the_current_payment_day(): void
    {
        [$user, $debt] = $this->bankLoan();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->assertSee('Изменить дату платежа')
            ->call('togglePaymentDay')
            ->assertSet('paymentDay', '10')
            ->assertSee('День платежа')
            ->assertSee('Неоплаченные платежи переносятся на этот день. Оплаченные не меняются.');
    }

    public function test_unpaid_installments_move_to_the_new_day(): void
    {
        [$user, $debt] = $this->bankLoan();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('togglePaymentDay')
            ->set('paymentDay', '25')
            ->call('savePaymentDay')
            ->assertHasNoErrors()
            ->assertSee('25/12/2026');

        $debt->refresh()->load('installments');
        $dates = $debt->installments->sortBy('sequence')->map(fn ($row) => $row->due_on->toDateString())->all();

        $this->assertSame(['2026-12-25', '2027-01-25', '2027-02-25', '2027-03-25'], $dates);
    }

    public function test_paid_installment_keeps_its_due_date(): void
    {
        [$user, $debt, $line, $account] = $this->bankLoanWithAccount();
        $first = $debt->installments()->where('sequence', 1)->firstOrFail();

        app(PeriodGenerator::class)->record(
            $debt->household,
            $line->category,
            CashflowType::Expense,
            (int) $first->total_cents,
            CarbonImmutable::parse('2026-12-10'),
            null,
            $line,
            $user->id,
            $account,
        );

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh(['installments'])])
            ->call('togglePaymentDay')
            ->set('paymentDay', '25')
            ->call('savePaymentDay')
            ->assertHasNoErrors();

        $debt->refresh()->load('installments');
        $this->assertSame('2026-12-10', $debt->installments->firstWhere('sequence', 1)->due_on->toDateString());
        $this->assertSame('2027-01-25', $debt->installments->firstWhere('sequence', 2)->due_on->toDateString());
        $this->assertSame('2027-02-25', $debt->installments->firstWhere('sequence', 3)->due_on->toDateString());
    }

    public function test_plan_lines_move_into_the_period_of_the_new_due(): void
    {
        [$user, $debt] = $this->bankLoan(anchorDay: 11);
        $first = $debt->installments()->where('sequence', 1)->with('planLine.period')->firstOrFail();
        $oldPeriodId = (int) $first->planLine->period_id;
        $oldStarts = $first->planLine->period->starts_on->toDateString();

        $this->assertSame('2026-11-11', $oldStarts);

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('togglePaymentDay')
            ->set('paymentDay', '25')
            ->call('savePaymentDay')
            ->assertHasNoErrors();

        $first->refresh()->load('planLine.period');
        $this->assertSame('2026-12-25', $first->due_on->toDateString());
        $this->assertSame('2026-12-25', $first->planLine->expected_on->toDateString());
        $this->assertSame('2026-12-11', $first->planLine->period->starts_on->toDateString());
        $this->assertNotSame($oldPeriodId, (int) $first->planLine->period_id);
        $this->assertSame(
            PlanLine::query()->whereKey($first->plan_line_id)->count(),
            1,
        );
    }

    public function test_leasing_and_personal_parts_also_offer_the_control(): void
    {
        [$user, $leasing] = $this->bankLoan(residualCents: 20_000);
        [$personalUser, $personal] = $this->personalParts();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $leasing])
            ->assertSee('Изменить дату платежа');

        Livewire::actingAs($personalUser)
            ->test(DebtShow::class, ['debt' => $personal])
            ->assertSee('Изменить дату платежа')
            ->call('togglePaymentDay')
            ->set('paymentDay', '15')
            ->call('savePaymentDay')
            ->assertHasNoErrors();

        $personal->refresh()->load('installments');
        $this->assertSame(
            ['2026-12-15', '2027-01-15', '2027-02-15'],
            $personal->installments->sortBy('sequence')->map(fn ($row) => $row->due_on->toDateString())->all(),
        );
    }

    public function test_an_invalid_day_is_rejected(): void
    {
        [$user, $debt] = $this->bankLoan();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('togglePaymentDay')
            ->set('paymentDay', '32')
            ->call('savePaymentDay')
            ->assertHasErrors(['paymentDay']);
    }

    public function test_february_clamps_day_thirty_one(): void
    {
        [$user, $debt] = $this->bankLoan(firstDue: '2026-12-10');

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('togglePaymentDay')
            ->set('paymentDay', '31')
            ->call('savePaymentDay')
            ->assertHasNoErrors();

        $debt->refresh()->load('installments');
        $this->assertSame('2026-12-31', $debt->installments->firstWhere('sequence', 1)->due_on->toDateString());
        $this->assertSame('2027-01-31', $debt->installments->firstWhere('sequence', 2)->due_on->toDateString());
        $this->assertSame('2027-02-28', $debt->installments->firstWhere('sequence', 3)->due_on->toDateString());
        $this->assertSame('2027-03-31', $debt->installments->firstWhere('sequence', 4)->due_on->toDateString());
    }

    /**
     * @return array{0: User, 1: Debt}
     */
    private function bankLoan(int $anchorDay = 1, int $residualCents = 0, string $firstDue = '2026-12-10'): array
    {
        [$user, $debt] = $this->bankLoanWithAccount($anchorDay, $residualCents, $firstDue);

        return [$user, $debt];
    }

    /**
     * @return array{0: User, 1: Debt, 2: PlanLine, 3: Account}
     */
    private function bankLoanWithAccount(int $anchorDay = 1, int $residualCents = 0, string $firstDue = '2026-12-10'): array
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

        $book = app(DebtBook::class);
        $due = CarbonImmutable::parse($firstDue);
        $rows = $book->draft(100_000, 'fixed', 4, $due, 6_000, CarbonImmutable::parse('2026-11-01'), 0, 0, $residualCents);
        $debt = $book->place(
            $household,
            $category,
            'Luminor Bank',
            'LUMINOR-DAY',
            null,
            6_000,
            $rows,
            DebtDirection::Borrow,
            6_000,
            0,
            'fixed',
            residualCents: $residualCents,
            kind: DebtKind::Bank,
        );
        $debt->update(['interest_mode' => InterestMode::Daily, 'principal_cents' => 100_000]);
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine()->firstOrFail();

        return [$user, $debt->fresh(['installments']), $line, $account];
    }

    /**
     * @return array{0: User, 1: Debt}
     */
    private function personalParts(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 12:00:00', 'Europe/Riga'));

        $household = Household::query()->create([
            'name' => 'Личные',
            'currency' => 'EUR',
            'timezone' => 'Europe/Riga',
            'anchor_day' => 1,
        ]);
        $user = User::factory()->create();
        $household->users()->attach($user->id, ['role' => 'owner']);
        $category = Category::query()->create([
            'household_id' => $household->id,
            'type' => CashflowType::Expense,
            'name' => 'Долги',
            'sort' => 20,
        ]);
        Account::query()->create([
            'household_id' => $household->id,
            'name' => 'Карта',
            'kind' => 'card',
            'role' => AccountRole::Operating,
            'balance_cents' => 1_000_000,
            'sort' => 10,
        ]);

        $book = app(DebtBook::class);
        $rows = $book->draft(30_000, 'parts', 3, CarbonImmutable::parse('2026-12-10'), 0, CarbonImmutable::parse('2026-11-01'));
        $debt = $book->place(
            $household,
            $category,
            'Иван',
            null,
            null,
            0,
            $rows,
            DebtDirection::Borrow,
            kind: DebtKind::Personal,
        );

        return [$user, $debt->fresh(['installments'])];
    }
}
