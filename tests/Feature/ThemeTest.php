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
            ->assertSee('#1c1917', false);
    }

    public function test_settings_offer_system_light_and_dark_theme(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        $this->actingAs($user)
            ->get('/settings')
            ->assertOk()
            ->assertSee('Тема')
            ->assertSee('Системная')
            ->assertSee('Светлая')
            ->assertSee('Тёмная')
            ->assertSee('data-theme-choice="light"', false)
            ->assertSee('data-theme-choice="dark"', false);
    }
}
