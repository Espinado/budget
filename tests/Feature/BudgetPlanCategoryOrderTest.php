<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Livewire\Budget\Dashboard;
use App\Models\BudgetPeriod;
use App\Models\Category;
use App\Models\Household;
use App\Models\User;
use App\Services\Budget\PeriodGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class BudgetPlanCategoryOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_plan_sections_list_category_groups_alphabetically_and_keep_line_order(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        [$user, $household, $period] = $this->household();

        $salary = $this->category($household, CashflowType::Income, 'Зарплата', 40);
        $bonus = $this->category($household, CashflowType::Income, 'премия', 10);
        $transport = $this->category($household, CashflowType::Expense, 'Транспорт', 90);
        $fuel = $this->category($household, CashflowType::Expense, 'Топливо', 5, $transport->id);
        $food = $this->category($household, CashflowType::Expense, 'Питание', 20);
        $home = $this->category($household, CashflowType::Expense, 'Дом', 80);
        $repairs = $this->category($household, CashflowType::Expense, 'Ремонт', 1, $home->id);
        $water = $this->category($household, CashflowType::Expense, 'Вода', 2, $home->id);

        $this->line($period, $salary, 'Аванс', 10_000, '2026-10-05');
        $this->line($period, $salary, 'Остаток', 20_000, '2026-10-20');
        $this->line($period, $bonus, 'Премия', 5_000, '2026-10-12');
        $this->line($period, $fuel, 'Бензин', 9_000, '2026-10-08');
        $this->line($period, $food, 'Яблоки', 1_500, '2026-10-03');
        $this->line($period, $food, 'Абрикосы', 2_500, '2026-10-16');
        $this->line($period, $repairs, 'Кран', 4_000, '2026-10-09');
        $this->line($period, $water, 'Счёт', 1_000, '2026-10-11');

        $storedSort = $household->categories()->orderBy('id')->pluck('sort', 'id')->all();

        $html = $this->actingAs($user)
            ->get('/budget?period='.$period->id)
            ->assertOk()
            ->getContent();

        $plan = $this->planHtml($html);
        $this->assertSame(['Зарплата', 'премия'], $this->namesInOrder($this->sectionHtml($plan, 'income'), ['премия', 'Зарплата']));
        $this->assertSame(['Дом', 'Питание', 'Транспорт'], $this->namesInOrder($this->sectionHtml($plan, 'expense'), ['Транспорт', 'Питание', 'Дом']));
        $this->assertStringContainsString('План '.money(35_000).' · Факт '.money(0), $plan);
        $this->assertStringContainsString('План '.money(18_000).' · Факт '.money(0), $plan);
        $this->assertStringContainsString('budget-ratio', $plan);
        $this->assertSame(['Транспорт', 'Дом', 'Питание'], $this->structureNames($html));

        $openedFood = Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('toggleCategory', $food->id)
            ->html();
        $foodPlan = $this->planHtml($openedFood);
        $this->assertNotFalse(strpos($foodPlan, 'Яблоки'));
        $this->assertNotFalse(strpos($foodPlan, 'Абрикосы'));
        $this->assertTrue(strpos($foodPlan, 'Яблоки') < strpos($foodPlan, 'Абрикосы'));

        $opened = Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('toggleCategory', $home->id)
            ->html();
        $openedPlan = $this->planHtml($opened);
        $this->assertStringContainsString('Вода', $openedPlan);
        $this->assertStringContainsString('Ремонт', $openedPlan);
        $this->assertTrue(strpos($openedPlan, 'Вода') < strpos($openedPlan, 'Ремонт'));

        $closed = Livewire::actingAs($user)
            ->withQueryParams(['period' => $period->id])
            ->test(Dashboard::class)
            ->call('toggleCategory', $home->id)
            ->call('toggleCategory', $home->id)
            ->html();
        $closedPlan = $this->planHtml($closed);
        $this->assertMatchesRegularExpression('/data-offline-under="'.$home->id.'"\s+hidden/', $closedPlan);
        $this->assertStringContainsString('Ремонт', $closedPlan);
        $this->assertStringContainsString('Вода', $closedPlan);

        $categories = $this->actingAs($user)
            ->get('/categories?period='.$period->id)
            ->assertOk()
            ->getContent();
        $catalog = $this->catalogHtml($categories);
        $this->assertTrue(strpos($catalog, 'Питание') < strpos($catalog, 'Дом'));
        $this->assertTrue(strpos($catalog, 'Дом') < strpos($catalog, 'Транспорт'));
        $this->assertSame($storedSort, $household->categories()->orderBy('id')->pluck('sort', 'id')->all());
    }

    public function test_latvian_plan_keeps_diacritics_beside_base_letters_and_latin_before_cyrillic(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        [$user, $household, $period] = $this->household();

        $land = $this->category($household, CashflowType::Expense, 'Zeme', 80);
        $apples = $this->category($household, CashflowType::Expense, 'Āboli', 10);
        $shell = $this->category($household, CashflowType::Expense, 'Čaula', 70);
        $magazine = $this->category($household, CashflowType::Expense, 'Žurnāls', 20);
        $food = $this->category($household, CashflowType::Expense, 'Питание', 5);
        $apple = $this->category($household, CashflowType::Expense, 'Apple', 60);
        $lowercase = $this->category($household, CashflowType::Expense, 'zeme', 1);

        foreach ([$land, $apples, $shell, $magazine, $food, $apple, $lowercase] as $index => $category) {
            $this->line($period, $category, $category->name, 1_000 + $index, '2026-10-10');
            $this->line($period, $category, $category->name.' 2', 500, '2026-10-18');
        }

        $html = $this->actingAs($user)
            ->withHeader('Accept-Language', 'lv-LV,lv;q=0.9')
            ->get('/budget?period='.$period->id)
            ->assertOk()
            ->getContent();

        $this->assertSame(
            ['Āboli', 'Apple', 'Čaula', 'Zeme', 'zeme', 'Žurnāls', 'Питание'],
            $this->namesInOrder($this->sectionHtml($this->planHtml($html), 'expense'), ['Питание', 'Žurnāls', 'zeme', 'Zeme', 'Čaula', 'Apple', 'Āboli']),
        );

        $russian = $this->actingAs($user)
            ->withHeader('Accept-Language', 'ru-RU,ru;q=0.9')
            ->get('/budget?period='.$period->id)
            ->assertOk()
            ->getContent();

        $this->assertSame(
            ['Питание', 'Āboli', 'Apple', 'Čaula', 'Zeme', 'zeme', 'Žurnāls'],
            $this->namesInOrder($this->sectionHtml($this->planHtml($russian), 'expense'), ['Žurnāls', 'zeme', 'Zeme', 'Čaula', 'Apple', 'Āboli', 'Питание']),
        );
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

    private function category(Household $household, CashflowType $type, string $name, int $sort, ?int $parentId = null): Category
    {
        return $household->categories()->create([
            'parent_id' => $parentId,
            'type' => $type,
            'name' => $name,
            'icon' => 'out',
            'sort' => $sort,
        ]);
    }

    private function line($period, Category $category, string $title, int $amount, string $expectedOn): void
    {
        $period->planLines()->create([
            'category_id' => $category->id,
            'title' => $title,
            'amount_cents' => $amount,
            'expected_on' => $expectedOn,
        ]);
    }

    private function planHtml(string $html): string
    {
        $start = strpos($html, 'id="budget-plan"');
        $this->assertNotFalse($start);

        return substr($html, $start);
    }

    private function sectionHtml(string $plan, string $kind): string
    {
        $marker = $kind === 'income' ? 'budget-section-income' : 'budget-section-expense';
        $start = strpos($plan, $marker);
        $this->assertNotFalse($start);
        $section = substr($plan, $start);

        if ($kind === 'income') {
            $end = strpos($section, 'budget-section-expense');
            if ($end !== false) {
                $section = substr($section, 0, $end);
            }
        }

        return $section;
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function namesInOrder(string $html, array $names): array
    {
        $positions = [];

        foreach ($names as $name) {
            $position = mb_strpos($html, $name);
            $this->assertNotFalse($position, $name);
            $positions[$name] = $position;
        }

        asort($positions, SORT_NUMERIC);

        return array_keys($positions);
    }

    /**
     * @return list<string>
     */
    private function structureNames(string $html): array
    {
        $start = strpos($html, 'structure-bars');
        $this->assertNotFalse($start);
        $end = strpos($html, '</ul>', $start);
        $this->assertNotFalse($end);
        preg_match_all('/<span class="fm-structure-jump-name">([^<]+)<\/span>/', substr($html, $start, $end - $start), $matches);

        return $matches[1];
    }

    private function catalogHtml(string $html): string
    {
        $start = strpos($html, 'id="settings-categories"');
        $this->assertNotFalse($start);
        $end = strpos($html, 'id="settings-repeating"', $start);
        $this->assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }
}
