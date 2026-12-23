<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsSectionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_from_settings_categories_and_accounts(): void
    {
        $this->get('/settings')->assertRedirect(route('login'));
        $this->get('/categories')->assertRedirect(route('login'));
        $this->get('/accounts')->assertRedirect(route('login'));
    }

    public function test_settings_keeps_profile_and_drops_accounts_and_categories(): void
    {
        $user = $this->demoUser();

        $this->actingAs($user)
            ->get('/settings')
            ->assertOk()
            ->assertSee('Настройки')
            ->assertSee('Профиль')
            ->assertSee('Разрешить уведомления')
            ->assertDontSee('id="settings-theme"', false)
            ->assertSee('id="fm-header-theme"', false)
            ->assertSee('Семья')
            ->assertSee('День начала периода')
            ->assertSeeHtml('wire:target="saveAnchor"')
            ->assertSee('Сохранение…')
            ->assertSee('Удалить аккаунт')
            ->assertDontSee(route('privacy'), false)
            ->assertSee(route('accounts'), false)
            ->assertSee(route('categories'), false)
            ->assertDontSee('id="settings-accounts"', false)
            ->assertDontSee('id="settings-categories"', false)
            ->assertDontSee('id="settings-repeating"', false)
            ->assertDontSee('Создать новый счёт')
            ->assertDontSee('Создать категорию');
    }

    public function test_categories_page_shows_categories_and_repeating_rows(): void
    {
        $user = $this->demoUser();

        $this->actingAs($user)
            ->get('/categories')
            ->assertOk()
            ->assertSee('Категории')
            ->assertSee('Повторяется каждый период')
            ->assertSee('id="settings-categories"', false)
            ->assertSee('id="settings-repeating"', false)
            ->assertSee('Создать категорию')
            ->assertDontSee(route('privacy'), false)
            ->assertDontSee('id="settings-profile"', false)
            ->assertDontSee('id="settings-accounts"', false)
            ->assertDontSee('Создать новый счёт');
    }

    public function test_accounts_page_shows_account_lists(): void
    {
        $user = $this->demoUser();

        $this->actingAs($user)
            ->get('/accounts')
            ->assertOk()
            ->assertSee('Счета')
            ->assertSee('id="settings-accounts"', false)
            ->assertSee('Расчётный счёт')
            ->assertSee('Накопительный счёт')
            ->assertSee('Создать новый счёт')
            ->assertSee('fm-accordion-chevron', false)
            ->assertSee('id="fm-header-help"', false)
            ->assertDontSee(route('privacy'), false)
            ->assertDontSee('id="settings-profile"', false)
            ->assertDontSee('id="settings-categories"', false)
            ->assertDontSee('Создать категорию');
    }

    public function test_guest_pages_also_show_header_help(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('id="fm-header-help"', false)
            ->assertSee('href="'.route('help').'"', false);
    }

    public function test_legacy_settings_section_urls_redirect_to_new_pages(): void
    {
        $user = $this->demoUser();

        $this->actingAs($user)
            ->get('/settings/categories?period=12')
            ->assertRedirect('/categories?period=12');

        $this->actingAs($user)
            ->get('/settings/accounts?period=12')
            ->assertRedirect('/accounts?period=12');
    }

    private function demoUser(): User
    {
        $this->seed(DemoBudgetSeeder::class);

        return User::query()->where('email', 'demo@budget.test')->firstOrFail();
    }
}
