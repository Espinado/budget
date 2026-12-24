<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_guests_are_asked_to_log_in(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Помощь и контакты')
            ->assertSee('План, счета и долги семьи в одном приложении.')
            ->assertSee('display-mode: standalone', false)
            ->assertDontSee('Скачать')
            ->assertDontSee('скачивают на компьютер')
            ->assertDontSee('Поставьте Family Money на компьютер')
            ->assertDontSee('downloads/FamilyMoney-Setup.exe', false)
            ->assertDontSee('>К бюджету<', false)
            ->assertDontSee('id="install-banner"', false)
            ->assertSee('Содержание')
            ->assertSee('id="start"', false)
            ->assertSee('id="offline"', false);
        $this->get('/budget')->assertRedirect('/login');
        $this->get('/login')->assertOk();
    }
}
