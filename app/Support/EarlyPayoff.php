<?php

namespace App\Support;

use App\Models\Debt;
use App\Models\DebtInstallment;
use Carbon\CarbonImmutable;

/**
 * Quote for paying a credit off today. This only displays an amount.
 * Recording a payment still uses the existing fact flow and does not rewrite the schedule from this quote.
 *
 * Schedule credits store a monthly interest figure, rate/12, and the contract day basis is not stored.
 * The existing one-payment day formula in DebtBook is actual days over 360:
 * round(principal × annual thousandths × days / 36_000_000).
 * The minimum schedule uses 365. This quote uses 360 and is marked approximate.
 */
final class EarlyPayoff
{
    public const SCHEDULE_DAY_BASIS = 360;

    /**
     * @return array{
     *     as_of: string,
     *     from: string,
     *     days: int,
     *     day_basis: int|null,
     *     rate_label: string,
     *     principal_cents: int,
     *     interest_cents: int,
     *     fee_cents: int,
     *     total_cents: int,
     *     approximate: bool,
     *     daily: bool
     * }
     */
    public function quote(Debt $debt, ?CarbonImmutable $asOf = null): array
    {
        $debt->loadMissing(['installments.planLine.transactions', 'household']);
        $asOf = $this->asOf($debt, $asOf);
        $from = $this->from($debt, $asOf);
        $days = $from->lessThan($asOf) ? (int) $from->diff($asOf)->days : 0;
        $fee = $this->unpaidFee($debt);

        if ($debt->usesDailyInterest()) {
            $position = app(DailyInterest::class)->position($debt, $asOf);

            return [
                'as_of' => $asOf->toDateString(),
                'from' => $from->toDateString(),
                'days' => $days,
                'day_basis' => null,
                'rate_label' => $debt->rateLabel(),
                'principal_cents' => $position['principal'],
                'interest_cents' => $position['accrued'],
                'fee_cents' => $fee,
                'total_cents' => $position['principal'] + $position['accrued'] + $fee,
                'approximate' => false,
                'daily' => true,
            ];
        }

        $principal = $debt->remainingCents();
        $interest = $this->scheduleInterest($principal, (int) $debt->annual_rate_bps, $days);

        return [
            'as_of' => $asOf->toDateString(),
            'from' => $from->toDateString(),
            'days' => $days,
            'day_basis' => self::SCHEDULE_DAY_BASIS,
            'rate_label' => $debt->rateLabel(),
            'principal_cents' => $principal,
            'interest_cents' => $interest,
            'fee_cents' => $fee,
            'total_cents' => $principal + $interest + $fee,
            'approximate' => true,
            'daily' => false,
        ];
    }

    public function scheduleInterest(int $principalCents, int $annualMilli, int $days): int
    {
        if ($principalCents <= 0 || $annualMilli <= 0 || $days <= 0) {
            return 0;
        }

        return (int) round($principalCents * $annualMilli * $days / (self::SCHEDULE_DAY_BASIS * 100_000));
    }

    /**
     * Preview only. Principal after the payment follows the existing settlement:
     * a schedule installment reduces principal only after the planned payment is covered,
     * and an amount above that payment is extra principal. A daily payment pays accrued interest first.
     *
     * @return array{principal_cents: int, months_shorter: int}|null
     */
    public function preview(Debt $debt, int $paymentCents, ?CarbonImmutable $asOf = null): ?array
    {
        if ($paymentCents <= 0) {
            return null;
        }

        $debt->loadMissing(['installments.planLine.transactions', 'household']);
        $quote = $this->quote($debt, $asOf);
        $openBefore = $this->openCount($debt);

        if ($debt->usesDailyInterest()) {
            $split = app(DailyInterest::class)->applyPayment(
                $quote['principal_cents'],
                $quote['interest_cents'],
                max(0, $paymentCents - $quote['fee_cents']),
            );

            return [
                'principal_cents' => $split['principal'],
                'months_shorter' => $this->monthsShorter($debt, $quote['principal_cents'] - $split['principal'], $openBefore),
            ];
        }

        $next = $this->next($debt);

        if ($next === null) {
            return [
                'principal_cents' => 0,
                'months_shorter' => 0,
            ];
        }

        $paid = $next->paidCents() + $paymentCents;
        $planned = (int) $next->total_cents;
        $principal = $quote['principal_cents'];

        if ($paid >= $planned) {
            $principal = max(0, $principal - (int) $next->principal_cents);
            $extra = $paid - $planned;
            $principal = max(0, $principal - $extra);
        }

        return [
            'principal_cents' => $principal,
            'months_shorter' => $this->monthsShorter($debt, $quote['principal_cents'] - $principal, $openBefore),
        ];
    }

    private function monthsShorter(Debt $debt, int $principalDrop, int $openBefore): int
    {
        if ($principalDrop <= 0) {
            return 0;
        }

        $remaining = max(0, $debt->remainingCents() - $principalDrop);
        $openAfter = 0;

        foreach ($debt->installments as $row) {
            if ($row->isPaid() || (int) $row->total_cents <= 0) {
                continue;
            }

            if ($remaining <= 0) {
                break;
            }

            $openAfter++;
            $remaining -= (int) $row->principal_cents;
        }

        return max(0, $openBefore - $openAfter);
    }

    private function openCount(Debt $debt): int
    {
        return $debt->installments
            ->filter(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0)
            ->count();
    }

    private function unpaidFee(Debt $debt): int
    {
        $next = $this->next($debt);

        if ($next === null) {
            return 0;
        }

        $charges = (int) $next->fee_cents + (int) $next->other_cents;

        return max(0, $charges - $next->paidCents());
    }

    private function next(Debt $debt): ?DebtInstallment
    {
        return $debt->installments->first(
            fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0,
        );
    }

    private function from(Debt $debt, CarbonImmutable $asOf): CarbonImmutable
    {
        if ($debt->usesDailyInterest() && $debt->interest_through !== null) {
            return CarbonImmutable::parse($debt->interest_through->toDateString())->startOfDay();
        }

        $lastPaid = $debt->installments
            ->filter(fn (DebtInstallment $row): bool => $row->paid_transaction_id !== null)
            ->sortByDesc('sequence')
            ->first();

        $paidOn = $lastPaid?->paidTransaction?->occurred_on ?? $lastPaid?->paidTransaction()->value('occurred_on');

        if ($paidOn !== null) {
            return CarbonImmutable::parse($paidOn)->startOfDay();
        }

        if ($debt->opened_on !== null) {
            return CarbonImmutable::parse($debt->opened_on)->startOfDay();
        }

        $first = $debt->installments->first();

        if ($first?->due_on !== null) {
            return CarbonImmutable::parse($first->due_on)->startOfDay()->subMonthNoOverflow();
        }

        return $asOf;
    }

    private function asOf(Debt $debt, ?CarbonImmutable $asOf): CarbonImmutable
    {
        if ($asOf !== null) {
            return CarbonImmutable::parse($asOf->toDateString())->startOfDay();
        }

        $tz = $debt->household?->timezone ?: 'Europe/Riga';

        return CarbonImmutable::parse(CarbonImmutable::now($tz)->toDateString())->startOfDay();
    }
}
