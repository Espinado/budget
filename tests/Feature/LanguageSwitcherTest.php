<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LanguageSwitcherTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_defaults_to_latvian_when_the_browser_asks_for_latvian(): void
    {
        $html = $this->withHeader('Accept-Language', 'lv-LV,lv;q=0.9,en;q=0.8')
            ->get('/register')
            ->assertOk()
            ->assertSee('lang="lv"', false)
            ->assertSee('Saskarnes valoda', false)
            ->assertSee('Русский', false)
            ->assertSee('Latviešu', false)
            ->assertSee('data-flag="ru"', false)
            ->assertSee('data-flag="lv"', false)
            ->assertSee('id="register-locale"', false)
            ->assertSee('<select', false)
            ->assertSee('role="listbox"', false)
            ->assertDontSee('role="radiogroup"', false)
            ->assertDontSee('id="fm-header-language"', false)
            ->getContent();

        $this->assertRegisterLocaleIsSelected($html, 'lv');
    }

    public function test_registration_defaults_to_russian_when_the_browser_asks_for_russian(): void
    {
        $html = $this->withHeader('Accept-Language', 'ru-RU,ru;q=0.9')
            ->get('/register')
            ->assertOk()
            ->assertSee('lang="ru"', false)
            ->assertSee('Язык интерфейса', false)
            ->assertSee('Русский', false)
            ->assertSee('Latviešu', false)
            ->assertSee('data-flag="ru"', false)
            ->assertSee('data-flag="lv"', false)
            ->assertSee('id="register-locale"', false)
            ->assertSee('<select', false)
            ->assertSee('role="listbox"', false)
            ->assertDontSee('role="radiogroup"', false)
            ->getContent();

        $this->assertRegisterLocaleIsSelected($html, 'ru');
    }

    public function test_registration_saves_the_chosen_language_on_the_user(): void
    {
        $this->withHeader('Accept-Language', 'ru-RU,ru;q=0.9')
            ->post('/register', [
                'name' => 'Анна',
                'email' => 'anna@example.com',
                'password' => 'secret-pass',
                'password_confirmation' => 'secret-pass',
                'locale' => 'lv',
            ])
            ->assertRedirect(route('opening'));

        $user = User::query()->where('email', 'anna@example.com')->firstOrFail();

        $this->assertSame('lv', $user->locale);
        $this->assertAuthenticatedAs($user);

        $this->withHeader('Accept-Language', 'ru-RU,ru;q=0.9')
            ->get(route('opening'))
            ->assertOk()
            ->assertSee('lang="lv"', false)
            ->assertSee('Sākuma atlikumi', false)
            ->assertDontSee('Начальные остатки', false);
    }

    public function test_signed_in_header_shows_the_language_switcher_next_to_help(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        $html = $this->actingAs($user)
            ->get('/budget')
            ->assertOk()
            ->assertSee('id="fm-header-help"', false)
            ->assertSee('id="fm-header-language"', false)
            ->assertSee('Русский', false)
            ->assertSee('Latviešu', false)
            ->assertSee('data-flag="ru"', false)
            ->assertSee('data-flag="lv"', false)
            ->assertSee('id="header-locale"', false)
            ->assertSee('<select', false)
            ->assertSee('role="listbox"', false)
            ->assertDontSee('role="radiogroup"', false)
            ->getContent();

        $help = strpos($html, 'id="fm-header-help"');
        $language = strpos($html, 'id="fm-header-language"');
        $theme = strpos($html, 'id="fm-header-theme"');

        $this->assertNotFalse($help);
        $this->assertNotFalse($language);
        $this->assertNotFalse($theme);
        $this->assertTrue($help < $language);
        $this->assertTrue($language < $theme);
    }

    public function test_header_language_switch_is_saved_on_the_user_and_beats_the_browser_language(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        $this->actingAs($user)
            ->from('/budget')
            ->post('/locale', ['locale' => 'lv'])
            ->assertRedirect('/budget');

        $this->assertSame('lv', $user->fresh()->locale);

        $this->withHeader('Accept-Language', 'ru-RU,ru;q=0.9')
            ->actingAs($user->fresh())
            ->get('/budget')
            ->assertOk()
            ->assertSee('lang="lv"', false)
            ->assertSee('Plāns', false)
            ->assertDontSee('>План<', false);
    }

    public function test_guest_language_choice_is_kept_for_the_registration_page(): void
    {
        $this->withHeader('Accept-Language', 'ru-RU,ru;q=0.9')
            ->from('/register')
            ->post('/locale', ['locale' => 'lv'])
            ->assertRedirect('/register');

        $html = $this->withHeader('Accept-Language', 'ru-RU,ru;q=0.9')
            ->get('/register')
            ->assertOk()
            ->assertSee('lang="lv"', false)
            ->assertSee('Saskarnes valoda', false)
            ->getContent();

        $this->assertRegisterLocaleIsSelected($html, 'lv');
    }

    public function test_guest_header_does_not_show_the_language_switcher(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('id="fm-header-help"', false)
            ->assertDontSee('id="fm-header-language"', false);
    }

    private function assertRegisterLocaleIsSelected(string $html, string $locale): void
    {
        $other = $locale === 'lv' ? 'ru' : 'lv';

        $this->assertMatchesRegularExpression('/<option[^>]*value="'.$locale.'"[^>]*selected/', $html);
        $this->assertDoesNotMatchRegularExpression('/<option[^>]*value="'.$other.'"[^>]*selected/', $html);
    }
}
