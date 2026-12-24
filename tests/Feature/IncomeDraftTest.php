<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budget\PeriodGenerator;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IncomeDraftTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_send_an_income_draft(): void
    {
        $this->post('/budget/income-drafts', [
            'client_key' => 'guest-income',
            'amount' => '20,00',
            'category_id' => 1,
            'account_id' => 1,
            'occurred_on' => '18/10/2026',
        ])->assertRedirect(route('login'));
    }

    public function test_accepted_draft_records_income_and_the_server_moves_the_balance(): void
    {
        [$user, $household, $income, $cash] = $this->demoFamily();
        $before = (int) $cash->balance_cents;

        $this->actingAs($user)
            ->postJson('/budget/income-drafts', $this->draft($income->id, $cash->id))
            ->assertOk()
            ->assertJsonPath('client_key', 'pay-1')
            ->assertJsonMissingPath('balance_cents');

        $cash->refresh();
        $transaction = Transaction::query()->where('note', 'аванс')->first();

        $this->assertNotNull($transaction);
        $this->assertSame(CashflowType::Income, $transaction->type);
        $this->assertSame(2000, (int) $transaction->amount_cents);
        $this->assertSame($user->id, (int) $transaction->created_by);
        $this->assertSame($before + 2000, (int) $cash->balance_cents);
        $this->assertSame(1, Transaction::query()->where('household_id', $household->id)->where('note', 'аванс')->count());
    }

    public function test_income_can_be_recorded_on_a_savings_account(): void
    {
        [$user, $household, $income] = $this->demoFamily();
        $savings = $household->accounts()->create([
            'name' => 'Копилка',
            'kind' => 'bank',
            'role' => AccountRole::Savings,
            'balance_cents' => 5000,
            'sort' => 40,
        ]);

        $this->actingAs($user)
            ->postJson('/budget/income-drafts', $this->draft($income->id, $savings->id, 'save-in'))
            ->assertOk();

        $this->assertSame(7000, (int) $savings->fresh()->balance_cents);
    }

    public function test_the_same_client_key_does_not_record_the_income_twice(): void
    {
        [$user, $household, $income, $cash] = $this->demoFamily();
        $before = (int) $cash->balance_cents;
        $payload = $this->draft($income->id, $cash->id);

        $first = $this->actingAs($user)->postJson('/budget/income-drafts', $payload)->assertOk();
        $second = $this->actingAs($user)->postJson('/budget/income-drafts', $payload)->assertOk();

        $this->assertSame($first->json('transaction_id'), $second->json('transaction_id'));
        $this->assertSame(1, Transaction::query()->where('household_id', $household->id)->where('note', 'аванс')->count());
        $this->assertSame($before + 2000, (int) $cash->fresh()->balance_cents);
    }

    public function test_a_computed_balance_is_refused_and_the_account_stays_put(): void
    {
        [$user, $household, $income, $cash] = $this->demoFamily();
        $before = (int) $cash->balance_cents;

        $this->actingAs($user)
            ->postJson('/budget/income-drafts', [
                ...$this->draft($income->id, $cash->id),
                'balance_cents' => 1,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.balance_cents.0', 'Телефон не присылает остаток. Сервер считает его сам.');

        $this->assertSame($before, (int) $cash->fresh()->balance_cents);
        $this->assertSame(0, Transaction::query()->where('household_id', $household->id)->where('note', 'аванс')->count());
    }

    public function test_a_date_outside_the_current_period_stays_unrecorded(): void
    {
        [$user, $household, $income, $cash] = $this->demoFamily();

        $this->actingAs($user)
            ->postJson('/budget/income-drafts', [
                ...$this->draft($income->id, $cash->id),
                'occurred_on' => '18/09/2026',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.occurred_on.0', 'Операцию можно записать только в текущем месяце.');

        $this->assertSame(0, Transaction::query()->where('household_id', $household->id)->where('note', 'аванс')->count());
    }

    public function test_another_households_category_is_refused(): void
    {
        [$user, , , $cash] = $this->demoFamily();
        $other = Household::query()->create([
            'name' => 'Чужая',
            'currency' => 'EUR',
            'timezone' => 'Europe/Riga',
            'anchor_day' => 1,
        ]);
        $foreign = Category::query()->create([
            'household_id' => $other->id,
            'type' => CashflowType::Income,
            'name' => 'Чужой доход',
            'sort' => 10,
        ]);

        $this->actingAs($user)
            ->postJson('/budget/income-drafts', $this->draft($foreign->id, $cash->id))
            ->assertUnprocessable()
            ->assertJsonPath('errors.category_id.0', 'Выберите категорию.');
    }

    public function test_expense_type_is_refused(): void
    {
        [$user, , $income, $cash] = $this->demoFamily();

        $this->actingAs($user)
            ->postJson('/budget/income-drafts', [
                ...$this->draft($income->id, $cash->id),
                'type' => 'expense',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.type.0', 'Можно записать только приход.');
    }

    public function test_several_plan_lines_need_an_explicit_choice(): void
    {
        [$user, $household, $income, $cash] = $this->demoFamily();
        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::now($household->timezone));
        app(PeriodGenerator::class)->addPlanLine($period, $income, 'Премия', 1000);

        $this->actingAs($user)
            ->postJson('/budget/income-drafts', $this->draft($income->id, $cash->id))
            ->assertUnprocessable()
            ->assertJsonPath('errors.plan_line_id.0', 'Выберите пункт плана.');
    }

    /**
     * @return array{0: User, 1: Household, 2: Category, 3: Account}
     */
    private function demoFamily(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();

        return [
            $user,
            $household,
            $household->categories()->where('name', 'Доход')->firstOrFail(),
            $household->accounts()->where('name', 'Наличные')->firstOrFail(),
        ];
    }

    /**
     * @return array<string, int|string>
     */
    private function draft(int $categoryId, int $accountId, string $key = 'pay-1'): array
    {
        return [
            'client_key' => $key,
            'amount' => '20,00',
            'category_id' => $categoryId,
            'account_id' => $accountId,
            'occurred_on' => '18/10/2026',
            'note' => 'аванс',
        ];
    }
}
