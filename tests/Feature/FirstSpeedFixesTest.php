<?php

namespace Tests\Feature;

use App\Enums\CashflowType;
use App\Livewire\Budget\Dashboard;
use App\Models\User;
use App\Support\AppRelease;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class FirstSpeedFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_pages_skip_livewire_and_the_budget_page_still_loads_it(): void
    {
        foreach (['/', '/login', '/register', '/help', '/contacts', '/privacy'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();

            $this->assertDoesNotMatchRegularExpression('/livewire(\.min)?\.js/', $html);
        }

        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        $this->actingAs($user)
            ->get('/budget')
            ->assertOk()
            ->assertSee('livewire.js', false);
    }

    public function test_help_screenshots_stay_on_the_manual_and_load_lazily(): void
    {
        foreach (['/', '/help', '/contacts'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();

            $this->assertStringContainsString('С чего начать?', $html);
            $this->assertStringContainsString('images/help/register.jpg', $html);
            $this->assertMatchesRegularExpression('/<img loading="lazy" src="[^"]*images\/help\/register\.jpg"/', $html);
            $this->assertDoesNotMatchRegularExpression('/<img src="[^"]*images\/help\/[^"]+"/', $html);
        }
    }

    public function test_the_release_version_is_stored_until_it_is_remembered_again(): void
    {
        $path = AppRelease::path();
        $previous = is_file($path) ? (string) file_get_contents($path) : null;

        try {
            $remembered = AppRelease::remember();
            file_put_contents($path, 'stored-release');

            $this->assertSame('stored-release', AppRelease::current());
            $versionResponse = $this->get('/app-version')
                ->assertOk()
                ->assertJson(['version' => 'stored-release']);
            $this->assertStringContainsString('no-store', (string) $versionResponse->headers->get('cache-control'));

            $this->get('/login')
                ->assertOk()
                ->assertSee('name="app-version" content="stored-release"', false);

            $this->artisan('app:release')->assertSuccessful();
            $this->assertSame($remembered, AppRelease::current());
            $this->assertNotSame('stored-release', AppRelease::current());
        } finally {
            if ($previous === null) {
                @unlink($path);
            } else {
                file_put_contents($path, $previous);
            }
        }
    }

    public function test_typing_an_expense_amount_does_not_need_a_live_plan_redraw(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $category = $household->categories()
            ->where('type', CashflowType::Expense)
            ->whereDoesntHave('transactions')
            ->orderBy('id')
            ->firstOrFail();

        $page = Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('openQuick', 'expense')
            ->assertSeeHtml('wire:model="quickAmount"')
            ->assertDontSeeHtml('wire:model.live="quickAmount"')
            ->assertSeeHtml('disabled');

        $page->set('quickAmount', '12,50')
            ->call('chooseQuickCategory', $category->id)
            ->assertSet('quickAmount', '12,50')
            ->assertSet('quickCategoryId', $category->id);

        Livewire::actingAs($user)
            ->test(Dashboard::class)
            ->call('openQuick', 'expense')
            ->set('quickAmount', '')
            ->call('saveQuick')
            ->assertHasErrors(['quickAmount']);
    }

    public function test_hashed_build_files_can_be_cached_and_the_service_worker_cache_name_changed(): void
    {
        $worker = (string) file_get_contents(public_path('sw.js'));
        $pwa = (string) file_get_contents(public_path('pwa.js'));
        $htaccess = (string) file_get_contents(public_path('.htaccess'));

        $this->assertStringContainsString("const VERSION = 'family-money-25';", $worker);
        $this->assertStringContainsString("const CACHE = 'family-money-budget-25';", $worker);
        $this->assertStringContainsString("url.pathname.startsWith('/build/assets/')", $worker);
        $this->assertStringContainsString('caches.match(request)', $worker);
        $this->assertStringContainsString("url.pathname === '/app-version'", $worker);
        $this->assertStringContainsString('lastVersionCheckAt', $pwa);
        $this->assertStringContainsString('max-age=31536000, immutable', $htaccess);
        $this->assertStringContainsString('FM_HASHED_BUILD', $htaccess);
        $this->assertStringContainsString('build/assets/', $htaccess);
    }
}
