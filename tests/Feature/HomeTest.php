<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomeTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_can_read_the_full_help_and_contacts_on_the_homepage(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Контакты')
            ->assertSee('Почта поддержки')
            ->assertSee(config('mail.support_address'))
            ->assertSee('mailto:'.config('mail.support_address'), false)
            ->assertSee('Помощь')
            ->assertSee('Содержание')
            ->assertSee('С чего начать?')
            ->assertSee('href="#start"', false)
            ->assertSee('href="#support"', false)
            ->assertSee('href="#offline"', false)
            ->assertSee('href="#phone"', false)
            ->assertSee('id="contacts"', false)
            ->assertSee('id="start"', false)
            ->assertSee('id="offline"', false)
            ->assertSee('Офлайн начинается, когда нет интернета или сервер не отвечает.')
            ->assertSee('«Добавить расход», «Добавить приход» и «Перевод» открывают черновик.')
            ->assertSee('Сервер принимает обычный расход и приход текущего месяца, и перевод между своими счетами.')
            ->assertSee('id="phone"', false)
            ->assertSee('images/help/register.jpg', false)
            ->assertSee('id="home-locale"', false)
            ->assertSee('id="fm-header-help"', false)
            ->assertDontSee('← К бюджету')
            ->assertDontSee('К бюджету')
            ->assertDontSee('href="'.route('dashboard').'"', false)
            ->assertDontSee('href="'.route('help').'"', false)
            ->assertDontSee('downloads/FamilyMoney-Setup.exe', false)
            ->assertDontSee('Скачать');
    }

    public function test_the_homepage_help_repeats_the_in_app_help_strings(): void
    {
        $help = (string) file_get_contents(resource_path('views/help.blade.php'));
        preg_match_all("/__\\('((?:\\\\'|[^'])*)'/", $help, $matches);

        $skip = [
            '← К бюджету',
            '← К регистрации',
        ];

        $page = $this->get('/')->assertOk();

        foreach (array_unique($matches[1]) as $key) {
            if (in_array($key, $skip, true)) {
                continue;
            }

            $page->assertSee(__($key));
        }
    }

    public function test_the_homepage_help_is_readable_in_latvian_and_english(): void
    {
        $this->withHeader('Accept-Language', 'lv')
            ->get('/')
            ->assertOk()
            ->assertSee('Kontakti', false)
            ->assertSee('Saturs', false)
            ->assertSee('Ar ko sākt?', false)
            ->assertSee('Ja izdevums ir, bet daļa ir mazāka par pusi procenta, raksta daļu ar desmitdaļu, piemēram 0,4 %, nevis 0 %.', false)
            ->assertSee('Bezsaistes režīms sākas, kad nav interneta vai serveris neatbild.', false)
            ->assertSee('Kategorijas, kas jau ir momentuzņēmumā, var atvērt: redzamas šī momentuzņēmuma rindas un datumi.', false)
            ->assertDontSee('Содержание', false)
            ->assertDontSee('К бюджету');

        $this->withHeader('Accept-Language', 'en')
            ->get('/')
            ->assertOk()
            ->assertSee('Contacts', false)
            ->assertSee('Contents', false)
            ->assertSee('Where to start?', false)
            ->assertSee('If there is an expense and the share is under half a percent, the share is written with a tenth, for example 0,4 %, not 0 %.', false)
            ->assertSee('Offline starts when there is no internet, or the server does not answer.', false)
            ->assertSee('Categories that are already on the snapshot can be expanded: the lines and dates from that snapshot are visible.', false)
            ->assertDontSee('Содержание', false)
            ->assertDontSee('К бюджету');
    }

    public function test_a_guest_can_switch_the_homepage_language(): void
    {
        $this->from('/')
            ->post('/locale', ['locale' => 'en'])
            ->assertRedirect('/');

        $this->get('/')
            ->assertOk()
            ->assertSee('lang="en"', false)
            ->assertSee('Contents', false)
            ->assertSee('Contacts', false);
    }

    public function test_a_signed_in_homepage_has_no_link_into_the_budget(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/')
            ->assertOk()
            ->assertSee('Содержание')
            ->assertSee('id="start"', false)
            ->assertDontSee('К бюджету')
            ->assertDontSee('href="'.route('dashboard').'"', false);
    }
}
