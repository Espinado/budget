<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Household;
use App\Models\Transfer;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferDraftTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_send_a_transfer_draft(): void
    {
        $this->post('/budget/transfer-drafts', [
            'client_key' => 'guest-transfer',
            'amount' => '10,00',
            'from_account_id' => 1,
            'to_account_id' => 2,
            'occurred_on' => '18/10/2026',
        ])->assertRedirect(route('login'));
    }

    public function test_accepted_draft_records_a_transfer_and_the_server_moves_both_balances(): void
    {
        [$user, $household, $cash, $debit] = $this->demoFamily();
        $cashBefore = (int) $cash->balance_cents;
        $debitBefore = (int) $debit->balance_cents;

        $this->actingAs($user)
            ->postJson('/budget/transfer-drafts', $this->draft($cash->id, $debit->id))
            ->assertOk()
            ->assertJsonPath('client_key', 'move-1')
            ->assertJsonMissingPath('balance_cents');

        $transfer = Transfer::query()->where('household_id', $household->id)->first();

        $this->assertNotNull($transfer);
        $this->assertSame(1000, (int) $transfer->amount_cents);
        $this->assertSame($cash->id, (int) $transfer->from_account_id);
        $this->assertSame($debit->id, (int) $transfer->to_account_id);
        $this->assertSame($user->id, (int) $transfer->created_by);
        $this->assertSame($cashBefore - 1000, (int) $cash->fresh()->balance_cents);
        $this->assertSame($debitBefore + 1000, (int) $debit->fresh()->balance_cents);
    }

    public function test_the_same_client_key_does_not_record_the_transfer_twice(): void
    {
        [$user, $household, $cash, $debit] = $this->demoFamily();
        $cashBefore = (int) $cash->balance_cents;
        $payload = $this->draft($cash->id, $debit->id);

        $first = $this->actingAs($user)->postJson('/budget/transfer-drafts', $payload)->assertOk();
        $second = $this->actingAs($user)->postJson('/budget/transfer-drafts', $payload)->assertOk();

        $this->assertSame($first->json('transfer_id'), $second->json('transfer_id'));
        $this->assertSame(1, Transfer::query()->where('household_id', $household->id)->count());
        $this->assertSame($cashBefore - 1000, (int) $cash->fresh()->balance_cents);
    }

    public function test_a_computed_balance_is_refused_and_the_accounts_stay_put(): void
    {
        [$user, $household, $cash, $debit] = $this->demoFamily();
        $cashBefore = (int) $cash->balance_cents;
        $debitBefore = (int) $debit->balance_cents;

        $this->actingAs($user)
            ->postJson('/budget/transfer-drafts', [
                ...$this->draft($cash->id, $debit->id),
                'balance_cents' => 1,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.balance_cents.0', 'Телефон не присылает остаток. Сервер считает его сам.');

        $this->assertSame($cashBefore, (int) $cash->fresh()->balance_cents);
        $this->assertSame($debitBefore, (int) $debit->fresh()->balance_cents);
        $this->assertSame(0, Transfer::query()->where('household_id', $household->id)->count());
    }

    public function test_the_same_account_on_both_sides_is_refused(): void
    {
        [$user, $household, $cash] = $this->demoFamily();
        $before = (int) $cash->balance_cents;

        $this->actingAs($user)
            ->postJson('/budget/transfer-drafts', $this->draft($cash->id, $cash->id))
            ->assertUnprocessable()
            ->assertJsonPath('errors.to_account_id.0', 'Выберите разные счета.');

        $this->assertSame($before, (int) $cash->fresh()->balance_cents);
        $this->assertSame(0, Transfer::query()->where('household_id', $household->id)->count());
    }

    public function test_a_date_outside_the_current_period_stays_unrecorded(): void
    {
        [$user, $household, $cash, $debit] = $this->demoFamily();

        $this->actingAs($user)
            ->postJson('/budget/transfer-drafts', [
                ...$this->draft($cash->id, $debit->id),
                'occurred_on' => '18/09/2026',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.occurred_on.0', 'Операцию можно записать только в текущем месяце.');

        $this->assertSame(0, Transfer::query()->where('household_id', $household->id)->count());
    }

    public function test_another_households_account_is_refused(): void
    {
        [$user, $household, $cash] = $this->demoFamily();
        $other = Household::query()->create([
            'name' => 'Чужая',
            'currency' => 'EUR',
            'timezone' => 'Europe/Riga',
            'anchor_day' => 1,
        ]);
        $foreign = $other->accounts()->create([
            'name' => 'Чужой счёт',
            'kind' => 'cash',
            'balance_cents' => 1000,
            'sort' => 10,
        ]);

        $this->actingAs($user)
            ->postJson('/budget/transfer-drafts', $this->draft($cash->id, $foreign->id))
            ->assertUnprocessable()
            ->assertJsonPath('errors.to_account_id.0', 'Выберите счёт, куда перевести.');

        $this->assertSame(0, Transfer::query()->where('household_id', $household->id)->count());
    }

    /**
     * @return array{0: User, 1: Household, 2: Account, 3: Account}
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
            $household->accounts()->where('name', 'Наличные')->firstOrFail(),
            $household->accounts()->where('name', 'Luminor Debet')->firstOrFail(),
        ];
    }

    /**
     * @return array<string, int|string>
     */
    private function draft(int $fromId, int $toId, string $key = 'move-1'): array
    {
        return [
            'client_key' => $key,
            'amount' => '10,00',
            'from_account_id' => $fromId,
            'to_account_id' => $toId,
            'occurred_on' => '18/10/2026',
        ];
    }
}
