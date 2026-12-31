<?php

namespace App\Services\Budget;

use App\Models\PlanLine;
use App\Models\Transaction;
use Illuminate\Support\Collection;

/**
 * Places a credits-section payment under the credit that was paid.
 * A payment linked to another month's installment is not claimed by this month's
 * installment row, so the plan lists it beside that same credit.
 */
final class PlanCreditDeals
{
    /**
     * @param  Collection<int, Transaction>  $orphans
     * @return Collection<int, Transaction>
     */
    public static function forLine(Collection $orphans, PlanLine $line): Collection
    {
        $debtId = self::debtId($line);

        if ($debtId === null) {
            return collect();
        }

        return $orphans
            ->filter(fn (Transaction $transaction): bool => self::debtId($transaction->planLine) === $debtId)
            ->values();
    }

    /**
     * Payments whose credit has no row in the viewed month.
     *
     * @param  Collection<int, Transaction>  $orphans
     * @param  Collection<int, PlanLine>  $lines
     * @return Collection<int, Transaction>
     */
    public static function unmatched(Collection $orphans, Collection $lines): Collection
    {
        $debtIds = $lines
            ->map(fn (PlanLine $line): ?int => self::debtId($line))
            ->filter()
            ->unique()
            ->all();

        return $orphans
            ->reject(function (Transaction $transaction) use ($debtIds): bool {
                $debtId = self::debtId($transaction->planLine);

                return $debtId !== null && in_array($debtId, $debtIds, true);
            })
            ->values();
    }

    private static function debtId(?PlanLine $line): ?int
    {
        $debtId = $line?->installment?->debt_id;

        return $debtId === null ? null : (int) $debtId;
    }
}
