<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Models\BudgetPeriod;
use App\Models\Category;
use App\Models\Household;
use App\Models\PlanLine;
use App\Models\User;
use App\Services\Budget\PeriodGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BudgetStructurePercentTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_small_nested_expense_is_not_shown_as_zero_percent(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00', 'Europe/Riga'));
        [$user, $household, $period] = $this->household();
        $account = $household->accounts()->firstOrFail();

        $home = $this->category($household, 'Дом');
        $credit = $this->category($household, 'Кредит');
        $food = $this->category($household, 'Питание');
        $pension = $this->category($household, 'Пенсионные взносы');
        $gifts = $this->category($household, 'Подарки');
        $cigarettes = $this->category($household, 'Сигареты');
        $telecom = $this->category($household, 'Telekomunikacija');
        $transport = $this->category($household, 'Транспорт');
        $internet = $this->category($household, 'Интернет услуги');
        $insurance = $this->category($household, 'Страхование');
        $bank = $this->category($household, 'Банковские услуги');
        $medicine = $this->category($household, 'Медицина');
        $doctor = $this->category($household, 'Семейный врач', $medicine->id);

        $this->line($period, $home, 'Дом', 37_000);
        $this->line($period, $credit, 'Кредит', 16_000);
        $this->line($period, $food, 'Питание', 10_000);
        $this->line($period, $pension, 'Пенсионные взносы', 8_000);
        $this->line($period, $gifts, 'Подарки', 6_000);
        $this->line($period, $cigarettes, 'Сигареты', 6_000);
        $this->line($period, $telecom, 'Telekomunikacija', 5_000);
        $this->line($period, $transport, 'Транспорт', 5_000);
        $this->line($period, $internet, 'Интернет услуги', 5_000);
        $this->line($period, $insurance, 'Страхование', 1_000);
        $this->line($period, $bank, 'Банковские услуги', 1_000);
        $doctorLine = $this->line($period, $doctor, 'Семейный врач', 400);

        app(PeriodGenerator::class)->record(
            $household,
            $doctor,
            CashflowType::Expense,
            400,
            CarbonImmutable::parse('2026-12-10', 'Europe/Riga'),
            null,
            $doctorLine,
            $user->id,
            $account,
        );

        $html = $this->actingAs($user)
            ->get('/budget?period='.$period->id)
            ->assertOk()
            ->getContent();

        $bars = $this->structureHtml($html);
        $percents = $this->structurePercents($bars);

        $this->assertSame('0,4', $percents['Медицина']);
        $this->assertSame('37', $percents['Дом']);
        $this->assertSame('16', $percents['Кредит']);
        $this->assertSame('10', $percents['Питание']);
        $this->assertSame('8', $percents['Пенсионные взносы']);
        $this->assertSame('6', $percents['Подарки']);
        $this->assertSame('6', $percents['Сигареты']);
        $this->assertSame('5', $percents['Telekomunikacija']);
        $this->assertSame('5', $percents['Транспорт']);
        $this->assertSame('5', $percents['Интернет услуги']);
        $this->assertSame('1', $percents['Страхование']);
        $this->assertSame('1', $percents['Банковские услуги']);
        $this->assertArrayNotHasKey('Семейный врач', $percents);
        $this->assertStringNotContainsString('fm-structure-jump-percent">0 %', $bars);

        $plan = substr($html, (int) strpos($html, 'id="plan-expense-'.$medicine->id.'"'));
        $this->assertStringContainsString('Медицина', $plan);
        $this->assertStringContainsString(money(400), $plan);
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
            'balance_cents' => 200_000,
            'sort' => 10,
        ]);
        $period = app(PeriodGenerator::class)->periodFor(
            $household,
            CarbonImmutable::now($household->timezone),
        );

        return [$user, $household, $period];
    }

    private function category(Household $household, string $name, ?int $parentId = null): Category
    {
        return $household->categories()->create([
            'parent_id' => $parentId,
            'type' => CashflowType::Expense,
            'name' => $name,
            'icon' => 'out',
            'sort' => 10,
        ]);
    }

    private function line(BudgetPeriod $period, Category $category, string $title, int $amount): PlanLine
    {
        return $period->planLines()->create([
            'category_id' => $category->id,
            'title' => $title,
            'amount_cents' => $amount,
            'expected_on' => '2026-12-10',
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

    /**
     * @return array<string, string>
     */
    private function structurePercents(string $bars): array
    {
        preg_match_all(
            '/fm-structure-jump-name">([^<]+)<\/span>\s*<span class="fm-structure-jump-percent">([^<]+) %</',
            $bars,
            $matches,
            PREG_SET_ORDER,
        );

        $percents = [];

        foreach ($matches as $match) {
            $percents[$match[1]] = $match[2];
        }

        return $percents;
    }
}
