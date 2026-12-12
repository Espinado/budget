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
            ->assertSee('>Домой<', false)
            ->assertSee('>План<', false)
            ->assertSee('>Долги<', false)
            ->assertSee('>Ещё<', false)
            ->assertSee('id="fm-more-sheet"', false)
            ->assertSee('aria-label="Список покупок"', false)
            ->assertSee('fm-dashboard-shopping mt-4 hidden md:flex', false)
            ->assertSee('aria-label="Хранение конфиденциальной информации"', false)
            ->assertSee('aria-label="Настройки"', false)
            ->assertSee('aria-label="Объекты"', false)
            ->assertSee('>Статистика<', false)
            ->assertSee('>Помощь<', false)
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

        $this->actingAs($user)
            ->get('/debts')
            ->assertOk()
            ->assertSee('id="fm-tab-bar"', false)
            ->assertDontSee('id="fm-fab"', false)
            ->assertSee('aria-current="page"', false)
            ->assertSee('>Долги<', false);

        $this->actingAs($user)
            ->get('/settings')
            ->assertOk()
            ->assertSee('id="fm-tab-bar"', false)
            ->assertSee('id="fm-more-sheet"', false)
            ->assertSee('aria-label="Настройки"', false);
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
                ->assertDontSee('fm-dashboard-shopping mt-4 hidden md:flex', false)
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

    public function test_plan_tab_link_targets_budget_plan_anchor(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        $this->actingAs($user)
            ->get('/budget?tab=plan')
            ->assertOk()
            ->assertSee('id="budget-plan"', false)
            ->assertSee('tab=plan', false)
            ->assertSee('aria-current="page"', false);
    }
}
