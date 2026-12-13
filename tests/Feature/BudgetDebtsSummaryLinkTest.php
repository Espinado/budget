<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BudgetDebtsSummaryLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_plan_debts_summary_is_one_raised_link_to_debts(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        $page = $this->actingAs($user)->get('/budget');
        $html = $page->getContent();

        $page->assertOk()
            ->assertSee('Нам должны')
            ->assertSee('Мы должны')
            ->assertSee('href="'.route('debts').'"', false)
            ->assertSee('class="fm-debts-link mt-3"', false)
            ->assertSee('class="fm-debts-chevron" aria-hidden="true">›</span>', false);

        $this->assertSame(1, preg_match('/<a href="'.preg_quote(route('debts'), '/').'" class="fm-debts-link mt-3">.*?<\/a>/s', $html, $link));
        $this->assertStringNotContainsString('aria-label=', $link[0]);
        $linkText = trim(preg_replace('/\s+/', ' ', strip_tags($link[0])));
        $this->assertStringContainsString('Долги', $linkText);
        $this->assertStringContainsString('Нам должны '.money(0), $linkText);
        $this->assertStringContainsString('Мы должны '.money(0), $linkText);
        $this->assertSame(1, substr_count($html, 'class="fm-debts-link mt-3"'));

        $css = file_get_contents(resource_path('css/app.css'));
        $this->assertNotFalse($css);
        $this->assertStringContainsString('.fm-debts-link:hover', $css);
        $this->assertStringContainsString('.fm-debts-link:active', $css);
        $this->assertStringContainsString('.fm-debts-link:focus-visible', $css);
        $this->assertStringContainsString('html.dark .fm-debts-link', $css);
        $this->assertStringContainsString('@media (max-width: 1023px)', $css);
        $this->assertStringContainsString('padding-inline-end: 3.25rem', $css);
    }
}
