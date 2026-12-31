<?php

namespace App\Services\Budget;

use App\Enums\CashflowType;
use App\Enums\PlanFulfillment;
use App\Models\Account;
use App\Models\BudgetPeriod;
use App\Models\Category;
use App\Models\Debt;
use App\Models\DebtInstallment;
use App\Models\Household;
use App\Models\PlanLine;
use App\Models\PlanTemplate;
use App\Models\Transaction;
use App\Support\EarlyPayoff;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class PeriodGenerator
{
    public int $lastCopiedCount = 0;

    public function __construct(private PeriodCalendar $calendar) {}

    public function periodFor(Household $household, CarbonInterface $date): BudgetPeriod
    {
        $day = CarbonImmutable::parse($date->toDateString());
        $existing = $this->containing($household, $day);

        if ($existing) {
            return $existing;
        }

        $latest = $household->periods()->orderByDesc('ends_on')->first();
        $earliest = $household->periods()->orderBy('starts_on')->first();

        if ($latest === null || $earliest === null) {
            [$start, $end] = $this->calendar->boundsFor($day, $household->anchor_day);

            return $this->createFromBounds($household, $start, $end);
        }

        if ($day->toDateString() > $latest->ends_on->toDateString()) {
            $cursor = $latest;

            while ($cursor->ends_on->toDateString() < $day->toDateString()) {
                $cursor = $this->periodAfter($cursor);
            }

            return $cursor;
        }

        if ($day->toDateString() < $earliest->starts_on->toDateString()) {
            $cursor = $earliest;

            while ($cursor->starts_on->toDateString() > $day->toDateString()) {
                $cursor = $this->periodBefore($cursor);
            }

            return $cursor;
        }

        return $this->fillGap($household, $day);
    }

    public function periodAfter(BudgetPeriod $period, bool $seedTemplates = true): BudgetPeriod
    {
        $period->loadMissing('household');
        $start = CarbonImmutable::parse($period->ends_on)->addDay();
        $existing = $this->containing($period->household, $start);

        if ($existing) {
            return $existing;
        }

        $naturalEnd = $this->calendar->boundsFor($start, $period->household->anchor_day)[1];
        $next = BudgetPeriod::query()
            ->where('household_id', $period->household_id)
            ->whereDate('starts_on', '>', $period->ends_on->toDateString())
            ->orderBy('starts_on')
            ->first();

        $end = $naturalEnd;
        $custom = false;

        if ($next && $next->starts_on->toDateString() <= $naturalEnd->toDateString()) {
            $end = CarbonImmutable::parse($next->starts_on)->subDay();
            $custom = true;
        }

        if ($end->toDateString() < $start->toDateString()) {
            throw new InvalidArgumentException(__('Нельзя построить следующий период: соседний период перекрывает дату.'));
        }

        return $this->createFromBounds($period->household, $start, $end, $custom, $seedTemplates);
    }

    public function copyPlanOntoNext(BudgetPeriod $period): BudgetPeriod
    {
        $next = $this->periodAfter($period);
        $lines = $period->planLines()->with(['category', 'account'])->orderBy('id')->get();
        $this->lastCopiedCount = 0;
        $debtLineIds = DebtInstallment::query()
            ->whereIn('plan_line_id', $lines->modelKeys())
            ->pluck('plan_line_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $linkedIds = PlanLine::query()
            ->where('period_id', $next->id)
            ->whereNotNull('source_line_id')
            ->pluck('source_line_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $unlinked = PlanLine::query()
            ->where('period_id', $next->id)
            ->whereNull('source_line_id')
            ->orderBy('id')
            ->get();

        foreach ($lines as $line) {
            if (in_array((int) $line->id, $debtLineIds, true) || in_array((int) $line->id, $linkedIds, true)) {
                continue;
            }

            if ($line->origin_period_id !== null && (int) $line->origin_period_id === (int) $next->id) {
                continue;
            }

            // Same category + title absorbs template shells (often 0 €) instead of duplicating.
            $match = $unlinked->first(fn (PlanLine $existing) => (int) $existing->category_id === (int) $line->category_id
                && $existing->title === $line->title);

            $expectedOn = $this->dateInPeriod(
                $line->expected_on ? CarbonImmutable::parse($line->expected_on)->addMonthNoOverflow() : null,
                $next,
            );

            if ($match) {
                $match->update([
                    'source_line_id' => $line->id,
                    'amount_cents' => $line->amount_cents,
                    'expected_on' => $expectedOn?->toDateString(),
                    'account_id' => $line->account?->id,
                    'fulfillment' => $line->fulfillment ?? PlanFulfillment::Expense,
                ]);
                $unlinked = $unlinked->reject(fn (PlanLine $existing) => (int) $existing->id === (int) $match->id)->values();
                $this->lastCopiedCount++;

                continue;
            }

            $created = $this->addPlanLine(
                $next,
                $line->category,
                $line->title,
                $line->amount_cents,
                $expectedOn,
                account: $line->account,
                fulfillment: $line->fulfillment,
            );
            $created->update(['source_line_id' => $line->id]);
            $this->lastCopiedCount++;
        }

        $this->dropDuplicateTemplateShells($next);

        return $next;
    }

    private function dropDuplicateTemplateShells(BudgetPeriod $period): void
    {
        $kept = PlanLine::query()
            ->where('period_id', $period->id)
            ->whereNotNull('source_line_id')
            ->get(['category_id', 'title']);

        if ($kept->isEmpty()) {
            return;
        }

        PlanLine::query()
            ->where('period_id', $period->id)
            ->whereNull('source_line_id')
            ->whereNotNull('template_id')
            ->where('amount_cents', 0)
            ->orderBy('id')
            ->get()
            ->each(function (PlanLine $orphan) use ($kept): void {
                $duplicate = $kept->contains(
                    fn (PlanLine $row) => (int) $row->category_id === (int) $orphan->category_id
                        && $row->title === $orphan->title,
                );

                if ($duplicate) {
                    $orphan->delete();
                }
            });
    }

    public function periodBefore(BudgetPeriod $period): BudgetPeriod
    {
        $period->loadMissing('household');
        $end = CarbonImmutable::parse($period->starts_on)->subDay();
        $existing = $this->containing($period->household, $end);

        if ($existing) {
            return $existing;
        }

        $start = $this->calendar->boundsFor($end, $period->household->anchor_day)[0];
        $previous = BudgetPeriod::query()
            ->where('household_id', $period->household_id)
            ->whereDate('ends_on', '<', $period->starts_on->toDateString())
            ->orderByDesc('ends_on')
            ->first();
        $custom = false;

        if ($previous) {
            $afterPrevious = CarbonImmutable::parse($previous->ends_on)->addDay();

            if ($afterPrevious->toDateString() > $start->toDateString()) {
                $start = $afterPrevious;
                $custom = true;
            }
        }

        if ($start->toDateString() > $end->toDateString()) {
            throw new InvalidArgumentException(__('Нельзя построить предыдущий период: соседний период перекрывает дату.'));
        }

        return $this->createFromBounds($period->household, $start, $end, $custom);
    }

    public function updateBounds(BudgetPeriod $period, CarbonInterface $start, CarbonInterface $end): void
    {
        $start = CarbonImmutable::parse($start->toDateString());
        $end = CarbonImmutable::parse($end->toDateString());
        $this->assertCanOccupy($period, $start, $end);

        $period->update([
            'starts_on' => $start->toDateString(),
            'ends_on' => $end->toDateString(),
            'custom_bounds' => true,
        ]);
    }

    public function alignToAnchor(BudgetPeriod $period): void
    {
        $period->loadMissing('household');
        $household = $period->household;
        $today = CarbonImmutable::now($household->timezone)->toDateString();
        $reference = $period->starts_on->toDateString();

        if ($today >= $reference && $today <= $period->ends_on->toDateString()) {
            $reference = $today;
        }

        [$start, $end] = $this->calendar->boundsFor(CarbonImmutable::parse($reference), $household->anchor_day);
        $this->assertCanOccupy($period, $start, $end);

        $period->update([
            'starts_on' => $start->toDateString(),
            'ends_on' => $end->toDateString(),
            'custom_bounds' => false,
        ]);
    }

    public function useCalendarMonths(Household $household): void
    {
        $household->update(['anchor_day' => 1]);

        $periods = $household->periods()->orderBy('starts_on')->orderBy('id')->get();
        $assigned = [];

        foreach ($periods as $period) {
            $month = CarbonImmutable::parse($period->starts_on)->startOfMonth();
            $key = $month->format('Y-m');

            if (isset($assigned[$key])) {
                throw new InvalidArgumentException(__('Два периода попадают в один календарный месяц.'));
            }

            $assigned[$key] = [$period, $month, $month->endOfMonth()->startOfDay()];
        }

        foreach ($assigned as [$period, $start, $end]) {
            $period->update([
                'starts_on' => $start->toDateString(),
                'ends_on' => $end->toDateString(),
                'custom_bounds' => false,
            ]);
        }

        $this->rehomeByDate($household);
    }

    /**
     * Preview of apply-from-next-with-bridge for Settings.
     *
     * @return array{
     *     current: array{start: CarbonImmutable, end: CarbonImmutable},
     *     bridge: array{start: CarbonImmutable, end: CarbonImmutable}|null,
     *     next: array{start: CarbonImmutable, end: CarbonImmutable}
     * }
     */
    public function previewAnchorChange(Household $household, int $anchorDay, ?CarbonInterface $asOf = null): array
    {
        $anchorDay = max(1, min(31, $anchorDay));
        $asOf = CarbonImmutable::parse(($asOf ?? CarbonImmutable::now($household->timezone))->toDateString());
        $current = $this->currentPeriod($household, $asOf);
        $bridgeStart = CarbonImmutable::parse($current->ends_on)->addDay();
        $bridge = $this->calendar->bridgeBounds($bridgeStart, $anchorDay);

        if ($bridge === null) {
            [$nextStart, $nextEnd] = $this->calendar->boundsFor($bridgeStart, $anchorDay);

            return [
                'current' => [
                    'start' => CarbonImmutable::parse($current->starts_on->toDateString()),
                    'end' => CarbonImmutable::parse($current->ends_on->toDateString()),
                ],
                'bridge' => null,
                'next' => ['start' => $nextStart, 'end' => $nextEnd],
            ];
        }

        [$bridgeFrom, $bridgeTo] = $bridge;
        $nextStart = CarbonImmutable::parse($bridgeTo)->addDay();
        [$normalStart, $normalEnd] = $this->calendar->boundsFor($nextStart, $anchorDay);

        return [
            'current' => [
                'start' => CarbonImmutable::parse($current->starts_on->toDateString()),
                'end' => CarbonImmutable::parse($current->ends_on->toDateString()),
            ],
            'bridge' => ['start' => $bridgeFrom, 'end' => $bridgeTo],
            'next' => ['start' => $normalStart, 'end' => $normalEnd],
        ];
    }

    /**
     * Save a new anchor day without rewriting the current (or past) period.
     * Rebuilds empty future periods around a bridge, then normal cycles.
     * Futures with transactions, debt installments, or user plan lines are
     * preserved via temporary rehome so data is not orphaned.
     *
     * @return array{preserved: bool, bridge: bool}
     */
    public function applyAnchorFromNext(Household $household, int $anchorDay, ?CarbonInterface $asOf = null): array
    {
        $anchorDay = max(1, min(31, $anchorDay));
        $asOf = CarbonImmutable::parse(($asOf ?? CarbonImmutable::now($household->timezone))->toDateString());

        return DB::transaction(function () use ($household, $anchorDay, $asOf): array {
            $current = $this->currentPeriod($household, $asOf);
            $preview = $this->previewAnchorChange($household, $anchorDay, $asOf);
            $household->update(['anchor_day' => $anchorDay]);
            $household->refresh();

            $futures = $household->periods()
                ->whereDate('starts_on', '>', $current->ends_on->toDateString())
                ->orderBy('starts_on')
                ->orderBy('id')
                ->get();

            $preservedLineIds = [];
            $preservedTxIds = [];
            $preserved = false;

            foreach ($futures as $future) {
                if ($this->periodHasProtectedContent($future)) {
                    $preserved = true;
                    // Keep debt/user/partial lines only. Pristine template copies die with the
                    // period so the bridge is seeded once — otherwise Jan+Feb shells and a
                    // fresh copyTemplates() stack 2–3× plan amounts into the longer period.
                    $keepLineIds = $this->protectedPlanLineIds($future);
                    $preservedLineIds = array_merge($preservedLineIds, $keepLineIds);
                    $preservedTxIds = array_merge(
                        $preservedTxIds,
                        $future->transactions()->pluck('id')->map(fn ($id) => (int) $id)->all(),
                    );

                    if ($keepLineIds !== []) {
                        PlanLine::query()->whereIn('id', $keepLineIds)->update(['period_id' => $current->id]);
                    }

                    Transaction::query()->where('period_id', $future->id)->update(['period_id' => $current->id]);
                }

                $future->delete();
            }

            $bridgePeriod = null;
            /** @var list<BudgetPeriod> $seededPeriods */
            $seededPeriods = [];

            if ($preview['bridge'] !== null) {
                $bridgePeriod = $this->createFromBounds(
                    $household,
                    $preview['bridge']['start'],
                    $preview['bridge']['end'],
                    true,
                    false,
                );
                $seededPeriods[] = $bridgePeriod;
            }

            $nextSeed = $bridgePeriod ?? $current;
            $seededPeriods[] = $this->periodAfter($nextSeed, false);

            if ($preservedLineIds !== [] || $preservedTxIds !== []) {
                $this->rehomeIdsByDate($household, $preservedLineIds, $preservedTxIds);

                $fallback = $bridgePeriod ?? $seededPeriods[array_key_last($seededPeriods)];

                PlanLine::query()
                    ->whereIn('id', $preservedLineIds)
                    ->where('period_id', $current->id)
                    ->update(['period_id' => $fallback->id]);
            }

            // Collapse copyPlanOntoNext chains that lack expected_on (they all fall
            // back onto the bridge), then fill any missing template categories
            // without overwriting surviving amounts (household templates may be 0).
            foreach ($seededPeriods as $period) {
                $fresh = $period->fresh();
                $this->collapseRedundantPlanShells($fresh);
                $this->fillMissingTemplates($fresh);
            }

            return [
                'preserved' => $preserved,
                'bridge' => $bridgePeriod !== null,
            ];
        });
    }

    private function currentPeriod(Household $household, CarbonImmutable $asOf): BudgetPeriod
    {
        return $this->containing($household, $asOf)
            ?? $household->periods()
                ->whereDate('starts_on', '<=', $asOf->toDateString())
                ->orderByDesc('starts_on')
                ->orderByDesc('id')
                ->first()
            ?? $this->periodFor($household, $asOf);
    }

    private function periodHasProtectedContent(BudgetPeriod $period): bool
    {
        if ($period->transactions()->exists()) {
            return true;
        }

        return $this->protectedPlanLineIds($period) !== [];
    }

    /**
     * Plan lines that must survive future-period rebuild (debts, objects, user edits).
     * Pristine active-template copies are omitted — they are re-seeded via copyTemplates.
     *
     * @return list<int>
     */
    private function protectedPlanLineIds(BudgetPeriod $period): array
    {
        $lineIds = $period->planLines()->pluck('id');

        if ($lineIds->isEmpty()) {
            return [];
        }

        $linked = DebtInstallment::query()
            ->whereIn('plan_line_id', $lineIds)
            ->pluck('plan_line_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $objectLinked = DB::table('property_object_plan_lines')
            ->whereIn('plan_line_id', $lineIds)
            ->pluck('plan_line_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $edited = $period->planLines()
            ->where(function ($query): void {
                // Hand-entered or debt-like (no template). copyPlanOntoNext shells
                // with source_line_id are included so amounts survive, then
                // collapseRedundantPlanShells keeps one per category on the bridge.
                $query->whereNull('template_id')
                    ->orWhere('fulfilled_cents', '>', 0)
                    ->orWhereNotNull('origin_period_id')
                    ->orWhereNotNull('remainder_line_id')
                    ->orWhereNotNull('origin_amount_cents')
                    ->orWhereNotNull('source_line_id');
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_unique([...$linked, ...$objectLinked, ...$edited]));
    }

    /**
     * One unpaid shell per category on a period. Debt / partial / remainder lines stay.
     * Needed after bridge rehome: months of copyPlanOntoNext tips without expected_on
     * all land on the longer period and inflate the plan.
     */
    private function collapseRedundantPlanShells(BudgetPeriod $period): void
    {
        $lineIds = $period->planLines()->pluck('id');

        if ($lineIds->isEmpty()) {
            return;
        }

        $debtIds = DebtInstallment::query()
            ->whereIn('plan_line_id', $lineIds)
            ->pluck('plan_line_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $lines = $period->planLines()->orderByDesc('id')->get();

        foreach ($lines->groupBy(fn (PlanLine $line) => (int) $line->category_id) as $group) {
            $essential = $group->filter(function (PlanLine $line) use ($debtIds): bool {
                return in_array((int) $line->id, $debtIds, true)
                    || (int) $line->fulfilled_cents > 0
                    || $line->remainder_line_id !== null
                    || $line->origin_period_id !== null
                    || $line->origin_amount_cents !== null;
            });

            $shells = $group->reject(
                fn (PlanLine $line) => $essential->contains(fn (PlanLine $keep) => (int) $keep->id === (int) $line->id),
            );

            if ($shells->count() <= 1) {
                continue;
            }

            $keep = $shells->first();

            foreach ($shells as $shell) {
                if ((int) $shell->id === (int) $keep->id) {
                    continue;
                }

                $shell->delete();
            }
        }
    }

    /**
     * Add active templates that are missing on the period without rewriting amounts
     * on lines that already survived rehome/collapse.
     */
    private function fillMissingTemplates(BudgetPeriod $period): void
    {
        $templates = PlanTemplate::query()
            ->where('household_id', $period->household_id)
            ->where('active', true)
            ->get();

        foreach ($templates as $template) {
            $exists = PlanLine::query()
                ->where('period_id', $period->id)
                ->where(function ($query) use ($template): void {
                    $query->where('template_id', $template->id)
                        ->orWhere('category_id', $template->category_id);
                })
                ->exists();

            if ($exists) {
                continue;
            }

            $this->syncTemplateLine($template, $period);
        }
    }

    /**
     * @param  list<int>  $lineIds
     * @param  list<int>  $transactionIds
     */
    private function rehomeIdsByDate(Household $household, array $lineIds, array $transactionIds): void
    {
        foreach (PlanLine::query()->whereIn('id', $lineIds)->get() as $line) {
            if ($line->origin_period_id !== null) {
                continue;
            }

            $date = $line->expected_on
                ? CarbonImmutable::parse($line->expected_on)
                : null;

            if ($date === null) {
                continue;
            }

            $home = $this->periodFor($household, $date);

            if ((int) $home->id !== (int) $line->period_id) {
                $line->update(['period_id' => $home->id]);
            }
        }

        foreach (Transaction::query()->whereIn('id', $transactionIds)->get() as $transaction) {
            $home = $this->periodFor($household, CarbonImmutable::parse($transaction->occurred_on));

            if ((int) $home->id !== (int) $transaction->period_id) {
                $transaction->update(['period_id' => $home->id]);
            }
        }
    }

    private function rehomeByDate(Household $household): void
    {
        $lines = PlanLine::query()
            ->whereIn('period_id', $household->periods()->select('id'))
            ->whereNotNull('expected_on')
            ->get();

        foreach ($lines as $line) {
            if ($line->origin_period_id !== null) {
                continue;
            }

            $home = $this->periodFor($household, CarbonImmutable::parse($line->expected_on));

            if ((int) $home->id !== (int) $line->period_id) {
                $line->update(['period_id' => $home->id]);
            }
        }

        foreach (Transaction::query()->where('household_id', $household->id)->get() as $transaction) {
            $home = $this->periodFor($household, CarbonImmutable::parse($transaction->occurred_on));

            if ((int) $home->id !== (int) $transaction->period_id) {
                $transaction->update(['period_id' => $home->id]);
            }
        }
    }

    public function record(
        Household $household,
        Category $category,
        CashflowType $type,
        int $cents,
        CarbonInterface $date,
        ?string $note,
        ?PlanLine $planLine,
        ?int $userId,
        ?Account $account = null,
    ): Transaction {
        if ($cents <= 0) {
            throw new InvalidArgumentException(__('Сумма должна быть больше нуля.'));
        }

        $period = $this->periodFor($household, $date);

        return DB::transaction(function () use ($household, $category, $type, $cents, $date, $note, $planLine, $userId, $account, $period): Transaction {
            return $this->recordWithin($household, $category, $type, $cents, $date, $note, $planLine, $userId, $account, $period);
        });
    }

    private function recordWithin(
        Household $household,
        Category $category,
        CashflowType $type,
        int $cents,
        CarbonInterface $date,
        ?string $note,
        ?PlanLine $planLine,
        ?int $userId,
        ?Account $account,
        BudgetPeriod $period,
    ): Transaction {
        if ($planLine && ! $this->creditPlanLine($planLine)) {
            $planLine = $this->homeEarlyPlanLine($planLine, $period, $cents);
        }

        if ($planLine && $this->creditPlanLine($planLine)) {
            $debt = DebtInstallment::query()->where('plan_line_id', $planLine->id)->first()?->debt;

            if ($debt !== null) {
                $quote = app(EarlyPayoff::class)->quote($debt, CarbonImmutable::parse($date)->startOfDay());

                if ($quote['total_cents'] <= 0) {
                    throw new InvalidArgumentException(__('Кредит уже закрыт.'));
                }

                if ($cents > $quote['total_cents']) {
                    throw new InvalidArgumentException(__('Сумма больше, чем нужно, чтобы закрыть кредит. Закрытие стоит ').money($quote['total_cents']).'.');
                }
            }
        }

        $transaction = Transaction::create([
            'household_id' => $household->id,
            'period_id' => $period->id,
            'category_id' => $category->id,
            'plan_line_id' => $planLine?->id,
            'account_id' => $account?->id,
            'type' => $type,
            'amount_cents' => $cents,
            'occurred_on' => CarbonImmutable::parse($date)->toDateString(),
            'note' => $note,
            'created_by' => $userId,
        ]);

        $account?->apply($type, $cents);

        if ($planLine !== null) {
            app(DebtBook::class)->settle($planLine, $transaction);
            $this->rebalanceEarlyPlanLine($planLine);
        }

        return $transaction;
    }

    public function revise(
        Transaction $transaction,
        Category $category,
        int $cents,
        CarbonInterface $date,
        ?string $note,
        ?Account $account = null,
    ): Transaction {
        if ($cents <= 0) {
            throw new InvalidArgumentException(__('Сумма должна быть больше нуля.'));
        }

        if ((int) $category->household_id !== (int) $transaction->household_id || $category->type !== $transaction->type) {
            throw new InvalidArgumentException(__('Категория не подходит к этой операции.'));
        }

        return DB::transaction(function () use ($transaction, $category, $cents, $date, $note, $account): Transaction {
            return $this->reviseWithin($transaction, $category, $cents, $date, $note, $account);
        });
    }

    private function reviseWithin(
        Transaction $transaction,
        Category $category,
        int $cents,
        CarbonInterface $date,
        ?string $note,
        ?Account $account,
    ): Transaction {
        $debts = app(DebtBook::class);
        $earlyEffect = null;
        $credit = $debts->debtForPayment($transaction);
        $voluntaryEarly = $credit instanceof Debt && $debts->isVoluntaryEarlyPayment($transaction);

        if ($credit instanceof Debt) {
            $earlyEffect = $debts->storedEarlyEffect($credit, $transaction);
        }

        $debts->reopen($transaction);

        $period = $this->periodFor($transaction->household, $date);
        $previousLineId = $transaction->plan_line_id;
        $planLineId = $previousLineId;

        if ($planLineId) {
            $line = PlanLine::query()->whereKey($planLineId)->first();

            if ($line !== null && (int) $line->category_id === (int) $category->id && ! $this->creditPlanLine($line)) {
                $line = $this->homeEarlyPlanLine($line, $period, $cents, (int) $transaction->id);
            }

            $line?->loadMissing('period');
            $stillFits = $line !== null
                && (int) $line->category_id === (int) $category->id
                && (
                    (int) $line->period_id === (int) $period->id
                    || (
                        ! $this->creditPlanLine($line)
                        && $line->period !== null
                        && $period->starts_on->toDateString() < $line->period->starts_on->toDateString()
                    )
                );
            $planLineId = $stillFits ? $line->id : null;
        }

        if ($planLineId !== null) {
            $credit = DebtInstallment::query()->where('plan_line_id', $planLineId)->first()?->debt;
        }

        $staysOnCredit = $credit instanceof Debt && (
            $planLineId !== null
            || ($voluntaryEarly && (int) $category->id === (int) $credit->category_id)
        );

        if ($staysOnCredit) {
            $quote = app(EarlyPayoff::class)->quote(
                $credit->fresh()->load(['installments.planLine.transactions', 'household']),
                CarbonImmutable::parse($date)->startOfDay(),
                $transaction,
            );

            if ($quote['total_cents'] <= 0) {
                throw new InvalidArgumentException(__('Кредит уже закрыт.'));
            }

            if ($cents > $quote['total_cents']) {
                throw new InvalidArgumentException(__('Сумма больше, чем нужно, чтобы закрыть кредит. Закрытие стоит ').money($quote['total_cents']).'.');
            }
        }

        $transaction->account?->apply($transaction->type, -$transaction->amount_cents);

        $transaction->update([
            'period_id' => $period->id,
            'category_id' => $category->id,
            'plan_line_id' => $planLineId,
            'account_id' => $account?->id,
            'amount_cents' => $cents,
            'occurred_on' => CarbonImmutable::parse($date)->toDateString(),
            'note' => $note,
        ]);

        $account?->apply($transaction->type, $cents);

        $transaction->refresh();

        if ($transaction->plan_line_id !== null) {
            $planLine = PlanLine::query()->find($transaction->plan_line_id);

            if ($planLine !== null) {
                $debts->settle($planLine, $transaction);

                if ($earlyEffect !== null) {
                    $revised = DebtInstallment::query()->where('plan_line_id', $planLine->id)->first()?->debt;

                    if ($revised instanceof Debt) {
                        app(EarlyPayoff::class)->rememberEffect($revised, $earlyEffect);
                        $debts->applyEarlyRemainder(
                            $revised->fresh(['installments.planLine.transactions', 'household']),
                            $transaction,
                            $earlyEffect,
                        );
                    }
                }
            }
        } elseif ($voluntaryEarly && $credit instanceof Debt) {
            $debts->settleEarlyPayment(
                $credit->fresh(['installments.planLine.transactions', 'household']),
                $transaction,
            );

            if ($earlyEffect !== null) {
                app(EarlyPayoff::class)->rememberEffect($credit, $earlyEffect);
                $debts->applyEarlyRemainder(
                    $credit->fresh(['installments.planLine.transactions', 'household']),
                    $transaction,
                    $earlyEffect,
                );
            }
        }

        if ($previousLineId !== null) {
            $this->releaseEarlyPlanLine((int) $previousLineId);
        }

        if ($transaction->plan_line_id !== null) {
            $linked = PlanLine::query()->find($transaction->plan_line_id);

            if ($linked !== null) {
                $this->rebalanceEarlyPlanLine($linked);
            }
        }

        return $transaction->refresh();
    }

    /**
     * A payment dated before the plan month is kept on a paid line in that month.
     * A partial payment leaves the unpaid remainder in the scheduled month.
     * When early payments cover the original amount, the scheduled month keeps
     * no remainder. A later month leaves the line where it is and records the
     * fact without it. Credit installments stay on their schedule month.
     */
    private function homeEarlyPlanLine(PlanLine $planLine, BudgetPeriod $paymentPeriod, int $paymentCents, ?int $ignoreTransactionId = null): ?PlanLine
    {
        $root = $this->earlyRoot($planLine);
        $origin = $this->earlyOriginPeriod($root);

        if ($origin === null) {
            return null;
        }

        if ($paymentPeriod->starts_on->toDateString() < $origin->starts_on->toDateString()) {
            if ($this->earlyFamilyCovers($root, $paymentCents, $ignoreTransactionId)) {
                return $root;
            }

            return $this->splitLineFor($root, $paymentPeriod);
        }

        if ((int) $root->period_id !== (int) $paymentPeriod->id && (int) $origin->id !== (int) $paymentPeriod->id) {
            return null;
        }

        return $root;
    }

    public function releaseEarlyPlanLine(?int $planLineId): void
    {
        if ($planLineId === null) {
            return;
        }

        $line = PlanLine::query()->find($planLineId);

        if ($line === null) {
            return;
        }

        $this->rebalanceEarlyPlanLine($line);
    }

    public function rebalanceEarlyPlanLine(PlanLine $line): void
    {
        $root = $this->earlyRoot($line);
        $root->refresh();
        $origin = $this->earlyOriginPeriod($root);

        if ($origin === null || $this->creditPlanLine($root)) {
            return;
        }

        $splits = $root->splits()->orderBy('id')->get();
        $payments = $this->earlyFamilyPayments($root, $splits);
        $originStart = $origin->starts_on->toDateString();
        $early = $payments->filter(function (Transaction $payment) use ($originStart): bool {
            $payment->loadMissing('period');

            return $payment->period !== null
                && $payment->period->starts_on->toDateString() < $originStart;
        })->values();

        $originAmount = (int) ($root->origin_amount_cents ?? $root->amount_cents);

        if ($early->isEmpty()) {
            $this->restoreEarlyRoot($root, $origin, $originAmount, $splits);

            return;
        }

        $earlyTotal = (int) $early->sum('amount_cents');

        if ($earlyTotal >= $originAmount) {
            $this->settleCoveredEarlyRoot($root, $origin, $originAmount, $early, $splits);

            return;
        }

        $root->update([
            'period_id' => $origin->id,
            'origin_period_id' => null,
            'origin_amount_cents' => $originAmount,
            'remainder_line_id' => null,
            'amount_cents' => $originAmount - $earlyTotal,
        ]);

        $kept = [];

        foreach ($early->groupBy(fn (Transaction $payment) => (int) $payment->period_id) as $periodId => $group) {
            $split = $this->splitLineFor($root->fresh(), BudgetPeriod::query()->findOrFail($periodId));
            $split->update([
                'amount_cents' => (int) $group->sum('amount_cents'),
                'title' => $root->title,
                'category_id' => $root->category_id,
                'account_id' => $root->account_id,
                'expected_on' => $root->expected_on,
                'template_id' => $root->template_id,
            ]);
            Transaction::query()
                ->whereIn('id', $group->pluck('id'))
                ->update(['plan_line_id' => $split->id]);
            $kept[] = (int) $split->id;
        }

        foreach ($splits as $split) {
            if (! in_array((int) $split->id, $kept, true) && ! $split->transactions()->exists()) {
                $split->delete();
            }
        }
    }

    private function restoreEarlyRoot(PlanLine $root, BudgetPeriod $origin, int $originAmount, $splits): void
    {
        if ($root->origin_period_id === null && $root->origin_amount_cents === null && $splits->isEmpty()) {
            return;
        }

        Transaction::query()
            ->whereIn('plan_line_id', $splits->pluck('id'))
            ->update(['plan_line_id' => $root->id]);

        $root->update([
            'period_id' => $origin->id,
            'origin_period_id' => null,
            'origin_amount_cents' => null,
            'remainder_line_id' => null,
            'amount_cents' => $originAmount,
        ]);

        foreach ($splits as $split) {
            $split->delete();
        }
    }

    /**
     * @param  Collection<int, Transaction>  $early
     * @param  Collection<int, PlanLine>  $splits
     */
    private function settleCoveredEarlyRoot(PlanLine $root, BudgetPeriod $origin, int $originAmount, $early, $splits): void
    {
        $periodIds = $early->pluck('period_id')->unique()->values();

        Transaction::query()
            ->whereIn('id', $early->pluck('id'))
            ->update(['plan_line_id' => $root->id]);

        if ($periodIds->count() === 1) {
            $root->update([
                'period_id' => (int) $periodIds->first(),
                'origin_period_id' => $origin->id,
                'origin_amount_cents' => null,
                'remainder_line_id' => null,
                'amount_cents' => $originAmount,
            ]);

            foreach ($splits as $split) {
                $split->delete();
            }

            return;
        }

        $homePeriodId = (int) $early->sortBy('occurred_on')->last()->period_id;
        $otherTotal = 0;
        $kept = [];

        foreach ($early->groupBy(fn (Transaction $payment) => (int) $payment->period_id) as $periodId => $group) {
            if ((int) $periodId === $homePeriodId) {
                continue;
            }

            $amount = (int) $group->sum('amount_cents');
            $otherTotal += $amount;
            $split = $this->splitLineFor($root->fresh(), BudgetPeriod::query()->findOrFail($periodId));
            $split->update([
                'amount_cents' => $amount,
                'origin_period_id' => $origin->id,
                'title' => $root->title,
                'category_id' => $root->category_id,
                'account_id' => $root->account_id,
                'expected_on' => $root->expected_on,
                'template_id' => $root->template_id,
            ]);
            Transaction::query()
                ->whereIn('id', $group->pluck('id'))
                ->update([
                    'plan_line_id' => $split->id,
                    'category_id' => $root->category_id,
                ]);
            $kept[] = (int) $split->id;
        }

        $root->update([
            'period_id' => $homePeriodId,
            'origin_period_id' => $origin->id,
            'origin_amount_cents' => $originAmount,
            'remainder_line_id' => null,
            'amount_cents' => max(0, $originAmount - $otherTotal),
        ]);

        foreach ($splits as $split) {
            if (! in_array((int) $split->id, $kept, true)) {
                $split->delete();
            }
        }
    }

    private function earlyRoot(PlanLine $line): PlanLine
    {
        if ($line->remainder_line_id !== null) {
            $root = PlanLine::query()->find($line->remainder_line_id);

            if ($root !== null) {
                return $root;
            }
        }

        return $line;
    }

    private function earlyOriginPeriod(PlanLine $root): ?BudgetPeriod
    {
        $root->loadMissing(['period', 'originPeriod']);

        if ($root->origin_period_id !== null && $root->originPeriod !== null) {
            return $root->originPeriod;
        }

        return $root->period;
    }

    private function splitLineFor(PlanLine $root, BudgetPeriod $paymentPeriod): PlanLine
    {
        $existing = PlanLine::query()
            ->where('remainder_line_id', $root->id)
            ->where('period_id', $paymentPeriod->id)
            ->orderBy('id')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return PlanLine::query()->create([
            'period_id' => $paymentPeriod->id,
            'origin_period_id' => $this->earlyOriginPeriod($root)?->id,
            'remainder_line_id' => $root->id,
            'category_id' => $root->category_id,
            'account_id' => $root->account_id,
            'template_id' => $root->template_id,
            'title' => $root->title,
            'amount_cents' => 0,
            'expected_on' => $root->expected_on,
        ]);
    }

    private function earlyFamilyCovers(PlanLine $root, int $paymentCents, ?int $ignoreTransactionId = null): bool
    {
        $ids = $root->splits()->pluck('id')->push($root->id);
        $paid = (int) Transaction::query()
            ->whereIn('plan_line_id', $ids)
            ->when($ignoreTransactionId !== null, fn ($query) => $query->whereKeyNot($ignoreTransactionId))
            ->sum('amount_cents');
        $originAmount = (int) ($root->origin_amount_cents ?? $root->amount_cents);

        return $paid + $paymentCents >= $originAmount;
    }

    /**
     * @param  Collection<int, PlanLine>  $splits
     * @return Collection<int, Transaction>
     */
    private function earlyFamilyPayments(PlanLine $root, $splits)
    {
        return Transaction::query()
            ->with('period')
            ->whereIn('plan_line_id', $splits->pluck('id')->push($root->id))
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->get();
    }

    public function moveFactToPlan(Transaction $transaction, CarbonImmutable $monthStart): PlanLine
    {
        if ($transaction->receipt_path) {
            throw new InvalidArgumentException(__('У операции есть чек. Это факт, его нельзя перенести в план.'));
        }

        $transaction->loadMissing('category', 'account', 'household');
        $category = $transaction->category;

        if ($category === null) {
            throw new InvalidArgumentException(__('У операции нет категории.'));
        }

        $period = $this->periodFor($transaction->household, $monthStart);
        $title = trim((string) $transaction->note);
        $title = $title !== '' ? $title : $category->name;
        $cents = (int) $transaction->amount_cents;
        $account = $transaction->account;

        $lineId = $transaction->plan_line_id;
        $transaction->account?->apply($transaction->type, -$cents);
        $transaction->delete();
        $this->releaseEarlyPlanLine($lineId);

        return $this->addPlanLine($period, $category, $title, $cents, null, null, $account);
    }

    public function addPlanLine(BudgetPeriod $period, Category $category, string $title, int $cents, ?CarbonInterface $expectedOn = null, ?PlanTemplate $template = null, ?Account $account = null, ?PlanFulfillment $fulfillment = null): PlanLine
    {
        if ($cents < 0) {
            throw new InvalidArgumentException(__('Сумма плана не может быть отрицательной.'));
        }

        return PlanLine::create([
            'period_id' => $period->id,
            'category_id' => $category->id,
            'account_id' => $account?->id,
            'template_id' => $template?->id,
            'title' => $title,
            'amount_cents' => $cents,
            'fulfillment' => $fulfillment ?? $template?->fulfillment ?? PlanFulfillment::Expense,
            'expected_on' => $expectedOn?->toDateString() ?? $this->calendar->expectedOn(
                $period->starts_on,
                $period->ends_on,
                $template?->expected_day,
            )?->toDateString(),
        ]);
    }

    /**
     * Plan line for recording a fact: reuse the category's line, or a parent-row
     * titled like this child (legacy «Питание / Продукты домой»), instead of a 0 € shell.
     */
    public function resolvePlanLine(BudgetPeriod $period, Category $category, ?Account $account = null): PlanLine
    {
        $this->absorbParentTitleLine($period, $category);

        $lines = PlanLine::query()
            ->where('period_id', $period->id)
            ->where('category_id', $category->id)
            ->orderByDesc('amount_cents')
            ->orderBy('id')
            ->get();

        $preferred = $lines->first();

        if ($preferred) {
            $this->dropEmptySiblingShells($period, $category, $preferred);

            return $preferred->refresh();
        }

        return $this->addPlanLine($period, $category, $category->name, 0, null, null, $account);
    }

    private function absorbParentTitleLine(BudgetPeriod $period, Category $category): void
    {
        if ($category->parent_id === null) {
            return;
        }

        $misplaced = PlanLine::query()
            ->where('period_id', $period->id)
            ->where('category_id', $category->parent_id)
            ->where('title', $category->name)
            ->orderByDesc('amount_cents')
            ->orderBy('id')
            ->get();

        if ($misplaced->isEmpty()) {
            return;
        }

        $keeper = PlanLine::query()
            ->where('period_id', $period->id)
            ->where('category_id', $category->id)
            ->orderByDesc('amount_cents')
            ->orderBy('id')
            ->first();

        foreach ($misplaced as $line) {
            if ($keeper === null) {
                $line->update(['category_id' => $category->id]);
                Transaction::query()
                    ->where('plan_line_id', $line->id)
                    ->update(['category_id' => $category->id]);
                $keeper = $line;

                continue;
            }

            $preferIncoming = (int) $line->amount_cents > (int) $keeper->amount_cents
                || ((int) $line->amount_cents === (int) $keeper->amount_cents
                    && (int) $line->id < (int) $keeper->id);

            if ($preferIncoming) {
                Transaction::query()
                    ->where('plan_line_id', $keeper->id)
                    ->update([
                        'plan_line_id' => $line->id,
                        'category_id' => $category->id,
                    ]);
                $line->update([
                    'category_id' => $category->id,
                    'account_id' => $line->account_id ?? $keeper->account_id,
                    'source_line_id' => $line->source_line_id ?? $keeper->source_line_id,
                    'template_id' => $line->template_id ?? $keeper->template_id,
                ]);
                Transaction::query()
                    ->where('plan_line_id', $line->id)
                    ->update(['category_id' => $category->id]);

                if (! $this->planLineHasEntries($keeper)) {
                    $keeper->delete();
                }

                $keeper = $line;

                continue;
            }

            Transaction::query()
                ->where('plan_line_id', $line->id)
                ->update([
                    'plan_line_id' => $keeper->id,
                    'category_id' => $category->id,
                ]);

            if ((int) $keeper->amount_cents === 0 && (int) $line->amount_cents > 0) {
                $keeper->update([
                    'amount_cents' => $line->amount_cents,
                    'expected_on' => $line->expected_on,
                    'account_id' => $keeper->account_id ?? $line->account_id,
                    'source_line_id' => $keeper->source_line_id ?? $line->source_line_id,
                    'template_id' => $keeper->template_id ?? $line->template_id,
                ]);
            }

            if (! $this->planLineHasEntries($line)) {
                $line->delete();
            }
        }
    }

    private function dropEmptySiblingShells(BudgetPeriod $period, Category $category, PlanLine $kept): void
    {
        PlanLine::query()
            ->where('period_id', $period->id)
            ->where('category_id', $category->id)
            ->whereKeyNot($kept->id)
            ->where('amount_cents', 0)
            ->whereNull('template_id')
            ->orderBy('id')
            ->get()
            ->each(function (PlanLine $shell) use ($kept): void {
                if ($this->planLineHasEntries($shell)) {
                    Transaction::query()
                        ->where('plan_line_id', $shell->id)
                        ->update([
                            'plan_line_id' => $kept->id,
                            'category_id' => $kept->category_id,
                        ]);
                }

                if (! $this->planLineHasEntries($shell)) {
                    $shell->delete();
                }
            });
    }

    private function planLineHasEntries(PlanLine $line): bool
    {
        if (Transaction::query()->where('plan_line_id', $line->id)->exists()) {
            return true;
        }

        return DebtInstallment::query()->where('plan_line_id', $line->id)->exists();
    }

    private function fillGap(Household $household, CarbonImmutable $day): BudgetPeriod
    {
        $previous = $household->periods()
            ->whereDate('ends_on', '<', $day->toDateString())
            ->orderByDesc('ends_on')
            ->first();
        $next = $household->periods()
            ->whereDate('starts_on', '>', $day->toDateString())
            ->orderBy('starts_on')
            ->first();

        $start = $previous
            ? CarbonImmutable::parse($previous->ends_on)->addDay()
            : $this->calendar->boundsFor($day, $household->anchor_day)[0];
        $naturalEnd = $this->calendar->boundsFor($start, $household->anchor_day)[1];
        $end = $naturalEnd;
        $custom = false;

        if ($next && $next->starts_on->toDateString() <= $naturalEnd->toDateString()) {
            $end = CarbonImmutable::parse($next->starts_on)->subDay();
            $custom = true;
        }

        $period = $this->createFromBounds($household, $start, $end, $custom);

        if ($period->ends_on->toDateString() < $day->toDateString()) {
            return $this->periodFor($household, $day);
        }

        return $period;
    }

    private function dateInPeriod(?CarbonImmutable $date, BudgetPeriod $period): ?CarbonImmutable
    {
        if ($date === null) {
            return null;
        }

        $start = CarbonImmutable::parse($period->starts_on)->startOfDay();
        $end = CarbonImmutable::parse($period->ends_on)->startOfDay();

        if ($date->lt($start)) {
            return $start;
        }

        if ($date->gt($end)) {
            return $end;
        }

        return $date;
    }

    private function containing(Household $household, CarbonInterface $day): ?BudgetPeriod
    {
        return $household->periods()
            ->whereDate('starts_on', '<=', $day->toDateString())
            ->whereDate('ends_on', '>=', $day->toDateString())
            ->first();
    }

    private function createFromBounds(
        Household $household,
        CarbonInterface $start,
        CarbonInterface $end,
        bool $custom = false,
        bool $seedTemplates = true,
    ): BudgetPeriod {
        $period = BudgetPeriod::create([
            'household_id' => $household->id,
            'starts_on' => $start->toDateString(),
            'ends_on' => $end->toDateString(),
            'opening_balance_cents' => 0,
            'opening_manual' => false,
            'custom_bounds' => $custom,
            'status' => 'open',
        ]);

        if ($seedTemplates) {
            $this->copyTemplates($period);
        }

        return $period;
    }

    public function placeTemplate(PlanTemplate $template, BudgetPeriod $from): void
    {
        $template->loadMissing('category');
        $periods = BudgetPeriod::query()
            ->where('household_id', $from->household_id)
            ->whereDate('starts_on', '>=', $from->starts_on->toDateString())
            ->orderBy('starts_on')
            ->get();

        foreach ($periods as $period) {
            $this->syncTemplateLine($template, $period);
        }
    }

    public function retireTemplate(PlanTemplate $template, BudgetPeriod $from): void
    {
        $template->update(['active' => false]);

        $futureIds = BudgetPeriod::query()
            ->where('household_id', $from->household_id)
            ->whereDate('starts_on', '>', $from->ends_on->toDateString())
            ->pluck('id');

        $future = PlanLine::query()
            ->where('template_id', $template->id)
            ->whereIn('period_id', $futureIds);

        if ($template->fulfillment === PlanFulfillment::SavingsTransfer) {
            $future->where('fulfilled_cents', 0);
        }

        $future->delete();
    }

    private function syncTemplateLine(PlanTemplate $template, BudgetPeriod $period): void
    {
        $template->loadMissing('category');
        $expected = $this->calendar->expectedOn(
            $period->starts_on,
            $period->ends_on,
            $template->expected_day,
        )?->toDateString();
        $paidEarly = PlanLine::query()
            ->where('template_id', $template->id)
            ->where('origin_period_id', $period->id)
            ->exists();

        if ($paidEarly) {
            return;
        }

        $existing = PlanLine::query()
            ->where('period_id', $period->id)
            ->where('template_id', $template->id)
            ->orderBy('id')
            ->first();

        if ($existing) {
            if ($existing->remainder_line_id !== null || $existing->origin_amount_cents !== null) {
                return;
            }

            $existing->update([
                'category_id' => $template->category_id,
                'title' => $template->title,
                'amount_cents' => $template->amount_cents,
                'expected_on' => $expected,
                'fulfillment' => $template->fulfillment ?? PlanFulfillment::Expense,
            ]);

            return;
        }

        $savings = $template->fulfillment === PlanFulfillment::SavingsTransfer;
        $categoryAlreadyPlanned = PlanLine::query()
            ->where('period_id', $period->id)
            ->where('category_id', $template->category_id)
            ->exists();

        if (! $savings && $categoryAlreadyPlanned) {
            return;
        }

        $this->addPlanLine(
            $period,
            $template->category,
            $template->title,
            $template->amount_cents,
            template: $template,
        );
    }

    private function copyTemplates(BudgetPeriod $period): void
    {
        $templates = PlanTemplate::query()
            ->where('household_id', $period->household_id)
            ->where('active', true)
            ->get();

        foreach ($templates as $template) {
            $this->syncTemplateLine($template, $period);
        }
    }

    private function assertCanOccupy(BudgetPeriod $period, CarbonInterface $start, CarbonInterface $end): void
    {
        if ($end->toDateString() < $start->toDateString()) {
            throw new InvalidArgumentException(__('Конец периода должен быть не раньше начала.'));
        }

        if ($this->calendar->inclusiveDays($start, $end) > 366) {
            throw new InvalidArgumentException(__('Период не может быть длиннее года.'));
        }

        $overlap = BudgetPeriod::query()
            ->where('household_id', $period->household_id)
            ->whereKeyNot($period->id)
            ->whereDate('starts_on', '<=', $end->toDateString())
            ->whereDate('ends_on', '>=', $start->toDateString())
            ->exists();

        if ($overlap) {
            throw new InvalidArgumentException(__('Эти даты пересекаются с другим периодом.'));
        }

        $outside = $period->transactions()
            ->where(function ($query) use ($start, $end) {
                $query->whereDate('occurred_on', '<', $start->toDateString())
                    ->orWhereDate('occurred_on', '>', $end->toDateString());
            })
            ->exists();

        if ($outside) {
            throw new InvalidArgumentException(__('В периоде есть операции за пределами новых дат.'));
        }
    }

    private function creditPlanLine(PlanLine $planLine): bool
    {
        return DebtInstallment::query()->where('plan_line_id', $planLine->id)->exists();
    }
}
