<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\AppLocale;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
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
            ->assertSee('English', false)
            ->assertSee('data-flag="ru"', false)
            ->assertSee('data-flag="lv"', false)
            ->assertSee('data-flag="en"', false)
            ->assertSee('id="register-locale"', false)
            ->assertSee('<select', false)
            ->assertSee('role="listbox"', false)
            ->assertDontSee('role="radiogroup"', false)
            ->assertDontSee('id="fm-header-language"', false)
            ->getContent();

        $this->assertRegisterLocaleIsSelected($html, 'lv');
        $this->assertSame(['ru', 'en'], $this->listboxLocales($html, 'register-locale-list'));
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
            ->assertSee('English', false)
            ->assertSee('data-flag="ru"', false)
            ->assertSee('data-flag="lv"', false)
            ->assertSee('data-flag="en"', false)
            ->assertSee('id="register-locale"', false)
            ->assertSee('<select', false)
            ->assertSee('role="listbox"', false)
            ->assertDontSee('role="radiogroup"', false)
            ->getContent();

        $this->assertRegisterLocaleIsSelected($html, 'ru');
        $this->assertSame(['lv', 'en'], $this->listboxLocales($html, 'register-locale-list'));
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
            ->assertSee('class="fm-language-trigger-name">ru</span>', false)
            ->assertSee('Русский', false)
            ->assertSee('Latviešu', false)
            ->assertSee('English', false)
            ->assertSee('data-flag="ru"', false)
            ->assertSee('data-flag="lv"', false)
            ->assertSee('data-flag="en"', false)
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
        $this->assertSame(['ru', 'en'], $this->listboxLocales($html, 'register-locale-list'));
    }

    public function test_guest_can_switch_registration_to_english(): void
    {
        $this->withHeader('Accept-Language', 'ru-RU,ru;q=0.9')
            ->from('/register')
            ->post('/locale', ['locale' => 'en'])
            ->assertRedirect('/register');

        $html = $this->withHeader('Accept-Language', 'ru-RU,ru;q=0.9')
            ->get('/register')
            ->assertOk()
            ->assertSee('lang="en"', false)
            ->assertSee('Interface language', false)
            ->assertSee('Create account', false)
            ->getContent();

        $this->assertRegisterLocaleIsSelected($html, 'en');
        $this->assertSame(['ru', 'lv'], $this->listboxLocales($html, 'register-locale-list'));
        $this->assertSeeRegistrationEnglishChoice($html);
    }

    public function test_language_selects_list_exactly_the_shipped_locales(): void
    {
        $expected = AppLocale::supported();

        $this->assertSame($expected, AppLocale::supported());
        $this->assertFileExists(lang_path('lv.json'));
        $this->assertFileExists(lang_path('en.json'));
        $this->assertContains(AppLocale::English, $expected);
        $this->assertSame('English', AppLocale::nativeName(AppLocale::English));

        $register = $this->get('/register')->assertOk()->getContent();
        $this->assertSame($expected, $this->selectOptionValues($register, 'register-locale'));
        $this->assertSame($this->otherLocales($expected, 'ru'), $this->listboxLocales($register, 'register-locale-list'));
        $this->assertStringNotContainsString('Dummy', $register);

        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $header = $this->actingAs($user)->get('/budget')->assertOk()->getContent();

        $this->assertSame($expected, $this->selectOptionValues($header, 'header-locale'));
        $this->assertSame($this->otherLocales($expected, 'ru'), $this->listboxLocales($header, 'header-locale-list'));
        $this->assertStringNotContainsString('Dummy', $header);
        $this->assertStringContainsString('class="fm-language-trigger-name">ru</span>', $header);
    }

    public function test_registration_defaults_to_english_when_the_browser_asks_for_english(): void
    {
        $html = $this->withHeader('Accept-Language', 'en-GB,en;q=0.9')
            ->get('/register')
            ->assertOk()
            ->assertSee('lang="en"', false)
            ->assertSee('Interface language', false)
            ->assertSee('English', false)
            ->assertSee('Русский', false)
            ->assertSee('Latviešu', false)
            ->assertSee('data-flag="en"', false)
            ->assertSee('data-flag="ru"', false)
            ->assertSee('data-flag="lv"', false)
            ->assertSee('id="register-locale"', false)
            ->getContent();

        $this->assertRegisterLocaleIsSelected($html, 'en');
        $this->assertMatchesRegularExpression('/<option[^>]*value="en"[^>]*>English<\/option>/', $html);
        $this->assertSeeRegistrationEnglishChoice($html);
        $this->assertSame(['ru', 'lv'], $this->listboxLocales($html, 'register-locale-list'));
    }

    public function test_signed_in_english_header_shows_the_compact_en_code(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $user->forceFill(['locale' => 'en'])->save();

        $html = $this->actingAs($user->fresh())
            ->get('/budget')
            ->assertOk()
            ->assertSee('lang="en"', false)
            ->assertSee('class="fm-language-trigger-name">en</span>', false)
            ->assertSee('English', false)
            ->assertSee('data-flag="en"', false)
            ->assertSee('Plan', false)
            ->assertDontSee('>План<', false)
            ->getContent();

        $this->assertSame(['ru', 'lv'], $this->listboxLocales($html, 'header-locale-list'));
    }

    public function test_guest_header_does_not_show_the_language_switcher(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('id="fm-header-help"', false)
            ->assertDontSee('id="fm-header-language"', false);
    }

    public function test_register_page_renders_when_the_locale_route_name_is_missing(): void
    {
        $routes = app('router')->getRoutes();
        $route = $routes->getByName('locale.update');

        $this->assertNotNull($route);

        unset($route->action['as']);
        $routes->refreshNameLookups();

        $this->assertFalse(Route::has('locale.update'));

        $this->get('/register')
            ->assertOk()
            ->assertSee('data-locale-url="'.url('/locale').'"', false)
            ->assertSee('id="register-locale"', false);
    }

    private function assertSeeRegistrationEnglishChoice(string $html): void
    {
        $this->assertMatchesRegularExpression(
            '/class="fm-language-trigger-name">English<\/span>/',
            $html,
        );
        $this->assertStringContainsString('data-flag="en"', $html);
        $this->assertDoesNotMatchRegularExpression('/<li[^>]*id="register-locale-en"/', $html);
        $this->assertSame(1, preg_match('/<li[^>]*id="register-locale-ru"[^>]*>(.*?)<\/li>/s', $html, $russian));
        $this->assertStringContainsString('data-flag="ru"', $russian[1]);
        $this->assertStringContainsString('<span>Русский</span>', $russian[1]);
        $this->assertSame(1, preg_match('/<li[^>]*id="register-locale-lv"[^>]*>(.*?)<\/li>/s', $html, $latvian));
        $this->assertStringContainsString('data-flag="lv"', $latvian[1]);
        $this->assertStringContainsString('<span>Latviešu</span>', $latvian[1]);
    }

    /**
     * @param  list<string>  $locales
     * @return list<string>
     */
    private function otherLocales(array $locales, string $current): array
    {
        return array_values(array_filter($locales, fn (string $locale): bool => $locale !== $current));
    }

    private function assertRegisterLocaleIsSelected(string $html, string $locale): void
    {
        $this->assertMatchesRegularExpression('/<option[^>]*value="'.$locale.'"[^>]*selected/', $html);

        foreach (AppLocale::supported() as $other) {
            if ($other === $locale) {
                continue;
            }

            $this->assertDoesNotMatchRegularExpression('/<option[^>]*value="'.$other.'"[^>]*selected/', $html);
        }
    }

    /**
     * @return list<string>
     */
    private function selectOptionValues(string $html, string $selectId): array
    {
        $this->assertSame(1, preg_match('/<select[^>]*id="'.$selectId.'"[^>]*>(.*?)<\/select>/s', $html, $select));
        preg_match_all('/<option[^>]*value="([^"]+)"/', $select[1], $options);

        return $options[1];
    }

    /**
     * @return list<string>
     */
    private function listboxLocales(string $html, string $listId): array
    {
        $this->assertSame(1, preg_match('/<ul[^>]*id="'.$listId.'"[^>]*>(.*?)<\/ul>/s', $html, $list));
        preg_match_all('/data-locale="([^"]+)"/', $list[1], $locales);

        return $locales[1];
    }
}
