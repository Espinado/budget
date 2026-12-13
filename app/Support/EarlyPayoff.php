<?php

namespace App\Support;

use App\Models\Debt;
use App\Models\DebtInstallment;
use App\Models\Transaction;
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
     *     schedule_left_cents: int,
     *     total_cents: int,
     *     capped: bool,
     *     approximate: bool,
     *     daily: bool
     * }
     */
    public function quote(Debt $debt, ?CarbonImmutable $asOf = null, ?Transaction $ignore = null): array
    {
        $debt->loadMissing(['installments.planLine.transactions', 'household']);
        $asOf = $this->asOf($debt, $asOf);
        $from = $this->from($debt, $asOf);
        $days = $from->lessThan($asOf) ? (int) $from->diff($asOf)->days : 0;
        $fee = $this->unpaidFee($debt, $asOf, $ignore);
        $scheduleLeft = $this->scheduleLeft($debt, $ignore);

        if ($debt->usesDailyInterest()) {
            $position = app(DailyInterest::class)->position($debt, $asOf);
            $raw = $position['principal'] + $position['accrued'] + $fee;

            return [
                'as_of' => $asOf->toDateString(),
                'from' => $from->toDateString(),
                'days' => $days,
                'day_basis' => null,
                'rate_label' => $debt->rateLabel(),
                'principal_cents' => $position['principal'],
                'interest_cents' => $position['accrued'],
                'fee_cents' => $fee,
                'schedule_left_cents' => $scheduleLeft,
                'total_cents' => $this->cappedTotal($raw, $scheduleLeft, $position['principal']),
                'capped' => $this->capsTotal($raw, $scheduleLeft, $position['principal']),
                'approximate' => false,
                'daily' => true,
            ];
        }

        $principal = $this->remainingPrincipal($debt, $ignore);
        $interest = $this->scheduleAccruedInterest($debt, $from, $asOf, $principal);
        $raw = $principal + $interest + $fee;

        return [
            'as_of' => $asOf->toDateString(),
            'from' => $from->toDateString(),
            'days' => $days,
            'day_basis' => self::SCHEDULE_DAY_BASIS,
            'rate_label' => $debt->rateLabel(),
            'principal_cents' => $principal,
            'interest_cents' => $interest,
            'fee_cents' => $fee,
            'schedule_left_cents' => $scheduleLeft,
            'total_cents' => $this->cappedTotal($raw, $scheduleLeft, $principal),
            'capped' => $this->capsTotal($raw, $scheduleLeft, $principal),
            'approximate' => true,
            'daily' => false,
        ];
    }

    /**
     * Day interest on the principal that was outstanding. A later extra repayment
     * reduces principal on its own date, so earlier days keep the higher balance.
     */
    private function scheduleAccruedInterest(Debt $debt, CarbonImmutable $from, CarbonImmutable $asOf, int $principalCents): int
    {
        $cursor = $from;
        $balance = $principalCents;
        $interest = 0;
        $prepays = $this->laterPrepays($debt, $from, $asOf);

        if ($prepays !== []) {
            $balance = $prepays[0]['principal_before_cents'];
        }

        foreach ($prepays as $index => $prepay) {
            $interest += $this->scheduleInterestByRate($debt, $balance, $cursor, $prepay['on']);
            $balance = $prepays[$index + 1]['principal_before_cents'] ?? $principalCents;
            $cursor = $prepay['on'];
        }

        return $interest + $this->scheduleInterestByRate($debt, $balance, $cursor, $asOf);
    }

    /**
     * Days after $from through $until. A rate change inside the span keeps the old rate before its date.
     */
    private function scheduleInterestByRate(Debt $debt, int $balance, CarbonImmutable $from, CarbonImmutable $until): int
    {
        if (! $from->lessThan($until)) {
            return 0;
        }

        $interest = 0;
        $spanRate = null;
        $spanDays = 0;

        for ($day = $from->addDay(); $day->lessThanOrEqualTo($until); $day = $day->addDay()) {
            $rate = $debt->annualRateOn($day);

            if ($spanRate === null) {
                $spanRate = $rate;
            }

            if ($rate !== $spanRate) {
                $interest += $this->scheduleInterest($balance, $spanRate, $spanDays);
                $spanRate = $rate;
                $spanDays = 0;
            }

            $spanDays++;
        }

        return $interest + $this->scheduleInterest($balance, (int) $spanRate, $spanDays);
    }

    /**
     * @return list<array{on: CarbonImmutable, principal_before_cents: int}>
     */
    private function laterPrepays(Debt $debt, CarbonImmutable $from, CarbonImmutable $asOf): array
    {
        $prepays = [];

        foreach ($debt->prepay_log ?? [] as $item) {
            $transactionId = (int) ($item['transaction_id'] ?? 0);
            $before = $item['rows'][0]['principal_before_cents'] ?? null;

            if ($transactionId < 1 || $before === null) {
                continue;
            }

            $transaction = Transaction::query()->find($transactionId);

            if ($transaction === null) {
                continue;
            }

            $on = CarbonImmutable::parse($transaction->occurred_on)->startOfDay();

            if (! $on->greaterThan($from) || $on->greaterThan($asOf)) {
                continue;
            }

            $prepays[] = [
                'on' => $on,
                'id' => $transactionId,
                'principal_before_cents' => (int) $before,
            ];
        }

        usort($prepays, function (array $left, array $right): int {
            return [$left['on']->toDateString(), $left['id']] <=> [$right['on']->toDateString(), $right['id']];
        });

        return array_map(fn (array $prepay): array => [
            'on' => $prepay['on'],
            'principal_before_cents' => $prepay['principal_before_cents'],
        ], $prepays);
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

        if ($paymentCents >= $quote['total_cents'] && $quote['total_cents'] > 0) {
            return [
                'principal_cents' => 0,
                'months_shorter' => $openBefore,
            ];
        }

        if ($debt->usesDailyInterest()) {
            $split = app(DailyInterest::class)->applyPayment(
                $quote['principal_cents'],
                $quote['interest_cents'],
                max(0, $paymentCents - $quote['fee_cents']),
            );
            $next = $this->next($debt);
            $extra = 0;

            if ($next !== null && $paymentCents > (int) $next->total_cents) {
                $extra = min(
                    max(0, $split['principal_paid'] - (int) $next->principal_cents),
                    $paymentCents - (int) $next->total_cents,
                );
            }

            return [
                'principal_cents' => $split['principal'],
                'months_shorter' => $this->clearedMonths($debt, $extra),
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

        $extra = 0;

        if ($paid >= $planned) {
            $extra = $paid - $planned;
        }

        return [
            'principal_cents' => $principal,
            'months_shorter' => $this->clearedMonths($debt, $extra),
        ];
    }

    /**
     * Same tail rule as the recorded payment: the extra principal is subtracted
     * from every later row, and a row whose remaining principal reaches zero is removed.
     */
    private function clearedMonths(Debt $debt, int $extra): int
    {
        if ($extra <= 0) {
            return 0;
        }

        $next = $this->next($debt);

        if ($next === null) {
            return 0;
        }

        $cleared = 0;

        foreach ($debt->installments as $row) {
            if ((int) $row->sequence <= (int) $next->sequence || (int) $row->total_cents <= 0) {
                continue;
            }

            if ((int) $row->principal_before_cents - $extra <= 0) {
                $cleared++;
            }
        }

        return $cleared;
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

    /**
     * The monthly fee belongs to its installment. Before that installment's date
     * the fee is not yet due, so a close quote does not add it.
     */
    private function unpaidFee(Debt $debt, CarbonImmutable $asOf, ?Transaction $ignore = null): int
    {
        $next = $this->next($debt, $ignore);

        if ($next === null) {
            return 0;
        }

        $scheduleFeeNotYetDue = ! $debt->usesDailyInterest()
            && $next->due_on !== null
            && CarbonImmutable::parse($next->due_on)->startOfDay()->greaterThan($asOf);

        if ($scheduleFeeNotYetDue) {
            return 0;
        }

        $charges = (int) $next->fee_cents + (int) $next->other_cents;

        return max(0, $charges - $this->paidCents($next, $ignore));
    }

    private function scheduleLeft(Debt $debt, ?Transaction $ignore = null): int
    {
        $left = 0;

        foreach ($debt->installments as $row) {
            if ((int) $row->total_cents <= 0 || $this->covered($row, $ignore)) {
                continue;
            }

            $left += max(0, (int) $row->total_cents - $this->paidCents($row, $ignore));
        }

        return $left;
    }

    /**
     * Cap only when the remaining payments still cover the principal.
     * A shorter schedule sum would otherwise look like a full payoff and drop the rest of the principal.
     */
    private function cappedTotal(int $raw, int $scheduleLeft, int $principalCents): int
    {
        if ($this->capsTotal($raw, $scheduleLeft, $principalCents)) {
            return $scheduleLeft;
        }

        return $raw;
    }

    private function capsTotal(int $raw, int $scheduleLeft, int $principalCents): bool
    {
        return $scheduleLeft > 0 && $raw > $scheduleLeft && $scheduleLeft >= $principalCents;
    }

    private function next(Debt $debt, ?Transaction $ignore = null): ?DebtInstallment
    {
        return $debt->installments->first(
            fn (DebtInstallment $row): bool => (int) $row->total_cents > 0 && ! $this->covered($row, $ignore),
        );
    }

    private function remainingPrincipal(Debt $debt, ?Transaction $ignore): int
    {
        if ($ignore === null) {
            return $debt->remainingCents();
        }

        $next = $this->next($debt, $ignore);

        return $next === null ? 0 : (int) $next->principal_before_cents;
    }

    private function covered(DebtInstallment $row, ?Transaction $ignore): bool
    {
        if ($ignore === null) {
            return $row->isPaid();
        }

        return $row->paid_transaction_id !== null || $this->paidCents($row, $ignore) >= (int) $row->total_cents;
    }

    private function paidCents(DebtInstallment $row, ?Transaction $ignore): int
    {
        $paid = $row->paidCents();

        if ($ignore !== null && (int) $ignore->plan_line_id === (int) $row->plan_line_id) {
            $paid -= (int) $ignore->amount_cents;
        }

        return max(0, $paid);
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
