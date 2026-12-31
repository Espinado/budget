<?php

namespace App\Services\Budget;

use App\Models\Debt;
use App\Models\PlanLine;
use App\Models\Transaction;
use Illuminate\Support\Collection;

/**
 * Places a credits-section payment under the credit that was paid.
 * A voluntary payment counts in that credit row's fact for the month it was recorded.
 * It does not cover the next installment.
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
            ->filter(function (Transaction $transaction) use ($debtId, $line): bool {
                if (self::paymentDebtId($transaction) !== $debtId) {
                    return false;
                }

                if (! self::isVoluntaryEarly($transaction)) {
                    return true;
                }

                return (int) $transaction->period_id === (int) $line->period_id;
            })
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
                $debtId = self::paymentDebtId($transaction);

                return $debtId !== null && in_array($debtId, $debtIds, true);
            })
            ->values();
    }

    public static function isVoluntaryEarly(Transaction $transaction): bool
    {
        return app(DebtBook::class)->isVoluntaryEarlyPayment($transaction);
    }

    /**
     * Plan-row fact for a credit: installment payments plus voluntary payments
     * recorded for that credit in the same month. The voluntary amount does not
     * cover the installment itself.
     *
     * @param  Collection<int, Transaction>  $transactions
     */
    public static function rowFactCents(PlanLine $line, Collection $transactions): int
    {
        $recorded = $line->installment !== null
            ? $line->recordedCents()
            : (int) $transactions
                ->filter(fn (Transaction $transaction): bool => (int) $transaction->plan_line_id === (int) $line->id)
                ->sum('amount_cents');

        return $recorded + self::voluntaryCents($line, $transactions);
    }

    /**
     * @param  Collection<int, Transaction>  $transactions
     */
    public static function voluntaryCents(PlanLine $line, Collection $transactions): int
    {
        $debtId = self::debtId($line);

        if ($debtId === null) {
            return 0;
        }

        return (int) $transactions
            ->filter(function (Transaction $transaction) use ($line): bool {
                if (! self::belongsToLine($transaction, $line)) {
                    return false;
                }

                if ((int) $transaction->plan_line_id === (int) $line->id) {
                    return false;
                }

                return (int) ($line->installment?->paid_transaction_id ?? 0) !== (int) $transaction->id;
            })
            ->sum('amount_cents');
    }

    public static function belongsToLine(Transaction $transaction, PlanLine $line): bool
    {
        $debtId = self::debtId($line);

        return $debtId !== null
            && self::isVoluntaryEarly($transaction)
            && self::paymentDebtId($transaction) === $debtId
            && (int) $transaction->period_id === (int) $line->period_id;
    }

    public static function creditTitle(Transaction $transaction): ?string
    {
        $title = $transaction->planLine?->title;

        if (is_string($title) && $title !== '') {
            return $title;
        }

        $debtId = self::paymentDebtId($transaction);

        if ($debtId === null) {
            return null;
        }

        $name = Debt::query()->whereKey($debtId)->value('counterparty');

        return is_string($name) && $name !== '' ? $name : null;
    }

    private static function debtId(?PlanLine $line): ?int
    {
        $debtId = $line?->installment?->debt_id;

        return $debtId === null ? null : (int) $debtId;
    }

    private static function paymentDebtId(Transaction $transaction): ?int
    {
        $fromLine = self::debtId($transaction->planLine);

        if ($fromLine !== null) {
            return $fromLine;
        }

        $debt = app(DebtBook::class)->debtForPayment($transaction);

        return $debt === null ? null : (int) $debt->id;
    }
}
