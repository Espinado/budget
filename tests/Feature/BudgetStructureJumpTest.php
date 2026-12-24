<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Models\BudgetPeriod;
use App\Models\Category;
use App\Models\Household;
use App\Models\User;
use App\Services\Budget\PeriodGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BudgetStructureJumpTest extends TestCase
{
    use RefreshDatabase;

    public function test_structure_shares_are_raised_links_to_matching_expense_groups(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        [$user, $household, $period] = $this->household();

        $salary = $this->category($household, CashflowType::Income, 'Зарплата');
        $food = $this->category($household, CashflowType::Expense, 'Питание');
        $home = $this->category($household, CashflowType::Expense, 'Дом и очень длинное название группы расходов');
        $repairs = $this->category($household, CashflowType::Expense, 'Ремонт', $home->id);
        $tiny = $this->category($household, CashflowType::Expense, 'Мелочь');
        $idle = $this->category($household, CashflowType::Expense, 'Без трат');

        $this->line($period, $salary, 'Аванс', 50_000, '2026-10-05');
        $this->line($period, $food, 'Яблоки', 8_000, '2026-10-03');
        $this->line($period, $food, 'Хлеб', 2_000, '2026-10-10');
        $this->line($period, $repairs, 'Кран', 4_000, '2026-10-09');
        $this->line($period, $tiny, 'Скрепки', 20, '2026-10-11');
        $this->line($period, $idle, 'Запас', 1_000, '2026-10-12');

        $html = $this->actingAs($user)
            ->get('/budget?period='.$period->id)
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('structure-bars', $html);
        $this->assertStringContainsString('grid-cols-2', $html);
        $this->assertStringContainsString('id="plan-expenses"', $html);
        $this->assertStringContainsString('id="plan-expense-'.$food->id.'"', $html);
        $this->assertStringContainsString('id="plan-expense-'.$home->id.'"', $html);
        $this->assertStringContainsString('id="plan-expense-'.$tiny->id.'"', $html);
        $this->assertStringContainsString('id="plan-expense-'.$idle->id.'"', $html);
        $this->assertStringNotContainsString('id="plan-expense-'.$salary->id.'"', $html);
        $this->assertStringNotContainsString('href="#plan-expense-'.$salary->id.'"', $html);

        $bars = $this->structureHtml($html);
        $this->assertStringContainsString('href="#plan-expense-'.$food->id.'"', $bars);
        $this->assertStringContainsString('data-structure-jump="'.$food->id.'"', $bars);
        $this->assertStringContainsString('Дом и очень длинное название группы расходов', $bars);
        $this->assertStringContainsString('fm-structure-jump-name', $bars);
        $this->assertStringContainsString('fm-structure-jump-percent', $bars);
        $this->assertMatchesRegularExpression('/fm-structure-jump-percent">\d+ %</', $bars);
        $this->assertStringContainsString('fm-structure-jump-percent">0,1 %', $bars);
        $this->assertStringNotContainsString('fm-structure-jump-percent">0 %', $bars);
        $this->assertStringContainsString('% от расходов', $bars);
        $this->assertStringNotContainsString('aria-label=', $bars);
        $this->assertTrue(strpos($bars, 'Питание') < strpos($bars, 'Дом и очень длинное название группы расходов'));

        $plan = substr($html, (int) strpos($html, 'id="budget-plan"'));
        $this->assertTrue(strpos($plan, 'Дом и очень длинное название группы расходов') < strpos($plan, 'Питание'));
        $this->assertStringContainsString('aria-expanded="false"', $plan);

        $css = file_get_contents(resource_path('css/app.css'));
        $this->assertNotFalse($css);
        $this->assertStringContainsString('.fm-structure-jump:hover', $css);
        $this->assertStringContainsString('.fm-structure-jump:active', $css);
        $this->assertStringContainsString('.fm-structure-jump:focus-visible', $css);
        $this->assertStringContainsString('html.dark .fm-structure-jump', $css);
        $this->assertStringContainsString('prefers-reduced-motion', $css);
        $this->assertStringContainsString('scroll-margin-bottom', $css);
        $this->assertStringContainsString('tr.is-structure-target', $css);
        $this->assertStringContainsString('overflow-wrap: break-word', $css);
        $this->assertStringContainsString('outline: 3px solid var(--focus)', $css);
        $this->assertStringContainsString('@media (max-width: 430px)', $css);

        $js = file_get_contents(resource_path('js/app.js'));
        $this->assertNotFalse($js);
        $this->assertStringContainsString('data-structure-jump', $js);
        $this->assertStringContainsString('prefers-reduced-motion', $js);
        $this->assertStringContainsString('toggleCategory', $js);
        $this->assertStringContainsString('aria-expanded="false"', $js);
        $this->assertStringContainsString('fm-tab-bar', $js);
        $this->assertStringContainsString('fm-app-chrome', $js);
    }

    public function test_latvian_structure_jump_keeps_the_percent_in_the_link_name(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        [$user, $household, $period] = $this->household();
        $food = $this->category($household, CashflowType::Expense, 'Pārtika');
        $this->line($period, $food, 'Maize', 2_000, '2026-10-10');

        $html = $this->actingAs($user)
            ->withHeader('Accept-Language', 'lv-LV,lv;q=0.9')
            ->get('/budget?period='.$period->id)
            ->assertOk()
            ->getContent();

        $bars = $this->structureHtml($html);
        $this->assertStringContainsString('Pārtika', $bars);
        $this->assertStringContainsString('% no izdevumiem', $bars);
        $this->assertStringContainsString('href="#plan-expense-'.$food->id.'"', $bars);
    }

    /**
     * @return array{0: User, 1: Household, 2: BudgetPeriod}
     */
    private function household(): array
    {
        $household = Household::query()->create([
            'name' => 'Семья',
            'currency' => 'EUR',
            'timezone' => 'Europe/Riga',
            'anchor_day' => 1,
        ]);
        $user = User::factory()->create();
        $user->households()->attach($household->id, ['role' => 'owner']);
        $household->accounts()->create([
            'name' => 'Наличные',
            'kind' => 'cash',
            'role' => AccountRole::Operating,
            'balance_cents' => 0,
            'sort' => 10,
        ]);
        $period = app(PeriodGenerator::class)->periodFor(
            $household,
            CarbonImmutable::now($household->timezone),
        );

        return [$user, $household, $period];
    }

    private function category(Household $household, CashflowType $type, string $name, ?int $parentId = null): Category
    {
        return $household->categories()->create([
            'parent_id' => $parentId,
            'type' => $type,
            'name' => $name,
            'icon' => 'out',
            'sort' => 10,
        ]);
    }

    private function line(BudgetPeriod $period, Category $category, string $title, int $amount, string $expectedOn): void
    {
        $period->planLines()->create([
            'category_id' => $category->id,
            'title' => $title,
            'amount_cents' => $amount,
            'expected_on' => $expectedOn,
        ]);
    }

    private function structureHtml(string $html): string
    {
        $start = strpos($html, 'structure-bars');
        $this->assertNotFalse($start);
        $end = strpos($html, '</ul>', $start);
        $this->assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }
}
