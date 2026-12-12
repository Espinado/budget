<?php

namespace Tests\Feature;

use App\Livewire\Budget\Dashboard;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class NavigationChromeTest extends TestCase
{
    use RefreshDatabase;

    public function test_budget_layout_shows_tab_bar_actions_and_more_links(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        $this->actingAs($user)
            ->get('/budget')
            ->assertOk()
            ->assertSee('fm-app-chrome', false)
            ->assertDontSee('is-tabbed', false)
            ->assertDontSee('fm-tab-bar-host', false)
            ->assertSee('id="fm-tab-bar"', false)
            ->assertDontSee('id="fm-fab"', false)
            ->assertDontSee('fm-quick-add-btn', false)
            ->assertDontSee('id="fm-quick-picker"', false)
            ->assertDontSee('>Быстрый ввод<', false)
            ->assertDontSee('>Домой<', false)
            ->assertSee('>План<', false)
            ->assertSee('>Категории<', false)
            ->assertSee('>Счета<', false)
            ->assertSee('>Ещё<', false)
            ->assertSee('id="fm-more-sheet"', false)
            ->assertSee('aria-label="Долги"', false)
            ->assertSee('aria-label="Список покупок"', false)
            ->assertDontSee('fm-dashboard-shopping', false)
            ->assertSee('aria-label="Хранение конфиденциальной информации"', false)
            ->assertSee('aria-label="Категории"', false)
            ->assertSee('aria-label="Счета"', false)
            ->assertSee('aria-label="Настройки"', false)
            ->assertSee('aria-label="Объекты"', false)
            ->assertSee('>Статистика<', false)
            ->assertSee('>Помощь<', false)
            ->assertSee('id="fm-header-help"', false)
            ->assertSee('has-tab-bar', false)
            ->assertSee('fm-budget-actions', false)
            ->assertSee('wire:click="togglePlan"', false)
            ->assertSee('Добавить запись в бюджет')
            ->assertSee('Копировать бюджет')
            ->assertSee('>Добавить приход<', false)
            ->assertSee('>Добавить расход<', false)
            ->assertDontSee('class="fm-icon-row"', false)
            ->assertDontSee('fm-tab-fab', false);
    }

    public function test_debts_and_settings_also_get_the_tab_bar(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        $debts = $this->actingAs($user)->get('/debts');
        $debts->assertOk()
            ->assertSee('id="fm-tab-bar"', false)
            ->assertDontSee('id="fm-fab"', false)
            ->assertSee('aria-label="Долги"', false);
        $this->assertMoreTabIsActive($debts->getContent());

        $settings = $this->actingAs($user)->get('/settings');
        $settings->assertOk()
            ->assertSee('id="fm-tab-bar"', false)
            ->assertSee('id="fm-more-sheet"', false)
            ->assertSee('aria-label="Настройки"', false);
        $this->assertMoreTabIsActive($settings->getContent());

        $categories = $this->actingAs($user)->get('/categories');
        $categories->assertOk()->assertSee('id="fm-tab-bar"', false);
        $this->assertCategoriesTabIsActive($categories->getContent());

        $categoriesWithPeriod = $this->actingAs($user)->get('/categories?period=1');
        $categoriesWithPeriod->assertOk();
        $this->assertCategoriesTabIsActive($categoriesWithPeriod->getContent());

        $accounts = $this->actingAs($user)->get('/accounts');
        $accounts->assertOk()->assertSee('id="fm-tab-bar"', false);
        $this->assertAccountsTabIsActive($accounts->getContent());

        $accountsWithPeriod = $this->actingAs($user)->get('/accounts?period=1');
        $accountsWithPeriod->assertOk();
        $this->assertAccountsTabIsActive($accountsWithPeriod->getContent());
    }

    public function test_tab_bar_can_be_disabled_with_feature_flag(): void
    {
        config(['features.nav_tabbar' => false]);

        try {
            $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
            $this->seed(DemoBudgetSeeder::class);
            $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

            $this->actingAs($user)
                ->get('/budget')
                ->assertOk()
                ->assertDontSee('id="fm-tab-bar"', false)
                ->assertDontSee('id="fm-fab"', false)
                ->assertSee('class="fm-icon-row"', false)
                ->assertSee('aria-label="Список покупок"', false)
                ->assertSee('fm-dashboard-shopping mt-4 flex', false)
                ->assertSee('Добавить запись в бюджет');
        } finally {
            config(['features.nav_tabbar' => true]);
        }
    }

    public function test_quick_query_opens_expense_sheet_on_dashboard(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        Livewire::actingAs($user)
            ->withQueryParams(['quick' => 'expense'])
            ->test(Dashboard::class)
            ->assertSet('quickKind', 'expense')
            ->assertSee('Новый расход')
            ->assertSee('fm-entry-sheet', false);
    }

    public function test_plan_tab_is_active_on_the_budget_page(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        $home = $this->actingAs($user)->get('/budget');
        $home->assertOk()
            ->assertSee('id="budget-plan"', false)
            ->assertSee('>План<', false)
            ->assertDontSee('>Домой<', false)
            ->assertDontSee('tab=plan', false);
        $this->assertPlanTabIsActive($home->getContent());
        $this->assertMoreSheetOmitsCategoriesAndAccounts($home->getContent());

        $legacyPlan = $this->actingAs($user)->get('/budget?tab=plan');
        $legacyPlan->assertOk()->assertSee('id="budget-plan"', false);
        $this->assertPlanTabIsActive($legacyPlan->getContent());
    }

    private function assertPlanTabIsActive(string $html): void
    {
        $tabBar = $this->tabBarHtml($html);

        $this->assertStringContainsString('>План</span>', $tabBar);
        $this->assertStringContainsString('>Категории</span>', $tabBar);
        $this->assertStringContainsString('>Счета</span>', $tabBar);
        $this->assertStringNotContainsString('>Домой</span>', $tabBar);
        $this->assertStringNotContainsString('>Долги</span>', $tabBar);
        $this->assertMatchesRegularExpression('/class="fm-tab is-active"[^>]*>[\s\S]*?>План</', $tabBar);
        $this->assertSame(1, substr_count($tabBar, 'is-active'));
        $this->assertDoesNotMatchRegularExpression('/id="fm-more-tab"[^>]*class="fm-tab is-active"/', $tabBar);
    }

    private function assertCategoriesTabIsActive(string $html): void
    {
        $tabBar = $this->tabBarHtml($html);

        $this->assertMatchesRegularExpression('/class="fm-tab is-active"[^>]*aria-label="Категории"/', $tabBar);
        $this->assertSame(1, substr_count($tabBar, 'is-active'));
        $this->assertDoesNotMatchRegularExpression('/id="fm-more-tab"[^>]*class="fm-tab is-active"/', $tabBar);
    }

    private function assertAccountsTabIsActive(string $html): void
    {
        $tabBar = $this->tabBarHtml($html);

        $this->assertMatchesRegularExpression('/class="fm-tab is-active"[^>]*aria-label="Счета"/', $tabBar);
        $this->assertSame(1, substr_count($tabBar, 'is-active'));
        $this->assertDoesNotMatchRegularExpression('/id="fm-more-tab"[^>]*class="fm-tab is-active"/', $tabBar);
    }

    private function assertMoreTabIsActive(string $html): void
    {
        $tabBar = $this->tabBarHtml($html);

        $this->assertMatchesRegularExpression('/id="fm-more-tab"[^>]*class="fm-tab is-active"/', $tabBar);
        $this->assertSame(1, substr_count($tabBar, 'is-active'));
        $this->assertDoesNotMatchRegularExpression('/class="fm-tab is-active"[^>]*>[\s\S]*?>План</', $tabBar);
    }

    private function assertMoreSheetOmitsCategoriesAndAccounts(string $html): void
    {
        $start = strpos($html, 'id="fm-more-sheet"');
        $this->assertNotFalse($start);
        $sheet = substr($html, $start);

        $this->assertStringNotContainsString('aria-label="Категории"', $sheet);
        $this->assertStringNotContainsString('aria-label="Счета"', $sheet);
        $this->assertStringContainsString('aria-label="Долги"', $sheet);
        $this->assertStringContainsString('aria-label="Настройки"', $sheet);
    }

    private function tabBarHtml(string $html): string
    {
        $start = strpos($html, 'id="fm-tab-bar"');
        $this->assertNotFalse($start);
        $end = strpos($html, '</nav>', $start);
        $this->assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }
}
