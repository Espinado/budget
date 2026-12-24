<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContactsTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_can_read_help_and_contacts_without_signing_in(): void
    {
        $this->get('/contacts')
            ->assertOk()
            ->assertSee('Помощь и контакты')
            ->assertSee('Контакты')
            ->assertSee('Почта поддержки')
            ->assertSee(config('mail.support_address'))
            ->assertSee('mailto:'.config('mail.support_address'), false)
            ->assertSee('Помощь')
            ->assertSee('С чего начать?')
            ->assertSee('Содержание')
            ->assertSee('id="contacts"', false)
            ->assertSee('id="start"', false)
            ->assertSee('id="offline"', false)
            ->assertSee('Офлайн начинается, когда нет интернета или сервер не отвечает.')
            ->assertSee('«Добавить расход», «Добавить приход» и «Перевод» открывают черновик.')
            ->assertSee('Сервер принимает обычный расход и приход текущего месяца, и перевод между своими счетами.')
            ->assertSee('id="phone"', false)
            ->assertSee('images/help/register.jpg', false)
            ->assertSee('Напишите, если что-то не получается')
            ->assertSee('id="contacts-locale"', false)
            ->assertDontSee('← К бюджету')
            ->assertDontSee('id="install-banner"', false)
            ->assertDontSee('downloads/FamilyMoney-Setup.exe', false)
            ->assertDontSee('Скачать');
    }

    public function test_the_public_help_repeats_the_in_app_help_strings_from_main(): void
    {
        $help = (string) file_get_contents(resource_path('views/help.blade.php'));
        preg_match_all("/__\\('((?:\\\\'|[^'])*)'/", $help, $matches);

        $skip = [
            '← К бюджету',
            '← К регистрации',
        ];

        $page = $this->get('/contacts')->assertOk();

        foreach (array_unique($matches[1]) as $key) {
            if (in_array($key, $skip, true)) {
                continue;
            }

            $page->assertSee(__($key));
        }
    }

    public function test_contacts_are_readable_in_latvian_and_english(): void
    {
        $this->withHeader('Accept-Language', 'lv')
            ->get('/contacts')
            ->assertOk()
            ->assertSee('Palīdzība un kontakti', false)
            ->assertSee('Kontakti', false)
            ->assertSee('Atbalsta e-pasts', false)
            ->assertSee(config('mail.support_address'))
            ->assertSee('Palīdzība', false)
            ->assertSee('Saturs', false)
            ->assertSee('Ar ko sākt?', false)
            ->assertSee('Bezsaistes režīms sākas, kad nav interneta vai serveris neatbild.', false)
            ->assertSee('Kategorijas, kas jau ir momentuzņēmumā, var atvērt: redzamas šī momentuzņēmuma rindas un datumi.', false)
            ->assertSee('«Ierakstīt» parastā plāna rindā atver šo melnrakstu, un rinda jau ir izvēlēta.', false)
            ->assertSee('Rindas atlikums, josla un «paliks» nemainās, līdz serveris melnrakstu pieņem.', false)
            ->assertDontSee('Помощь и контакты', false);

        $this->withHeader('Accept-Language', 'en')
            ->get('/contacts')
            ->assertOk()
            ->assertSee('Help and contacts', false)
            ->assertSee('Contacts', false)
            ->assertSee('Support email', false)
            ->assertSee(config('mail.support_address'))
            ->assertSee('Help', false)
            ->assertSee('Contents', false)
            ->assertSee('Where to start?', false)
            ->assertSee('Offline starts when there is no internet, or the server does not answer.', false)
            ->assertSee('Categories that are already on the snapshot can be expanded: the lines and dates from that snapshot are visible.', false)
            ->assertSee('“Record” on an ordinary plan line opens this draft, and the line is already selected.', false)
            ->assertSee('The line remainder, the bar, and “will remain” do not change until the server accepts the draft.', false)
            ->assertDontSee('Помощь и контакты', false);
    }

    public function test_the_home_page_links_to_contacts_and_has_no_download_or_install_prompt(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee(route('contacts'), false)
            ->assertSee('Помощь и контакты')
            ->assertSee('Контакты')
            ->assertSee(route('privacy'), false)
            ->assertSee('План, счета и долги семьи в одном приложении.')
            ->assertSee('Содержание')
            ->assertSee('id="start"', false)
            ->assertSee('id="offline"', false)
            ->assertDontSee('К бюджету')
            ->assertDontSee('href="'.route('dashboard').'"', false)
            ->assertDontSee('Скачать')
            ->assertDontSee('скачивают на компьютер')
            ->assertDontSee('Поставьте Family Money на компьютер')
            ->assertDontSee('downloads/FamilyMoney-Setup.exe', false)
            ->assertDontSee('id="install-banner"', false)
            ->assertDontSee('Установочный файл для Windows.');

        $this->withHeader('Accept-Language', 'lv')
            ->get('/')
            ->assertOk()
            ->assertSee('Plāns, konti un ģimenes parādi ir vienā lietotnē.', false)
            ->assertSee('Saturs', false)
            ->assertDontSee('lejupielādē datorā', false)
            ->assertDontSee('Uzstādiet Family Money datorā', false)
            ->assertDontSee('downloads/FamilyMoney-Setup.exe', false)
            ->assertDontSee('id="install-banner"', false);

        $this->withHeader('Accept-Language', 'en')
            ->get('/')
            ->assertOk()
            ->assertSee('The family plan, accounts and debts are in one app.', false)
            ->assertSee('Contents', false)
            ->assertDontSee('download it to a computer', false)
            ->assertDontSee('Install Family Money on a computer', false)
            ->assertDontSee('downloads/FamilyMoney-Setup.exe', false)
            ->assertDontSee('id="install-banner"', false);
    }

    public function test_a_guest_can_switch_the_contacts_page_language(): void
    {
        $this->from('/contacts')
            ->post('/locale', ['locale' => 'en'])
            ->assertRedirect('/contacts');

        $this->get('/contacts')
            ->assertOk()
            ->assertSee('lang="en"', false)
            ->assertSee('Help and contacts', false)
            ->assertSee('Contacts', false);
    }
}
