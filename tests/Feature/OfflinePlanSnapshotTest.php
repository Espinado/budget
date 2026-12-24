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
use App\Models\DebtInstallment;
use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budget\PeriodGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OfflinePlanSnapshotTest extends TestCase
{
    use RefreshDatabase;

    public function test_collapsed_category_keeps_snapshot_lines_and_dates_in_the_page(): void
    {
        [$user, $household, $food] = $this->family();
        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::now($household->timezone));
        app(PeriodGenerator::class)->addPlanLine($period, $food, 'Яблоки', 1_500, CarbonImmutable::parse('2026-10-03'));
        app(PeriodGenerator::class)->addPlanLine($period, $food, 'Абрикосы', 2_500, CarbonImmutable::parse('2026-10-16'));

        $page = $this->actingAs($user)->get('/budget');

        $page->assertOk()
            ->assertSee('Питание')
            ->assertSee('Яблоки')
            ->assertSee('Абрикосы')
            ->assertSee('03/10/2026')
            ->assertSee('data-offline-under="'.$food->id.'"', false)
            ->assertSee('hidden', false)
            ->assertSee('data-offline-draft-line=', false)
            ->assertSee('wire:click="previous"', false)
            ->assertSee('wire:click="toggleCategory('.$food->id.')"', false);
    }

    public function test_credit_pay_stays_on_the_page_and_is_not_an_offline_draft(): void
    {
        [$user, $household, $food, $cash] = $this->family();
        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::now($household->timezone));
        $credit = $household->categories()->where('name', 'Кредит')->firstOrFail();
        $creditLine = app(PeriodGenerator::class)->addPlanLine($period, $credit, 'Платеж', 3_000, CarbonImmutable::parse('2026-10-18'));
        $debt = Debt::query()->create([
            'household_id' => $household->id,
            'category_id' => $credit->id,
            'direction' => DebtDirection::Borrow,
            'kind' => DebtKind::Bank,
            'counterparty' => 'Банк',
        ]);
        DebtInstallment::query()->create([
            'debt_id' => $debt->id,
            'sequence' => 1,
            'due_on' => '2026-10-18',
            'principal_before_cents' => 10_000,
            'principal_cents' => 3_000,
            'interest_cents' => 0,
            'other_cents' => 0,
            'fee_cents' => 0,
            'total_cents' => 3_000,
            'plan_line_id' => $creditLine->id,
        ]);
        $foodLine = app(PeriodGenerator::class)->addPlanLine($period, $food, 'Рынок', 1_000);

        $html = $this->actingAs($user)->get('/budget')->assertOk()->getContent();

        $this->assertStringContainsString('wire:click="payLine('.$creditLine->id.')"', $html);
        $this->assertStringContainsString('wire:click="toggleDetail('.$creditLine->id.')"', $html);
        $this->assertDoesNotMatchRegularExpression('/data-offline-draft-line="'.$creditLine->id.'"/', $html);
        $this->assertMatchesRegularExpression('/data-offline-draft-line="'.$foodLine->id.'"/', $html);
        $this->assertStringContainsString('Оплатить', $html);
        $this->assertStringContainsString('Записать', $html);

        preg_match('/id="budget-offline-catalog">(.*?)<\/script>/s', $html, $match);
        $catalog = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
        $foodDraft = collect($catalog['lines'])->firstWhere('id', $foodLine->id);
        $creditDraft = collect($catalog['lines'])->firstWhere('id', $creditLine->id);

        $this->assertNotNull($foodDraft);
        $this->assertSame('10,00', $foodDraft['remaining']);
        $this->assertNull($creditDraft);
        $this->assertSame($cash->id, $catalog['accounts'][0]['id']);
    }

    public function test_an_accepted_ordinary_line_draft_moves_the_server_remainder(): void
    {
        [$user, $household, $food, $cash] = $this->family();
        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::now($household->timezone));
        $line = app(PeriodGenerator::class)->addPlanLine($period, $food, 'Рынок', 2_000);
        $before = (int) $cash->balance_cents;

        $this->actingAs($user)
            ->postJson('/budget/expense-drafts', [
                'client_key' => 'line-draft',
                'amount' => '5,00',
                'category_id' => $food->id,
                'account_id' => $cash->id,
                'occurred_on' => '18/10/2026',
                'plan_line_id' => $line->id,
            ])
            ->assertOk();

        $this->assertSame($before - 500, (int) $cash->fresh()->balance_cents);
        $this->assertSame(500, (int) $line->fresh()->recordedCents());
    }

    public function test_offline_draft_remainder_follows_recorded_expenses_on_the_line(): void
    {
        [$user, $household, $food, $cash] = $this->family();
        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::now($household->timezone));
        $line = app(PeriodGenerator::class)->addPlanLine($period, $food, 'Рынок', 2_000);
        Transaction::query()->create([
            'household_id' => $household->id,
            'period_id' => $period->id,
            'category_id' => $food->id,
            'plan_line_id' => $line->id,
            'account_id' => $cash->id,
            'type' => CashflowType::Expense,
            'amount_cents' => 700,
            'occurred_on' => '2026-10-18',
            'created_by' => $user->id,
        ]);

        $html = $this->actingAs($user)->get('/budget')->assertOk()->getContent();
        preg_match('/id="budget-offline-catalog">(.*?)<\/script>/s', $html, $match);
        $catalog = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
        $draft = collect($catalog['lines'])->firstWhere('id', $line->id);

        $this->assertNotNull($draft);
        $this->assertSame('13,00', $draft['remaining']);
        $this->assertSame(0, (int) $line->fresh()->fulfilled_cents);
    }

    public function test_a_future_ordinary_line_keeps_record_visible_without_an_offline_draft(): void
    {
        [$user, $household, $food] = $this->family();
        $current = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::now($household->timezone));
        $next = app(PeriodGenerator::class)->periodAfter($current);
        $futureLine = app(PeriodGenerator::class)->addPlanLine($next, $food, 'Яблоки', 1_500);

        $html = Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('next')
            ->html();

        $this->assertStringContainsString('wire:click="toggleDetail('.$futureLine->id.')"', $html);
        $this->assertStringContainsString('Записать', $html);
        $this->assertDoesNotMatchRegularExpression('/data-offline-draft-line="'.$futureLine->id.'"/', $html);
    }

    /**
     * @return array{0: User, 1: Household, 2: Category, 3: Account}
     */
    private function family(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));

        $household = Household::query()->create([
            'name' => 'Семья',
            'currency' => 'EUR',
            'timezone' => 'Europe/Riga',
            'anchor_day' => 1,
        ]);
        $user = User::factory()->create();
        $user->households()->attach($household->id, ['role' => 'owner']);
        $cash = $household->accounts()->create([
            'name' => 'Наличные',
            'kind' => 'cash',
            'role' => AccountRole::Operating,
            'balance_cents' => 20_000,
            'sort' => 10,
        ]);
        $food = $household->categories()->create([
            'type' => CashflowType::Expense,
            'name' => 'Питание',
            'sort' => 10,
        ]);
        $household->categories()->create([
            'type' => CashflowType::Expense,
            'name' => 'Кредит',
            'sort' => 20,
        ]);
        app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::now($household->timezone));

        return [$user, $household, $food, $cash];
    }
}
