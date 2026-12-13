<?php

namespace Tests\Feature;

use App\Enums\CashflowType;
use App\Livewire\Budget\Dashboard;
use App\Livewire\Budget\Debts;
use App\Models\Category;
use App\Models\User;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DebtFormSegmentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_debt_form_labels_each_switcher_and_marks_the_active_choice(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        Livewire::actingAs($user)
            ->test(Debts::class)
            ->call('openNew')
            ->assertSee('Тип долга')
            ->assertSee('Направление')
            ->assertSee('Возврат')
            ->assertSee('Банк / лизинг')
            ->assertSeeHtml('aria-pressed="true"')
            ->assertSeeHtml('aria-selected="true"')
            ->assertSeeHtml('role="group"')
            ->assertSeeHtml('ring-stone-300')
            ->assertDontSeeHtml('grid-cols-2 gap-2">')
            ->call('chooseBank')
            ->assertSee('Договор')
            ->assertSee('Вид')
            ->assertSee('Новый договор')
            ->assertSee('Существующий договор')
            ->assertSee('Кредит')
            ->assertSee('Лизинг')
            ->assertSee('Ставка')
            ->assertDontSee('Направление')
            ->assertSeeHtml('aria-pressed="true"')
            ->set('newInterest', 'mixed')
            ->assertSee('Срок EURIBOR');

        $this->actingAs($user)
            ->withHeader('Accept-Language', 'lv')
            ->get(route('debts'))
            ->assertOk()
            ->assertSee('Banka / līzings', false)
            ->assertDontSee('>Kredīti<', false);
    }

    public function test_plan_and_statistics_switchers_use_the_same_marked_choice(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('togglePlan')
            ->assertSee('Тип записи')
            ->assertSee('Расход')
            ->assertSee('Приход')
            ->assertSeeHtml('aria-pressed="true"')
            ->assertSeeHtml('ring-stone-300');

        $this->actingAs($user)
            ->get('/statistics')
            ->assertOk()
            ->assertSee('Период')
            ->assertSee('Этот месяц')
            ->assertSeeHtml('aria-pressed="true"')
            ->assertSeeHtml('ring-stone-300');
    }

    public function test_bank_plan_lines_use_the_bank_group_category_name(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();

        $household->categories()->where('name', 'Банк / лизинг')->update(['name' => 'Временное имя категории']);

        if ($household->categories()->where('name', 'Кредитные обязательства')->doesntExist()) {
            $household->categories()->create([
                'parent_id' => null,
                'type' => CashflowType::Expense,
                'name' => 'Кредитные обязательства',
                'icon' => 'card',
                'sort' => 90,
            ]);
        }

        $migration = require database_path('migrations/2026_12_13_123043_rename_credit_obligation_categories.php');
        $migration->up();

        $this->assertSame(
            0,
            Category::query()->where('household_id', $household->id)->where('name', 'Кредитные обязательства')->count(),
        );
        $this->assertSame(
            1,
            Category::query()->where('household_id', $household->id)->where('name', 'Банк / лизинг')->count(),
        );
    }
}
