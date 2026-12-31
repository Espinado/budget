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
use App\Models\User;
use App\Services\Budget\DebtBook;
use App\Services\Budget\PeriodGenerator;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class NestedOverspendHighlightTest extends TestCase
{
    use RefreshDatabase;

    public function test_overspent_nested_categories_are_highlighted_and_on_plan_siblings_are_not(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31 12:00:00', 'Europe/Riga'));

        $user = User::factory()->create();
        $household = Household::query()->create([
            'name' => 'Семья',
            'currency' => 'EUR',
            'timezone' => 'Europe/Riga',
            'anchor_day' => 1,
        ]);
        $user->households()->attach($household->id, ['role' => 'owner']);
        $cash = $household->accounts()->create([
            'name' => 'Карта',
            'kind' => 'card',
            'role' => AccountRole::Operating,
            'balance_cents' => 200_000,
            'sort' => 10,
        ]);

        $credit = $household->categories()->create([
            'type' => CashflowType::Expense,
            'name' => 'Кредит',
            'sort' => 10,
        ]);
        $creditea = $household->categories()->create([
            'parent_id' => $credit->id,
            'type' => CashflowType::Expense,
            'name' => 'Creditea',
            'sort' => 11,
        ]);
        $inbank = $household->categories()->create([
            'parent_id' => $credit->id,
            'type' => CashflowType::Expense,
            'name' => 'Inbank',
            'sort' => 12,
        ]);
        $bank = $household->categories()->create([
            'parent_id' => $credit->id,
            'type' => CashflowType::Expense,
            'name' => 'Банк',
            'sort' => 13,
        ]);
        $deep = $household->categories()->create([
            'parent_id' => $bank->id,
            'type' => CashflowType::Expense,
            'name' => 'Глубокий',
            'sort' => 14,
        ]);

        $generator = app(PeriodGenerator::class);
        $period = $generator->periodFor($household, CarbonImmutable::now('Europe/Riga'));
        $crediteaLine = $generator->addPlanLine($period, $creditea, 'Creditea', 10_000);
        $inbankLine = $generator->addPlanLine($period, $inbank, 'Inbank', 10_000);
        $deepLine = $generator->addPlanLine($period, $deep, 'Глубокий', 5_000);

        $today = CarbonImmutable::now('Europe/Riga');
        $generator->record($household, $creditea, CashflowType::Expense, 12_000, $today, 'сверх', $crediteaLine, $user->id, $cash);
        $generator->record($household, $inbank, CashflowType::Expense, 8_000, $today, 'в плане', $inbankLine, $user->id, $cash);
        $generator->record($household, $deep, CashflowType::Expense, 7_000, $today, 'глубже', $deepLine, $user->id, $cash);

        $html = Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('toggleCategory', $credit->id)
            ->call('toggleCategory', $bank->id)
            ->html();

        $this->assertMatchesRegularExpression('/budget-parent budget-over-plan[\s\S]{0,1200}Кредит/', $html);
        $this->assertMatchesRegularExpression('/budget-subcategory budget-over-plan[\s\S]{0,900}Creditea/', $html);
        $this->assertMatchesRegularExpression('/budget-subcategory budget-on-plan[\s\S]{0,900}Inbank/', $html);
        $this->assertDoesNotMatchRegularExpression('/budget-subcategory budget-over-plan[\s\S]{0,900}Inbank/', $html);
        $this->assertMatchesRegularExpression('/budget-subcategory budget-over-plan[\s\S]{0,900}Банк/', $html);
        $this->assertMatchesRegularExpression('/budget-(?:subcategory|nested) budget-over-plan[\s\S]{0,900}Глубокий/', $html);
    }

    public function test_an_overspent_credit_row_is_highlighted_when_the_parent_credit_category_is_overspent(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'Europe/Riga'));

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

        $creditea = app(DebtBook::class)->place(
            $household,
            $category,
            'Creditea',
            null,
            null,
            0,
            [
                ['sequence' => 1, 'due_on' => '2026-12-12', 'principal_before_cents' => 16_481, 'principal_cents' => 5_312, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 5_312],
                ['sequence' => 2, 'due_on' => '2027-01-12', 'principal_before_cents' => 11_169, 'principal_cents' => 11_169, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 11_169],
            ],
            DebtDirection::Borrow,
            kind: DebtKind::Bank,
        )->fresh();
        $inbank = app(DebtBook::class)->place(
            $household,
            $category,
            'Inbank',
            null,
            null,
            0,
            [
                ['sequence' => 1, 'due_on' => '2026-12-15', 'principal_before_cents' => 30_806, 'principal_cents' => 15_403, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 15_403],
                ['sequence' => 2, 'due_on' => '2027-01-15', 'principal_before_cents' => 15_403, 'principal_cents' => 15_403, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 15_403],
            ],
            DebtDirection::Borrow,
            kind: DebtKind::Bank,
        )->fresh();

        $crediteaLine = $creditea->installments()->where('sequence', 1)->firstOrFail()->planLine;
        $inbankLine = $inbank->installments()->where('sequence', 1)->firstOrFail()->planLine;

        app(PeriodGenerator::class)->record(
            $household,
            $category,
            CashflowType::Expense,
            6_312,
            CarbonImmutable::parse('2026-12-15'),
            'сверх',
            $crediteaLine,
            $user->id,
            $account,
        );
        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $inbank])
            ->call('chooseInstallment')
            ->set('payAccountId', $account->id)
            ->call('payLine')
            ->assertHasNoErrors();

        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2026-12-15'));
        $html = Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('toggleCategory', $category->id)
            ->html();

        $this->assertMatchesRegularExpression('/budget-parent budget-over-plan[\s\S]{0,1200}Кредит/', $html);
        $this->assertStringContainsString('wire:key="line-'.$crediteaLine->id.'" class="budget-nested budget-over-plan"', $html);
        $this->assertStringContainsString('wire:key="line-'.$inbankLine->id.'" class="budget-nested budget-on-plan"', $html);
        $this->assertStringContainsString(Money::format(6_312), $html);
        $this->assertStringContainsString(Money::format(15_403), $html);
    }

    public function test_help_says_nested_cards_turn_red_only_when_their_own_spending_exceeds_their_own_plan(): void
    {
        $sentence = 'Это правило одно и то же у категории и у вложенной категории любой глубины: смотрят собственный факт и собственный план этой карточки. Если больше плана только родитель, вложенная карточка, которая укладывается в свой план, остаётся спокойной.';

        $this->get('/help')
            ->assertOk()
            ->assertSee($sentence);

        $this->get('/contacts')
            ->assertOk()
            ->assertSee($sentence);

        $this->withHeader('Accept-Language', 'lv')
            ->get('/help')
            ->assertOk()
            ->assertSee('Tas pats noteikums ir kategorijai un ievietotai kategorijai jebkurā dziļumā: šī kartīte ņem savu faktu un savu plānu.', false);

        $this->withHeader('Accept-Language', 'en')
            ->get('/contacts')
            ->assertOk()
            ->assertSee('The same rule applies to a category and to a nested category at any depth: that card uses its own actual amount and its own plan.', false);

        app()->setLocale('ru');
    }
}
