<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SiteReachableTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_budget_page_loads_the_site_reachable_check_before_offline_drafts(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        $page = $this->actingAs($user)->get('/budget');

        $page->assertOk()
            ->assertSee('src="/site-reachable.js?v=family-money-23"', false)
            ->assertSee('src="/offline-budget.js?v=family-money-23"', false);

        $html = $page->getContent();
        $reachableAt = strpos($html, 'src="/site-reachable.js?v=family-money-23"');
        $draftsAt = strpos($html, 'src="/offline-budget.js?v=family-money-23"');

        $this->assertNotFalse($reachableAt);
        $this->assertNotFalse($draftsAt);
        $this->assertLessThan($draftsAt, $reachableAt);
    }

    public function test_offline_drafts_confirm_the_site_instead_of_trusting_navigator_online(): void
    {
        $drafts = (string) file_get_contents(public_path('offline-budget.js'));
        $reachable = (string) file_get_contents(public_path('site-reachable.js'));
        $worker = (string) file_get_contents(public_path('sw.js'));

        $this->assertStringContainsString('FamilyMoneySiteReachable', $drafts);
        $this->assertStringContainsString('confirmProgramOnline(', $drafts);
        $this->assertStringContainsString('let programOnline = false;', $drafts);
        $this->assertStringNotContainsString('let programOnline = navigator.onLine !== false;', $drafts);
        $this->assertStringContainsString("if (!reachabilityReady) {\n            return false;\n        }", $drafts);
        $this->assertStringContainsString('return !reachabilityReady || !programOnline;', $drafts);
        $this->assertStringContainsString('refreshReachability(true, true);', $drafts);
        $this->assertStringContainsString("window.addEventListener('pageshow'", $drafts);
        $this->assertStringContainsString('snapshotLocked()', $drafts);
        $this->assertStringNotContainsString("if (browserOffline()) {\n        programOnline = false;\n        reachabilityReady = true;\n        applyReachability();\n    }", $drafts);
        $this->assertStringContainsString("const PROBE_PATH = '/app-version';", $reachable);
        $this->assertStringContainsString("cache: 'no-store'", $reachable);
        $this->assertStringNotContainsString("if (browserOffline(opts.navigator)) {\n            return false;\n        }", $reachable);
        $this->assertStringContainsString("url.pathname === '/app-version'", $worker);
        $this->assertStringContainsString("'/site-reachable.js'", $worker);
        $this->assertStringContainsString('family-money-23', $worker);
        $this->assertStringContainsString("cache: 'no-store'", $worker);
        $this->assertStringContainsString('gatewayUnavailable', $reachable);
        $this->assertStringContainsString('markServerUnreachable', $drafts);
        $this->assertStringContainsString('interceptRequest', $drafts);
    }

    public function test_pending_reachability_holds_an_expense_tap_without_showing_the_offline_card(): void
    {
        $process = new Process(['node', base_path('tests/js/offline-budget-pending-check.mjs')], base_path());
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        $this->assertSame("offline-budget pending check passed\n", $process->getOutput());
    }

    public function test_browser_offline_failed_probe_and_successful_probe_decide_program_online(): void
    {
        $process = new Process(['node', base_path('tests/js/site-reachable-check.mjs')], base_path());
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        $this->assertSame("site-reachable check passed\n", $process->getOutput());
    }

    public function test_a_failed_livewire_or_draft_request_switches_the_budget_page_offline(): void
    {
        $process = new Process(['node', base_path('tests/js/offline-budget-unreachable-check.mjs')], base_path());
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        $this->assertSame("offline-budget unreachable check passed\n", $process->getOutput());
    }

    public function test_offline_plan_snapshot_can_expand_and_open_an_ordinary_line_draft(): void
    {
        $process = new Process(['node', base_path('tests/js/offline-budget-snapshot-check.mjs')], base_path());
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        $this->assertSame("offline-budget snapshot check passed\n", $process->getOutput());
    }

    public function test_a_wake_cache_restore_returns_online_after_the_site_answers(): void
    {
        $process = new Process(['node', base_path('tests/js/offline-budget-wake-check.mjs')], base_path());
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        $this->assertSame("offline-budget wake check passed\n", $process->getOutput());
    }
}
