<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Enums\PlanFulfillment;
use App\Livewire\Budget\Dashboard;
use App\Livewire\Budget\Settings;
use App\Models\Account;
use App\Models\BudgetPeriod;
use App\Models\Category;
use App\Models\Household;
use App\Models\PlanLine;
use App\Models\PlanTemplate;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\User;
use App\Services\Budget\PeriodGenerator;
use App\Services\Budget\PeriodSummary;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SavingsPlanTransferTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_one_off_savings_line_reserves_the_month_without_an_expense(): void
    {
        ['user' => $user, 'period' => $period] = $this->family();

        $line = $this->addSavings($user, $period, 'На отпуск', '150,00');

        $this->assertSame(PlanFulfillment::SavingsTransfer, $line->fulfillment);
        $this->assertSame(15_000, $line->amount_cents);
        $this->assertSame(0, (int) $line->fulfilled_cents);
        $this->assertNull($line->template_id);
        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame(0, app(PeriodSummary::class)->figures($period)->plannedExpense);
        $this->assertSame(15_000, app(PeriodSummary::class)->savingsOutstanding($period));

        $html = $this->actingAs($user)->get('/budget?period='.$period->id)->assertOk()->getContent();

        $this->assertStringContainsString('id="plan-savings"', $html);
        $this->assertStringContainsString('На отпуск', $html);
        $this->assertStringContainsString('Пока нет запланированных расходов.', $html);
        $this->assertStringContainsString('−'.money(15_000), $html);
        $this->assertMatchesRegularExpression(
            '/data-forecast-total[^>]*>\s*'.preg_quote(money(135_000), '/').'/',
            $html,
        );
        $this->assertSame(
            false,
            str_contains(
                substr($html, (int) strpos($html, 'id="plan-expenses"'), (int) strpos($html, 'id="plan-savings"') - (int) strpos($html, 'id="plan-expenses"')),
                'На отпуск',
            ),
        );
    }

    public function test_full_transfer_to_piggy_fulfills_the_line_and_keeps_the_forecast(): void
    {
        ['user' => $user, 'period' => $period, 'cash' => $cash, 'card' => $card, 'piggy' => $piggy, 'jar' => $jar] = $this->family();
        $line = $this->addSavings($user, $period, 'На отпуск', '150,00');

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('openSavingsTransfer', $line->id)
            ->assertSet('saveFromId', null)
            ->assertSet('saveToId', null)
            ->set('saveFromId', $cash->id)
            ->set('saveToId', $piggy->id)
            ->call('transferSavings')
            ->assertHasNoErrors();

        $line->refresh();
        $transfer = Transfer::query()->firstOrFail();

        $this->assertSame(85_000, $cash->fresh()->balance_cents);
        $this->assertSame(50_000, $card->fresh()->balance_cents);
        $this->assertSame(15_000, $piggy->fresh()->balance_cents);
        $this->assertSame(1_000, $jar->fresh()->balance_cents);
        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame($line->id, $transfer->plan_line_id);
        $this->assertSame(15_000, $transfer->amount_cents);
        $this->assertSame(15_000, (int) $line->fulfilled_cents);
        $this->assertSame(0, $line->outstandingCents());
        $this->assertSame(0, app(PeriodSummary::class)->savingsOutstanding($period));

        $html = $this->actingAs($user)->get('/budget?period='.$period->id)->assertOk()->getContent();
        $this->assertMatchesRegularExpression(
            '/data-forecast-total[^>]*>\s*'.preg_quote(money(135_000), '/').'/',
            $html,
        );
        $this->assertStringNotContainsString('openSavingsTransfer('.$line->id.')', $html);
    }

    public function test_partial_transfer_leaves_the_remainder_reserved(): void
    {
        ['user' => $user, 'period' => $period, 'cash' => $cash, 'card' => $card, 'piggy' => $piggy, 'jar' => $jar] = $this->family();
        $line = $this->addSavings($user, $period, 'На отпуск', '150,00');

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('openSavingsTransfer', $line->id)
            ->set('saveFromId', $card->id)
            ->set('saveToId', $jar->id)
            ->set('saveAmount', '50,00')
            ->call('transferSavings')
            ->assertHasNoErrors();

        $line->refresh();

        $this->assertSame(100_000, $cash->fresh()->balance_cents);
        $this->assertSame(45_000, $card->fresh()->balance_cents);
        $this->assertSame(0, $piggy->fresh()->balance_cents);
        $this->assertSame(6_000, $jar->fresh()->balance_cents);
        $this->assertSame(15_000, $line->amount_cents);
        $this->assertSame(5_000, (int) $line->fulfilled_cents);
        $this->assertSame(10_000, $line->outstandingCents());
        $this->assertSame(10_000, app(PeriodSummary::class)->savingsOutstanding($period));
        $this->assertSame(0, Transaction::query()->count());

        $html = $this->actingAs($user)->get('/budget?period='.$period->id)->assertOk()->getContent();
        $this->assertMatchesRegularExpression(
            '/data-forecast-total[^>]*>\s*'.preg_quote(money(135_000), '/').'/',
            $html,
        );
        $this->assertStringContainsString('Ещё отложить', $html);
        $this->assertStringContainsString('openSavingsTransfer('.$line->id.')', $html);
    }

    public function test_transfer_rejects_a_savings_source_and_an_operating_destination(): void
    {
        ['user' => $user, 'period' => $period, 'cash' => $cash, 'card' => $card, 'piggy' => $piggy, 'jar' => $jar] = $this->family();
        $line = $this->addSavings($user, $period, 'На отпуск', '150,00');

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('openSavingsTransfer', $line->id)
            ->set('saveFromId', $piggy->id)
            ->set('saveToId', $jar->id)
            ->call('transferSavings')
            ->assertHasErrors(['saveFromId']);

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('openSavingsTransfer', $line->id)
            ->set('saveFromId', $cash->id)
            ->set('saveToId', $card->id)
            ->call('transferSavings')
            ->assertHasErrors(['saveToId']);

        $this->assertSame(100_000, $cash->fresh()->balance_cents);
        $this->assertSame(50_000, $card->fresh()->balance_cents);
        $this->assertSame(0, $piggy->fresh()->balance_cents);
        $this->assertSame(1_000, $jar->fresh()->balance_cents);
        $this->assertSame(0, (int) $line->fresh()->fulfilled_cents);
        $this->assertSame(0, Transfer::query()->count());
    }

    public function test_excess_transfer_fulfills_only_the_plan_and_parks_the_rest(): void
    {
        ['user' => $user, 'period' => $period, 'cash' => $cash, 'piggy' => $piggy] = $this->family();
        $line = $this->addSavings($user, $period, 'На отпуск', '150,00');

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('openSavingsTransfer', $line->id)
            ->set('saveFromId', $cash->id)
            ->set('saveToId', $piggy->id)
            ->set('saveAmount', '200,00')
            ->call('transferSavings')
            ->assertHasNoErrors();

        $line->refresh();

        $this->assertSame(80_000, $cash->fresh()->balance_cents);
        $this->assertSame(20_000, $piggy->fresh()->balance_cents);
        $this->assertSame(15_000, (int) $line->fulfilled_cents);
        $this->assertSame(15_000, $line->amount_cents);
        $this->assertSame(0, $line->outstandingCents());
        $this->assertSame(20_000, Transfer::query()->firstOrFail()->amount_cents);
        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame(0, app(PeriodSummary::class)->figures($period)->plannedExpense);
    }

    public function test_monthly_templates_each_generate_a_savings_line(): void
    {
        ['user' => $user, 'household' => $household, 'period' => $period] = $this->family();
        $periods = app(PeriodGenerator::class);

        $this->addSavings($user, $period, 'Отпуск', '80,00', true);
        $this->addSavings($user, $period, 'Резерв', '40,00', true);
        $next = $periods->periodAfter($period);

        $current = $period->planLines()->orderBy('id')->get();
        $future = $next->planLines()->orderBy('id')->get();

        $this->assertCount(2, $current);
        $this->assertCount(2, $future);
        $this->assertSame(['Отпуск', 'Резерв'], $current->pluck('title')->all());
        $this->assertSame(['Отпуск', 'Резерв'], $future->pluck('title')->all());
        $this->assertSame([8_000, 4_000], $future->pluck('amount_cents')->all());
        $this->assertTrue($future->every(fn (PlanLine $line): bool => $line->fulfillment === PlanFulfillment::SavingsTransfer && (int) $line->fulfilled_cents === 0 && $line->template_id !== null));
        $this->assertSame(2, $household->templates()->where('fulfillment', PlanFulfillment::SavingsTransfer->value)->where('active', true)->count());
        $this->assertSame(0, app(PeriodSummary::class)->figures($next)->plannedExpense);
        $this->assertSame(12_000, app(PeriodSummary::class)->savingsOutstanding($next));
    }

    public function test_category_sync_does_not_retire_a_savings_template(): void
    {
        ['user' => $user, 'household' => $household, 'period' => $period, 'food' => $food] = $this->family();
        $this->addSavings($user, $period, 'Отпуск', '80,00', true);
        $template = $household->templates()->where('title', 'Отпуск')->firstOrFail();
        $bucket = Category::query()->where('icon', Category::SAVINGS_PLAN_ICON)->firstOrFail();
        $next = app(PeriodGenerator::class)->periodAfter($period);
        $this->assertNotNull($next->planLines()->where('template_id', $template->id)->first());

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Settings::class)
            ->assertSee('Отложить каждый месяц')
            ->assertSee('Отпуск')
            ->assertDontSeeHtml('data-category-choice="'.$bucket->id.'"')
            ->assertDontSee('Расход · Отложить')
            ->set('templateCategoryIds', [$food->id])
            ->set('templateAmounts.'.$food->id, '25,00')
            ->call('syncTemplates')
            ->assertHasNoErrors();

        $this->assertTrue((bool) $template->fresh()->active);
        $this->assertNotNull($household->templates()->where('category_id', $food->id)->where('active', true)->first());
        $this->assertNotNull($next->planLines()->where('template_id', $template->id)->first());

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Settings::class)
            ->call('retireSavingsTemplate', $template->id);

        $this->assertFalse((bool) $template->fresh()->active);
        $this->assertNotNull($period->planLines()->where('title', 'Отпуск')->first());
        $this->assertNull($next->planLines()->where('template_id', $template->id)->first());
    }

    public function test_plan_row_offers_set_aside_instead_of_pay_and_lists_every_savings_account(): void
    {
        ['user' => $user, 'period' => $period, 'cash' => $cash, 'piggy' => $piggy, 'jar' => $jar, 'food' => $food] = $this->family();
        app(PeriodGenerator::class)->addPlanLine($period, $food, 'Продукты', 10_000, CarbonImmutable::parse('2026-12-16'));
        $line = $this->addSavings($user, $period, 'На отпуск', '150,00');
        $line->update(['account_id' => $cash->id]);

        $html = Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('openSavingsTransfer', $line->id)
            ->assertSet('saveFromId', $cash->id)
            ->assertSet('saveToId', null)
            ->assertSee('Перевести')
            ->assertSee('Копилка')
            ->assertSee('Банка')
            ->html();

        $savingsAt = (int) strpos($html, 'id="plan-savings"');
        $savingsHtml = substr($html, $savingsAt);
        $this->assertStringContainsString('Записать', substr($html, 0, $savingsAt));
        $this->assertStringContainsString('value="'.$piggy->id.'"', $savingsHtml);
        $this->assertStringContainsString('value="'.$jar->id.'"', $savingsHtml);
        $this->assertStringContainsString('wire:click="transferSavings"', $savingsHtml);
        $this->assertStringContainsString('>Перевести<', $savingsHtml);
        $this->assertStringNotContainsString('Оплатить', $savingsHtml);
        $this->assertStringNotContainsString('payLine', $savingsHtml);
        $this->assertStringNotContainsString('Записать', $savingsHtml);
    }

    public function test_unfilled_line_deletes_and_a_fulfilled_line_does_not(): void
    {
        ['user' => $user, 'period' => $period, 'cash' => $cash, 'piggy' => $piggy] = $this->family();
        $open = $this->addSavings($user, $period, 'Открытая', '30,00');
        $kept = $this->addSavings($user, $period, 'Закрытая', '150,00');

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('deletePlanLine', $open->id)
            ->call('openSavingsTransfer', $kept->id)
            ->set('saveFromId', $cash->id)
            ->set('saveToId', $piggy->id)
            ->set('saveAmount', '50,00')
            ->call('transferSavings')
            ->call('deletePlanLine', $kept->id)
            ->call('editLine', $kept->id)
            ->set('lineAmount', '40,00')
            ->call('saveLine')
            ->assertHasErrors(['lineAmount']);

        $this->assertNull($open->fresh());
        $this->assertNotNull($kept->fresh());
        $this->assertSame(15_000, $kept->fresh()->amount_cents);
        $this->assertSame(5_000, (int) $kept->fresh()->fulfilled_cents);
    }

    public function test_carry_and_planned_expense_keep_savings_out_of_consumption(): void
    {
        ['user' => $user, 'period' => $period, 'food' => $food] = $this->family();
        app(PeriodGenerator::class)->addPlanLine($period, $food, 'Продукты', 10_000, CarbonImmutable::parse('2026-12-16'));
        $this->addSavings($user, $period, 'На отпуск', '150,00');
        $summary = app(PeriodSummary::class);

        $this->assertSame(10_000, $summary->figures($period)->plannedExpense);
        $this->assertSame(-25_000, $summary->carryNet($period));
        $this->assertSame(-10_000, $summary->unbookedNet($period));
    }

    public function test_copying_a_one_off_savings_line_stays_a_transfer(): void
    {
        ['user' => $user, 'period' => $period] = $this->family();
        $this->addSavings($user, $period, 'На машину', '60,00');

        $next = app(PeriodGenerator::class)->copyPlanOntoNext($period);
        $copied = $next->planLines()->where('title', 'На машину')->firstOrFail();

        $this->assertSame(PlanFulfillment::SavingsTransfer, $copied->fulfillment);
        $this->assertSame(6_000, $copied->amount_cents);
        $this->assertSame(0, (int) $copied->fulfilled_cents);
        $this->assertSame(0, app(PeriodSummary::class)->figures($next)->plannedExpense);
    }

    public function test_create_form_says_the_savings_account_is_chosen_when_transferring(): void
    {
        ['user' => $user, 'period' => $period] = $this->family();

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('togglePlan')
            ->set('newPlanType', 'savings')
            ->assertSee('Сумма резервируется в «останется», а кнопка «Отложить» переводит её без расхода.', false)
            ->assertSee('Счёт выберете при переводе.', false)
            ->assertDontSee('на выбранный накопительный счёт', false)
            ->assertSeeHtml('wire:click="$set(\'newPlanType\', \'savings\')"');

        app()->setLocale('lv');

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('togglePlan')
            ->set('newPlanType', 'savings')
            ->assertSee('Summa tiek rezervēta «paliks» skaitlī, un poga «Atlikt» to pārskaita bez izdevuma.', false)
            ->assertSee('Kontu izvēlēsieties pārskaitījumā.', false)
            ->assertDontSee('Счёт выберете при переводе.', false);
    }

    public function test_create_form_hides_set_aside_when_the_household_has_no_savings_account(): void
    {
        ['user' => $user, 'period' => $period, 'piggy' => $piggy, 'jar' => $jar] = $this->family();
        $piggy->update(['role' => AccountRole::Operating]);
        $jar->update(['role' => AccountRole::Operating]);

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('togglePlan')
            ->assertSee('Расход')
            ->assertSee('Приход')
            ->assertDontSee('Отложить', false)
            ->assertDontSee('Счёт выберете при переводе.', false)
            ->assertDontSeeHtml('wire:click="$set(\'newPlanType\', \'savings\')"');
    }

    public function test_set_aside_option_returns_after_a_savings_account_is_added(): void
    {
        ['user' => $user, 'period' => $period, 'piggy' => $piggy, 'jar' => $jar] = $this->family();
        $piggy->update(['role' => AccountRole::Operating]);
        $jar->update(['role' => AccountRole::Operating]);
        $piggy->update(['role' => AccountRole::Savings]);

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('togglePlan')
            ->assertSee('Отложить')
            ->assertSeeHtml('wire:click="$set(\'newPlanType\', \'savings\')"');
    }

    public function test_savings_plan_line_is_rejected_when_the_household_has_no_savings_account(): void
    {
        ['user' => $user, 'household' => $household, 'period' => $period, 'piggy' => $piggy, 'jar' => $jar] = $this->family();
        $piggy->update(['role' => AccountRole::Operating]);
        $jar->update(['role' => AccountRole::Operating]);

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('togglePlan')
            ->update(
                calls: [[
                    'method' => 'addPlanLine',
                    'params' => [],
                    'path' => '',
                ]],
                updates: [
                    'newPlanType' => 'savings',
                    'newPlanTitle' => 'На отпуск',
                    'newPlanAmount' => '10,00',
                    'newPlanRepeat' => true,
                ],
            )
            ->assertHasErrors(['newPlanType' => 'Сначала добавьте накопительный счёт.'])
            ->assertSet('newPlanType', 'expense')
            ->assertDontSeeHtml('wire:click="$set(\'newPlanType\', \'savings\')"');

        $this->assertSame(0, PlanLine::query()->count());
        $this->assertSame(0, PlanTemplate::query()->where('household_id', $household->id)->count());
    }

    public function test_latvian_help_describes_set_aside_as_a_transfer(): void
    {
        $this->withHeader('Accept-Language', 'lv')
            ->get('/help')
            ->assertOk()
            ->assertSee('Rinda «Atlikt» rezervē summu «paliks» skaitlī, bet tas nav izdevums: nauda aiziet pārskaitījumā uz uzkrājumu kontu.', false)
            ->assertSee('Rindai «Atlikt» pārskaitījums iet no norēķinu konta uz jebkuru uzkrājumu kontu, kuru izvēlaties šoreiz.', false)
            ->assertDontSee('Строка «Отложить» резервирует сумму', false)
            ->assertDontSee('У строки «Отложить» перевод идёт', false);
    }

    /**
     * @return array{user: User, household: Household, cash: Account, card: Account, piggy: Account, jar: Account, food: Category, period: BudgetPeriod}
     */
    private function family(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-16 12:00:00', 'Europe/Riga'));

        $user = User::factory()->create();
        $household = Household::query()->create([
            'name' => 'Семья',
            'currency' => 'EUR',
            'timezone' => 'Europe/Riga',
            'anchor_day' => 1,
        ]);
        $user->households()->attach($household->id, ['role' => 'owner']);
        $cash = $household->accounts()->create([
            'name' => 'Наличные',
            'kind' => 'cash',
            'role' => AccountRole::Operating,
            'balance_cents' => 100_000,
            'sort' => 10,
        ]);
        $card = $household->accounts()->create([
            'name' => 'Карта',
            'kind' => 'card',
            'role' => AccountRole::Operating,
            'balance_cents' => 50_000,
            'sort' => 20,
        ]);
        $piggy = $household->accounts()->create([
            'name' => 'Копилка',
            'kind' => 'bank',
            'role' => AccountRole::Savings,
            'balance_cents' => 0,
            'sort' => 30,
        ]);
        $jar = $household->accounts()->create([
            'name' => 'Банка',
            'kind' => 'cash',
            'role' => AccountRole::Savings,
            'balance_cents' => 1_000,
            'sort' => 40,
        ]);
        $food = $household->categories()->create([
            'type' => CashflowType::Expense,
            'name' => 'Еда',
            'sort' => 10,
        ]);
        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::now('Europe/Riga'));

        return compact('user', 'household', 'cash', 'card', 'piggy', 'jar', 'food', 'period');
    }

    private function addSavings(User $user, BudgetPeriod $period, string $title, string $amount, bool $repeat = false): PlanLine
    {
        Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->set('newPlanType', 'savings')
            ->set('newPlanTitle', $title)
            ->set('newPlanAmount', $amount)
            ->set('newPlanRepeat', $repeat)
            ->call('addPlanLine')
            ->assertHasNoErrors();

        return PlanLine::query()->where('period_id', $period->id)->where('title', $title)->firstOrFail();
    }
}
