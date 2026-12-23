<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\User;
use App\Services\Budget\PeriodGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class NotificationPermissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_switch_and_help_follow_the_phone_permission(): void
    {
        $user = $this->member();

        $this->actingAs($user)
            ->get('/settings')
            ->assertOk()
            ->assertSee('id="payment-reminders-switch"', false)
            ->assertSee('Переключатель следует разрешению телефона или браузера')
            ->assertSee('Если телефон запретил уведомления, переключатель выключен')
            ->assertSee('notification-copy-denied', false)
            ->assertSee('Программа не может включить их сама');

        $this->get('/help')
            ->assertOk()
            ->assertSee('Переключатель следует разрешению телефона или браузера')
            ->assertSee('Если телефон ещё не спрашивал разрешение и переключатель включён')
            ->assertSee('Если телефон запретил уведомления, переключатель выключен')
            ->assertSee('откройте настройки телефона или браузера и разрешите уведомления')
            ->assertSee('При следующем открытии программа снова читает разрешение телефона');

        auth()->logout();

        $this->withHeader('Accept-Language', 'lv')
            ->get('/help')
            ->assertOk()
            ->assertSee('Slēdzis seko tālruņa vai pārlūka atļaujai', false)
            ->assertSee('Ja tālrunis paziņojumus aizliedza, slēdzis ir izslēgts', false)
            ->assertSee('atveriet tālruņa vai pārlūka iestatījumus un atļaujiet paziņojumus', false)
            ->assertSee('Nākamajā atvēršanas reizē programma atkal nolasa tālruņa atļauju', false);
    }

    public function test_granted_denied_and_later_permission_change_update_the_switch_and_subscription(): void
    {
        $script = (string) file_get_contents(public_path('push-reminders.js'));

        $this->assertStringContainsString('Notification.permission', $script);
        $this->assertStringContainsString('syncWithPhonePermission', $script);
        $this->assertStringContainsString('visibilitychange', $script);
        $this->assertStringContainsString('pageshow', $script);

        $process = new Process(['node', base_path('tests/js/notification-permission-check.mjs')], base_path());
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        $this->assertSame("notification permission check passed\n", $process->getOutput());
    }

    private function member(): User
    {
        $household = Household::query()->create([
            'name' => 'Наша семья',
            'currency' => 'EUR',
            'timezone' => 'Europe/Riga',
            'anchor_day' => 1,
        ]);
        $user = User::factory()->create([
            'email' => 'anna@family.test',
            'locale' => 'ru',
        ]);
        $user->households()->attach($household->id, ['role' => 'owner']);
        $household->accounts()->create([
            'name' => 'Наличные',
            'kind' => 'cash',
            'role' => 'operating',
            'balance_cents' => 0,
            'sort' => 10,
        ]);
        app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2026-12-23'));

        return $user;
    }
}
