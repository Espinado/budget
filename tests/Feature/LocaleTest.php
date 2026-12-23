<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_latvian_accept_language_shows_latvian_ui(): void
    {
        $this->withHeader('Accept-Language', 'lv-LV,lv;q=0.9,en;q=0.8')
            ->get('/login')
            ->assertOk()
            ->assertSee('Ienākt', false)
            ->assertDontSee('>Войти<', false)
            ->assertSee('lang="lv"', false);
    }

    public function test_russian_accept_language_keeps_russian_ui(): void
    {
        $this->withHeader('Accept-Language', 'ru-RU,ru;q=0.9')
            ->get('/login')
            ->assertOk()
            ->assertSee('Войти', false)
            ->assertSee('lang="ru"', false);
    }

    public function test_default_without_header_stays_russian(): void
    {
        $this->withHeader('Accept-Language', '')
            ->get('/login')
            ->assertOk()
            ->assertSee('Войти', false)
            ->assertSee('Запомнить меня', false)
            ->assertSee('lang="ru"', false);
    }

    public function test_english_browser_shows_english_ui(): void
    {
        $this->withHeader('Accept-Language', 'en-US,en;q=0.9')
            ->get('/login')
            ->assertOk()
            ->assertSee('Log in', false)
            ->assertDontSee('Войти', false)
            ->assertDontSee('Ienākt', false)
            ->assertSee('lang="en"', false);
    }

    public function test_zero_quality_english_falls_through_to_latvian(): void
    {
        $this->withHeader('Accept-Language', 'en;q=0,lv;q=1')
            ->get('/register')
            ->assertOk()
            ->assertSee('lang="lv"', false)
            ->assertSee('Reģistrācija', false)
            ->assertSee('Latviešu', false)
            ->assertSee('value="lv" selected', false)
            ->assertDontSee('lang="en"', false);
    }

    public function test_help_and_auth_pages_ok_in_latvian(): void
    {
        $this->withHeader('Accept-Language', 'lv')
            ->get('/help')
            ->assertOk()
            ->assertSee('Palīdzība', false)
            ->assertSee('Saturs', false)
            ->assertSee('Navigācija', false)
            ->assertSee('Cik paliks', false)
            ->assertSee('Mēneša plāns', false)
            ->assertSee('Maksājuma reference', false)
            ->assertSee('Banka / līzings', false)
            ->assertSee('Galvene vienmēr ir vienā rindā', false)
            ->assertSee('«ru», «lv» vai «en»', false)
            ->assertSee('«Русский», «Latviešu» un «English»', false)
            ->assertSee('Ikona ir katrā ekrānā, kur galvenē ir jautājuma zīme, arī ieejā.', false)
            ->assertSee('Izvēle tiek glabāta šajā ierīcē un nemaina ģimenes datus.', false)
            ->assertDontSee('Iestatījumos ir tā pati izvēle', false)
            ->assertSee('Personīgais parāds» vai «Banka / līzings', false)
            ->assertSee('informatīvs aprēķins, nekas netiek saglabāts', false)
            ->assertSee('Izveidot parādu ar šiem nosacījumiem', false)
            ->assertSee('Kategorijas', false)
            ->assertSee('Konti', false)
            ->assertSee('Nauda kontos', false)
            ->assertDontSee('Сколько останется', false)
            ->assertDontSee('Референс платежа', false);

        $this->withHeader('Accept-Language', 'lv')
            ->get('/register')
            ->assertOk()
            ->assertSee('Reģistrācija', false)
            ->assertSee('Saskarnes valoda', false)
            ->assertSee('Latviešu', false);

        $this->withHeader('Accept-Language', 'lv')
            ->get('/forgot-password')
            ->assertOk();

        $this->withHeader('Accept-Language', 'en')
            ->get('/help')
            ->assertOk()
            ->assertSee('Help', false)
            ->assertSee('Contents', false)
            ->assertSee('Navigation', false)
            ->assertSee('How much will remain', false)
            ->assertSee('The header is always one row', false)
            ->assertSee('the closed language button shows the flag and the short code', false)
            ->assertSee('«ru», «lv» or «en»', false)
            ->assertSee('«Русский», «Latviešu» and «English»', false)
            ->assertSee('dd/mm/yyyy', false)
            ->assertDontSee('Помощь', false)
            ->assertDontSee('дд/мм/гггг', false);

        $this->withHeader('Accept-Language', 'en')
            ->get('/register')
            ->assertOk()
            ->assertSee('Registration', false)
            ->assertSee('Interface language', false)
            ->assertSee('English', false)
            ->assertSee('data-flag="en"', false)
            ->assertSee('Русский', false)
            ->assertSee('Latviešu', false);
    }

    public function test_help_still_russian_by_default_for_existing_assertions(): void
    {
        $this->get('/help')
            ->assertOk()
            ->assertSee('Помощь')
            ->assertSee('Всего денег на счетах');
    }
}
