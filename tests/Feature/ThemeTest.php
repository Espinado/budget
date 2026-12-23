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
        $login = $this->get('/login');
        $login->assertOk()
            ->assertSee('id="fm-header-help"', false)
            ->assertDontSee('id="fm-header-language"', false)
            ->assertSee('id="fm-header-theme"', false)
            ->assertSee('aria-label="Помощь"', false)
            ->assertSee('aria-label="Цветовая тема:', false)
            ->assertSee('data-theme-choice="system"', false)
            ->assertSee('data-theme-choice="light"', false)
            ->assertSee('data-theme-choice="dark"', false)
            ->assertSee('role="menuitemradio"', false)
            ->assertSee('tabindex="-1"', false)
            ->assertSee('popover="manual"', false);
        $this->assertHeaderToolsSitAfterTheBrand($login->getContent());

        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        $budget = $this->actingAs($user)->get('/budget');
        $budget->assertOk()
            ->assertSee('id="fm-header-language"', false)
            ->assertSee('id="fm-header-theme"', false);
        $this->assertHeaderToolsSitAfterTheBrand($budget->getContent());

        $this->actingAs($user)
            ->get('/settings')
            ->assertOk()
            ->assertSee('id="fm-header-theme"', false)
            ->assertDontSee('id="settings-theme"', false);
    }

    private function assertHeaderToolsSitAfterTheBrand(string $html): void
    {
        $brand = strpos($html, 'class="fm-brand-row"');
        $tools = strpos($html, 'class="fm-header-tools"');
        $help = strpos($html, 'id="fm-header-help"');
        $language = strpos($html, 'id="fm-header-language"');
        $theme = strpos($html, 'id="fm-header-theme"');

        $this->assertNotFalse($brand);
        $this->assertNotFalse($tools);
        $this->assertNotFalse($help);
        $this->assertNotFalse($theme);
        $this->assertTrue($brand < $tools);
        $this->assertTrue($tools < $help);

        if ($language !== false) {
            $this->assertTrue($help < $language);
            $this->assertTrue($language < $theme);
        } else {
            $this->assertTrue($help < $theme);
        }
    }
}
