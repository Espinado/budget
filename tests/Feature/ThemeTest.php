<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ThemeTest extends TestCase
{
    use RefreshDatabase;

    public function test_pages_apply_the_saved_theme_before_paint(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee("localStorage.getItem('fm-theme')", false)
            ->assertSee('prefers-color-scheme: dark', false)
            ->assertSee('name="theme-color"', false)
            ->assertSee('#1c1917', false)
            ->assertSee('id="fm-header-theme"', false)
            ->assertSee('aria-haspopup="menu"', false)
            ->assertSee('popover="manual"', false)
            ->assertSee('fm-app-chrome', false);
    }

    public function test_header_theme_menu_is_on_guest_and_signed_in_pages(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('id="fm-header-help"', false)
            ->assertSee('id="fm-header-theme"', false)
            ->assertSee('data-theme-choice="system"', false)
            ->assertSee('data-theme-choice="light"', false)
            ->assertSee('data-theme-choice="dark"', false)
            ->assertSee('role="menuitemradio"', false)
            ->assertSee('tabindex="-1"', false)
            ->assertSee('popover="manual"', false);

        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        $this->actingAs($user)
            ->get('/budget')
            ->assertOk()
            ->assertSee('id="fm-header-theme"', false);

        $this->actingAs($user)
            ->get('/settings')
            ->assertOk()
            ->assertSee('id="fm-header-theme"', false)
            ->assertDontSee('id="settings-theme"', false);
    }
}
