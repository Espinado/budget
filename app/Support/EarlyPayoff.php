<?php

namespace App\Support;

use App\Models\Debt;
use App\Models\DebtInstallment;
use App\Models\Transaction;
use App\Services\Budget\DebtBook;
use Carbon\CarbonImmutable;

/**
 * Quote for paying a credit off on a chosen closing date. This only displays an amount.
 * Recording a payment still uses the existing fact flow and does not rewrite the schedule from this quote.
 *
 * Daily credits use the Creditea day basis: principal × (annual rate / 12) / days in that month,
 * for each day after the last payment date through the closing date.
 * A monthly fee, issuance fee, or other row charge is included only when that row's due date
 * is on or before the closing date. The data model has no rule that a not-yet-due period fee is payable on close.
 * Leasing residual stays in the remaining principal. It is not added again as a fee.
 */
final class EarlyPayoff
{
    public const SCHEDULE_DAY_BASIS = 360;

    public const EFFECT_PAYMENT = 'payment';

    public const EFFECT_TERM = 'term';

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

    public function effectFor(Debt $debt): string
    {
        $saved = session('debt-early-effect.'.$debt->id);

        if ($saved === self::EFFECT_PAYMENT || $saved === self::EFFECT_TERM) {
            return $saved;
        }

        return self::EFFECT_TERM;
    }

    /**
     * What the last early repayment did to the schedule. Null when the last payment did not rewrite later rows.
     */
    public function notice(Debt $debt): ?string
    {
        $debt->loadMissing('installments.planLine.transactions');
        $last = null;

        foreach ($debt->prepay_log ?? [] as $item) {
            $last = $item;
        }

        if ($last === null || ! isset($last['effect']) || isset($last['closed_row'])) {
            return $last !== null && isset($last['closed_row']) ? __('Кредит закрыт.') : null;
        }

        $next = $debt->installments
            ->filter(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0)
            ->sortBy('sequence')
            ->values();
        $months = $next->count();
        $payment = (int) ($next->first()?->total_cents ?? 0);
        $lastOn = $next->last()?->due_on;
        $mode = ($last['effect'] ?? '') === self::EFFECT_TERM
            ? __('сокращён срок')
            : __('уменьшен платёж');
        $tail = $lastOn === null
            ? ''
            : ', '.__('последний').' '.ru_pay_date($lastOn);

        return __('График пересчитан:').' '.$mode.'. '.__('Платёж').' '.money($payment).'. '.__('Осталось').' '.$months.' '.$this->paymentWord($months).$tail.'.';
    }

    public function isScheduleNotice(?string $notice): bool
    {
        return is_string($notice) && str_starts_with($notice, __('График пересчитан:'));
    }

    private function paymentWord(int $count): string
    {
        $mod10 = $count % 10;
        $mod100 = $count % 100;

        if ($mod10 === 1 && $mod100 !== 11) {
            return __('платёж');
        }

        if ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14)) {
            return __('платежа');
        }

        return __('платежей');
    }

    public function rememberEffect(Debt $debt, string $effect): void
    {
        session([
            'debt-early-effect.'.$debt->id => $effect === self::EFFECT_TERM ? self::EFFECT_TERM : self::EFFECT_PAYMENT,
        ]);
    }

    /**
     * Preview only. Principal after the payment follows the existing settlement:
     * a schedule installment reduces principal only after the planned payment is covered,
     * and an amount above that payment is extra principal. A daily payment pays accrued interest first.
     * A partial amount, including one below the current payment, is previewed on the chosen date.
     * «Сократить срок» is the default until this credit has a saved choice.
     * «Уменьшить платёж» keeps the remaining term and recasts the payment from the reduced principal.
     * «Сократить срок» keeps the current tail rule: later payments stay, months drop from the end.
     *
     * @return array{
     *     principal_cents: int,
     *     months_shorter: int,
     *     effect: string,
     *     applies: bool,
     *     closes: bool,
     *     waits: bool,
     *     payment_cents: int,
     *     months: int,
     *     last_on: ?string,
     *     balance_cents: int,
     *     interest_cents: int,
     *     other_interest_cents: int,
     *     interest_saved_cents: int
     * }|null
     */
    public function preview(Debt $debt, int $paymentCents, ?CarbonImmutable $asOf = null, ?string $effect = null, bool $coversInstallment = true): ?array
    {
        if ($paymentCents <= 0) {
            return null;
        }

        $debt->loadMissing(['installments.planLine.transactions', 'household']);
        $asOf = $this->asOf($debt, $asOf);
        $quote = $this->quote($debt, $asOf);
        $effect = $effect === self::EFFECT_TERM ? self::EFFECT_TERM : ($effect === self::EFFECT_PAYMENT ? self::EFFECT_PAYMENT : $this->effectFor($debt));
        $openBefore = $this->openCount($debt);
        $next = $this->next($debt);

        if ($paymentCents >= $quote['total_cents'] && $quote['total_cents'] > 0) {
            return $this->previewResult(0, $openBefore, $effect, false, true, false, 0, 0, null, 0, 0, 0);
        }

        $settled = $this->settledPrincipal($debt, $quote, $paymentCents, $next);
        $book = app(DebtBook::class);
        $shortRows = $book->previewEarlyForecast($debt, $paymentCents, $asOf, self::EFFECT_TERM, $coversInstallment);
        $reducedRows = $book->previewEarlyForecast($debt, $paymentCents, $asOf, self::EFFECT_PAYMENT, $coversInstallment);
        $chosenRows = $effect === self::EFFECT_TERM ? $shortRows : $reducedRows;
        $otherRows = $effect === self::EFFECT_TERM ? $reducedRows : $shortRows;
        $chosen = $this->forecastSummary($chosenRows);
        $other = $this->forecastSummary($otherRows);

        return $this->previewResult(
            $settled['principal'],
            max(0, $openBefore - $chosen['months']),
            $effect,
            true,
            false,
            false,
            $chosen['payment_cents'],
            $chosen['months'],
            $chosen['last_on'],
            $chosen['balance_cents'],
            $chosen['interest_cents'],
            max(0, $other['interest_cents'] - $chosen['interest_cents']),
        ) + [
            'other_interest_cents' => $other['interest_cents'],
            'forecast' => $chosenRows,
        ];
    }

    /**
     * One sentence under the early-payment choice.
     */
    public function choiceLine(Debt $debt, array $preview, ?CarbonImmutable $asOf = null): string
    {
        $current = $debt->usesDailyInterest()
            ? app(DailyInterest::class)->forecast($debt, $asOf)
            : [];
        $beforeMonths = $debt->usesDailyInterest()
            ? count($current)
            : $this->openCount($debt);
        $beforePayment = $debt->usesDailyInterest()
            ? (int) ($current[0]['total_cents'] ?? 0)
            : (int) ($this->next($debt)?->outstandingCents() ?? 0);
        $afterPayment = (int) ($preview['payment_cents'] ?? 0);
        $afterRows = $preview['forecast'] ?? [];

        if ($debt->usesDailyInterest() && $current !== [] && is_array($afterRows) && $afterRows !== []) {
            $beforePayment = (int) $current[0]['total_cents'];
            $afterPayment = (int) ($afterRows[0]['total_cents'] ?? $afterPayment);

            if ($beforePayment === $afterPayment) {
                foreach ($afterRows as $index => $row) {
                    $prior = (int) ($current[$index]['total_cents'] ?? 0);
                    $nextPayment = (int) ($row['total_cents'] ?? 0);

                    if ($prior > 0 && $nextPayment !== $prior) {
                        $beforePayment = $prior;
                        $afterPayment = $nextPayment;
                        break;
                    }
                }
            }
        }

        if (($preview['effect'] ?? '') === self::EFFECT_TERM) {
            return __('Срок').' '.$beforeMonths.' → '.$preview['months'].' '.$this->paymentWord((int) $preview['months']).', '.__('платёж прежний');
        }

        return __('Платёж').' '.money($beforePayment).' → '.money($afterPayment).', '.__('срок прежний');
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{payment_cents: int, months: int, last_on: ?string, balance_cents: int, interest_cents: int}
     */
    private function forecastSummary(array $rows): array
    {
        $interest = 0;
        $balance = 0;

        foreach ($rows as $row) {
            $interest += (int) ($row['interest_cents'] ?? 0);
            $balance += (int) ($row['total_cents'] ?? 0);
        }

        $first = $rows[0] ?? null;
        $last = $rows === [] ? null : $rows[array_key_last($rows)];

        return [
            'payment_cents' => (int) ($first['total_cents'] ?? 0),
            'months' => count($rows),
            'last_on' => is_array($last) ? ($last['due_on'] ?? null) : null,
            'balance_cents' => $balance,
            'interest_cents' => $interest,
        ];
    }

    /**
     * @param  array{principal_cents: int, interest_cents: int, fee_cents: int}  $quote
     * @return array{principal: int, extra: int, covered: bool}
     */
    private function settledPrincipal(Debt $debt, array $quote, int $paymentCents, ?DebtInstallment $next): array
    {
        if ($debt->usesDailyInterest()) {
            $split = app(DailyInterest::class)->applyPayment(
                $quote['principal_cents'],
                $quote['interest_cents'],
                max(0, $paymentCents - $quote['fee_cents']),
            );
            $extra = 0;
            $covered = $next !== null && $next->paidCents() + $paymentCents >= (int) $next->total_cents;

            if ($next !== null && $covered) {
                $extra = min(
                    max(0, $split['principal_paid'] - (int) $next->principal_cents),
                    max(0, $next->paidCents() + $paymentCents - (int) $next->total_cents),
                );
            } elseif ($next !== null && $next->paid_transaction_id !== null) {
                $extra = $split['principal_paid'];
                $covered = true;
            }

            return [
                'principal' => $split['principal'],
                'extra' => $extra,
                'covered' => $covered || ($split['principal'] === 0 && $split['accrued'] === 0),
            ];
        }

        if ($next === null) {
            return ['principal' => 0, 'extra' => 0, 'covered' => false];
        }

        $paid = $next->paidCents() + $paymentCents;
        $planned = (int) $next->total_cents;
        $principal = $quote['principal_cents'];
        $extra = 0;

        if ($paid >= $planned) {
            $extra = $paid - $planned;
            $principal = max(0, $principal - (int) $next->principal_cents - $extra);
        }

        return [
            'principal' => $principal,
            'extra' => $extra,
            'covered' => $paid >= $planned,
        ];
    }

    /**
     * @return array{
     *     principal_cents: int,
     *     months_shorter: int,
     *     effect: string,
     *     applies: bool,
     *     closes: bool,
     *     waits: bool,
     *     payment_cents: int,
     *     months: int,
     *     last_on: ?string,
     *     balance_cents: int,
     *     interest_cents: int,
     *     other_interest_cents: int,
     *     interest_saved_cents: int
     * }
     */
    private function previewResult(
        int $principal,
        int $monthsShorter,
        string $effect,
        bool $applies,
        bool $closes,
        bool $waits,
        int $payment,
        int $months,
        ?string $lastOn,
        int $balance,
        int $interest,
        int $saved,
    ): array {
        return [
            'principal_cents' => $principal,
            'months_shorter' => $monthsShorter,
            'effect' => $effect,
            'applies' => $applies,
            'closes' => $closes,
            'waits' => $waits,
            'payment_cents' => $payment,
            'months' => $months,
            'last_on' => $lastOn,
            'balance_cents' => $balance,
            'interest_cents' => $interest,
            'other_interest_cents' => $interest,
            'interest_saved_cents' => $saved,
        ];
    }

    private function lastOpenOn(Debt $debt): ?string
    {
        $last = $debt->installments
            ->filter(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0)
            ->sortBy('sequence')
            ->last();

        return $last?->due_on?->toDateString();
    }

    private function openInterest(Debt $debt): int
    {
        if ($debt->usesDailyInterest()) {
            $interest = 0;

            foreach (app(DailyInterest::class)->forecast($debt) as $row) {
                $interest += (int) $row['interest_cents'];
            }

            return $interest;
        }

        $interest = 0;

        foreach ($debt->installments as $row) {
            if ($row->isPaid() || (int) $row->total_cents <= 0) {
                continue;
            }

            $interest += (int) $row->interest_cents;
        }

        return $interest;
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
     * Include unpaid row charges only when that row is due on or before the closing date.
     * A closing day before the next installment does not take that installment's monthly fee.
     * The same rule covers bank credit and leasing. Residual principal is not a fee.
     */
    private function unpaidFee(Debt $debt, CarbonImmutable $asOf, ?Transaction $ignore = null): int
    {
        $fee = 0;

        foreach ($debt->installments as $row) {
            if ((int) $row->total_cents <= 0 || $this->covered($row, $ignore) || $row->due_on === null) {
                continue;
            }

            if (CarbonImmutable::parse($row->due_on)->startOfDay()->greaterThan($asOf)) {
                continue;
            }

            $charges = (int) $row->fee_cents + (int) $row->other_cents;
            $fee += max(0, $charges - $this->paidCents($row, $ignore));
        }

        return $fee;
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

        if ((int) $row->paid_transaction_id === (int) $ignore->id) {
            return $this->paidCents($row, $ignore) >= (int) $row->total_cents;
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
