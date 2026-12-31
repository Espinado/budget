<?php

namespace App\Services\Budget;

use App\Enums\CashflowType;
use App\Enums\PlanFulfillment;
use App\Models\BudgetPeriod;
use App\Models\Category;
use App\Models\PlanLine;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class PeriodSummary
{
    public function figures(BudgetPeriod $period): PeriodFigures
    {
        return new PeriodFigures(
            opening: $this->openingCents($period),
            plannedIncome: $this->planned($period, CashflowType::Income),
            actualIncome: $this->actual($period, CashflowType::Income),
            plannedExpense: $this->planned($period, CashflowType::Expense),
            actualExpense: $this->actual($period, CashflowType::Expense),
        );
    }

    /**
     * @return Collection<int, CategorySnapshot>
     */
    public function groups(BudgetPeriod $period): Collection
    {
        $categories = Category::query()
            ->where('household_id', $period->household_id)
            ->whereNull('archived_at')
            ->with('parent')
            ->orderBy('sort')
            ->orderBy('name')
            ->get();

        $lines = $period->planLines()
            ->with(['account', 'installment.debt.installments.planLine.transactions'])
            ->where('fulfillment', '!=', PlanFulfillment::SavingsTransfer->value)
            ->orderBy('expected_on')
            ->orderBy('id')
            ->get();
        $transactions = $this->planTransactions($period, $lines);
        $linesByCategory = $lines->groupBy('category_id');
        $transactionsByCategory = $transactions->groupBy('category_id');

        return $categories->map(function (Category $category) use ($linesByCategory, $transactionsByCategory, $period) {
            $categoryLines = $linesByCategory->get($category->id, collect());
            $categoryTransactions = $transactionsByCategory->get($category->id, collect());
            $periodActual = (int) $categoryTransactions
                ->filter(fn ($transaction): bool => (int) $transaction->period_id === (int) $period->id)
                ->sum('amount_cents');

            return new CategorySnapshot(
                category: $category,
                planned: (int) $categoryLines->sum('amount_cents'),
                actual: $periodActual,
                lines: $categoryLines,
                transactions: $categoryTransactions,
            );
        })->values();
    }

    /**
     * A mortgage plan line under a property stays in that property total.
     * It is not added into the «Кредит» header. Lines already inside «Кредит» stay in that category's own sum.
     */
    public function propertyMortgagePlanOutsideCredit(BudgetPeriod $period): int
    {
        return 0;
    }

    public function unbookedNet(BudgetPeriod $period): int
    {
        return $this->unbooked($period, CashflowType::Income)
            - $this->unbooked($period, CashflowType::Expense);
    }

    /**
     * What an earlier month still does to a later forecast.
     * Until that month ends, its remaining plan is treated as spent and received.
     * A posted payment counts even when its date is still ahead: the money has already moved.
     * Overspend on one line does not reduce what another line still has to pay.
     * On the first day the month is over, so this is no longer applied: real money
     * left unspent is already in the wallets and becomes the next month's start.
     */
    public function carryNet(BudgetPeriod $period): int
    {
        return $this->unbookedNet($period) - $this->savingsOutstanding($period);
    }

    public function savingsOutstanding(BudgetPeriod $period): int
    {
        return (int) $period->planLines()
            ->where('fulfillment', PlanFulfillment::SavingsTransfer->value)
            ->get(['amount_cents', 'fulfilled_cents'])
            ->sum(fn (PlanLine $line): int => $line->outstandingCents());
    }

    public function openingCents(BudgetPeriod $period): int
    {
        $origin = $period;
        $guard = 0;

        while (! $origin->opening_manual && $guard < 240) {
            $previous = BudgetPeriod::query()
                ->where('household_id', $origin->household_id)
                ->whereDate('ends_on', CarbonImmutable::parse($origin->starts_on)->subDay()->toDateString())
                ->first();

            if ($previous === null) {
                break;
            }

            $origin = $previous;
            $guard++;
        }

        $balance = (int) $origin->opening_balance_cents;

        if ($origin->is($period)) {
            return $balance;
        }

        $chain = BudgetPeriod::query()
            ->where('household_id', $period->household_id)
            ->whereDate('starts_on', '>=', $origin->starts_on->toDateString())
            ->whereDate('starts_on', '<=', $period->starts_on->toDateString())
            ->orderBy('starts_on')
            ->get();

        foreach ($chain as $item) {
            if ($item->is($period)) {
                return $balance;
            }

            $balance += $this->actual($item, CashflowType::Income);
            $balance -= $this->actual($item, CashflowType::Expense);
        }

        return $balance;
    }

    private function planned(BudgetPeriod $period, CashflowType $type): int
    {
        return (int) $period->planLines()
            ->where('fulfillment', '!=', PlanFulfillment::SavingsTransfer->value)
            ->whereHas('category', fn ($query) => $query->where('type', $type))
            ->sum('amount_cents');
    }

    private function actual(BudgetPeriod $period, CashflowType $type): int
    {
        return (int) $period->transactions()->where('type', $type)->sum('amount_cents');
    }

    private function unbooked(BudgetPeriod $period, CashflowType $type): int
    {
        $lines = $period->planLines()
            ->with(['installment.debt', 'installment.planLine.transactions'])
            ->where('fulfillment', '!=', PlanFulfillment::SavingsTransfer->value)
            ->whereHas('category', fn ($query) => $query->where('type', $type))
            ->get();

        $transactions = $this->planTransactions($period, $lines)
            ->where('type', $type)
            ->values();

        $linesByCategory = $lines->groupBy('category_id');
        $transactionsByCategory = $transactions->groupBy('category_id');
        $outstanding = 0;

        foreach ($linesByCategory->keys()->merge($transactionsByCategory->keys())->unique() as $categoryId) {
            $outstanding += LineRemainder::split(
                $linesByCategory->get($categoryId, collect()),
                $transactionsByCategory->get($categoryId, collect()),
            )['outstanding'];
        }

        return $outstanding;
    }

    /**
     * Payments linked to this month's plan lines stay on those lines even when
     * the payment itself was recorded in another month.
     *
     * @param  Collection<int, PlanLine>  $lines
     * @return Collection<int, Transaction>
     */
    private function planTransactions(BudgetPeriod $period, Collection $lines): Collection
    {
        $transactions = $period->transactions()->with(['account', 'planLine.installment'])->orderBy('occurred_on')->orderBy('id')->get();
        $lineIds = $lines->modelKeys();

        if ($lineIds === []) {
            return $transactions;
        }

        $linked = Transaction::query()
            ->where('household_id', $period->household_id)
            ->whereIn('plan_line_id', $lineIds)
            ->where('period_id', '!=', $period->id)
            ->with(['account', 'planLine.installment'])
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->get();

        return $transactions->concat($linked)->unique('id')->values();
    }
}
