<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RemainByPeriodEndLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_hero_kpi_uses_the_viewed_period_ends_on_in_russian(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        $this->actingAs($user)
            ->get('/budget')
            ->assertOk()
            ->assertSee('Останется к 31 декабря')
            ->assertDontSee('Останется к концу месяца');
    }

    public function test_the_hero_kpi_follows_ends_on_when_the_month_has_thirty_days(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        $this->actingAs($user)
            ->get('/budget')
            ->assertOk()
            ->assertSee('Останется к 30 ноября')
            ->assertDontSee('Останется к концу месяца');
    }

    public function test_latvian_locale_uses_dative_month_after_lidz(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        $this->actingAs($user)
            ->withHeader('Accept-Language', 'lv')
            ->get('/budget')
            ->assertOk()
            ->assertSee('Paliks līdz 31. decembrim')
            ->assertDontSee('Paliks līdz mēneša beigām')
            ->assertDontSee('Останется к концу месяца');
    }
}
