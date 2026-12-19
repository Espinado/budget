<?php

namespace Tests\Feature;

use App\Enums\CashflowType;
use App\Livewire\Budget\Settings;
use App\Models\Household;
use App\Models\User;
use App\Services\Budget\PeriodCalendar;
use App\Services\Budget\PeriodGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AnchorBridgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_bridge_after_calendar_month_current_ends_day_before_second_new_anchor(): void
    {
        $calendar = new PeriodCalendar;

        $bridge = $calendar->bridgeBounds(CarbonImmutable::parse('2026-01-01'), 11);

        $this->assertNotNull($bridge);
        $this->assertSame('2026-01-01', $bridge[0]->toDateString());
        $this->assertSame('2026-02-10', $bridge[1]->toDateString());
    }

    public function test_no_custom_bridge_when_next_day_is_already_the_new_anchor(): void
    {
        $calendar = new PeriodCalendar;

        $this->assertNull($calendar->bridgeBounds(CarbonImmutable::parse('2026-02-11'), 11));
    }

    public function test_apply_anchor_from_next_builds_bridge_without_gap_and_leaves_current(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'Europe/Riga'));

        [$household, $generator] = $this->householdWithAnchor(1);
        $current = $generator->periodFor($household, CarbonImmutable::parse('2026-12-15'));
        $oldNext = $generator->periodAfter($current);
        $oldNextId = $oldNext->id;

        $this->assertSame('2026-12-01', $current->starts_on->toDateString());
        $this->assertSame('2026-12-31', $current->ends_on->toDateString());
        $this->assertSame('2027-01-01', $oldNext->starts_on->toDateString());
        $this->assertSame('2027-01-31', $oldNext->ends_on->toDateString());

        $result = $generator->applyAnchorFromNext($household, 11);

        $current->refresh();
        $household->refresh();
        $futures = $household->periods()
            ->whereDate('starts_on', '>', $current->ends_on->toDateString())
            ->orderBy('starts_on')
            ->get();

        $this->assertTrue($result['bridge']);
        $this->assertFalse($result['preserved']);
        $this->assertSame(11, $household->anchor_day);
        $this->assertSame('2026-12-01', $current->starts_on->toDateString());
        $this->assertSame('2026-12-31', $current->ends_on->toDateString());
        $this->assertSame(2, $futures->count());
        $this->assertTrue($futures->every(fn ($period) => (int) $period->id !== (int) $oldNextId));

        $bridge = $futures[0];
        $next = $futures[1];

        $this->assertSame('2027-01-01', $bridge->starts_on->toDateString());
        $this->assertSame('2027-02-10', $bridge->ends_on->toDateString());
        $this->assertTrue($bridge->custom_bounds);
        $this->assertSame('2027-02-11', $next->starts_on->toDateString());
        $this->assertSame('2027-03-10', $next->ends_on->toDateString());
        $this->assertFalse($next->custom_bounds);

        $cursor = CarbonImmutable::parse($current->ends_on)->addDay();
        while ($cursor->toDateString() <= $next->ends_on->toDateString()) {
            $home = $generator->periodFor($household->fresh(), $cursor);
            $this->assertTrue(
                $cursor->toDateString() >= $home->starts_on->toDateString()
                && $cursor->toDateString() <= $home->ends_on->toDateString(),
            );
            $cursor = $cursor->addDay();
        }
    }

    public function test_empty_future_periods_are_discarded_when_anchor_changes(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'Europe/Riga'));

        [$household, $generator] = $this->householdWithAnchor(1);
        $current = $generator->periodFor($household, CarbonImmutable::parse('2026-12-15'));
        $january = $generator->periodAfter($current);
        $february = $generator->periodAfter($january);

        $generator->applyAnchorFromNext($household, 11);

        $this->assertModelMissing($january);
        $this->assertModelMissing($february);
        $this->assertSame(11, $household->fresh()->anchor_day);

        $bridge = $household->periods()
            ->whereDate('starts_on', '2027-01-01')
            ->firstOrFail();

        $this->assertSame('2027-02-10', $bridge->ends_on->toDateString());
        $this->assertTrue($bridge->custom_bounds);
    }

    public function test_non_empty_future_keeps_plan_line_and_transaction(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'Europe/Riga'));

        [$household, $generator, $user] = $this->householdWithAnchor(1, withUser: true);
        $income = $household->categories()->create([
            'type' => CashflowType::Income,
            'name' => 'Доход',
            'sort' => 1,
            'color' => '#0f6e6b',
        ]);
        $account = $household->accounts()->create([
            'name' => 'Карта',
            'kind' => 'bank',
            'role' => 'operating',
            'balance_cents' => 0,
            'sort' => 1,
        ]);

        $current = $generator->periodFor($household, CarbonImmutable::parse('2026-12-15'));
        $january = $generator->periodAfter($current);
        $line = $generator->addPlanLine(
            $january,
            $income,
            'Премия',
            50_000,
            CarbonImmutable::parse('2027-01-20'),
        );
        $transaction = $generator->record(
            $household,
            $income,
            CashflowType::Income,
            10_000,
            CarbonImmutable::parse('2027-01-05'),
            null,
            null,
            $user->id,
            $account,
        );

        $this->assertSame($january->id, $transaction->period_id);

        $result = $generator->applyAnchorFromNext($household, 11);

        $line->refresh();
        $transaction->refresh();
        $bridge = $household->periods()
            ->whereDate('starts_on', '2027-01-01')
            ->whereDate('ends_on', '2027-02-10')
            ->firstOrFail();

        $this->assertTrue($result['preserved']);
        $this->assertModelMissing($january);
        $this->assertSame($bridge->id, $line->period_id);
        $this->assertSame($bridge->id, $transaction->period_id);
        $this->assertSame(10_000, $account->fresh()->balance_cents);
    }

    public function test_settings_save_anchor_shows_preview_and_persists_bridge(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'Europe/Riga'));

        [$household, $generator, $user] = $this->householdWithAnchor(1, withUser: true);
        $current = $generator->periodFor($household, CarbonImmutable::parse('2026-12-15'));

        Livewire::actingAs($user)
            ->withQueryParams(['period' => $current->id])
            ->test(Settings::class)
            ->assertSee('День начала периода')
            ->assertSee('01/12/2026')
            ->assertSee('31/12/2026')
            ->set('anchorDay', 11)
            ->assertSee('01/01/2027')
            ->assertSee('10/02/2027')
            ->assertSee('11/02/2027')
            ->assertSee('10/03/2027')
            ->call('saveAnchor')
            ->assertHasNoErrors();

        $household->refresh();
        $current->refresh();

        $this->assertSame(11, $household->anchor_day);
        $this->assertSame('2026-12-01', $current->starts_on->toDateString());
        $this->assertSame('2026-12-31', $current->ends_on->toDateString());

        $bridge = $household->periods()
            ->whereDate('starts_on', '2027-01-01')
            ->firstOrFail();

        $this->assertSame('2027-02-10', $bridge->ends_on->toDateString());
        $this->assertTrue($bridge->custom_bounds);
    }

    /**
     * @return array{0: Household, 1: PeriodGenerator, 2?: User}
     */
    private function householdWithAnchor(int $anchorDay, bool $withUser = false): array
    {
        $household = Household::query()->create([
            'name' => 'Наша семья',
            'currency' => 'EUR',
            'timezone' => 'Europe/Riga',
            'anchor_day' => $anchorDay,
        ]);

        $generator = app(PeriodGenerator::class);

        if (! $withUser) {
            return [$household, $generator];
        }

        $user = User::factory()->create();
        $household->users()->attach($user->id, ['role' => 'owner']);

        return [$household, $generator, $user];
    }
}
