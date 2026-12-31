<?php

namespace App\Services\Budget;

use App\Enums\InterestMode;
use App\Models\Debt;
use App\Models\DebtInstallment;
use App\Support\DailyInterest;
use App\Support\EarlyPayoff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Switches schedule credits to the daily rule and rebuilds unpaid future rows.
 * Paid rows, payments, and other past records stay as they are.
 *
 * Daily interest is the rule already used by Creditea and SMScredit:
 * each day, principal × (annual rate / 12) / days in that month.
 * The rate is stored in thousandths of a percent. Unpaid interest is not added to principal.
 * A zero rate stays zero.
 */
class DailyCreditRecalc
{
    public const CHANGE_LIMIT = 0.05;

    /**
     * @return array{
     *     applied: bool,
     *     blocked: bool,
     *     rows: list<array<string, mixed>>,
     *     reasons: list<string>
     * }
     */
    public function run(bool $apply, ?CarbonImmutable $asOf = null): array
    {
        $rows = [];
        $reasons = [];

        $debts = Debt::query()->with(['installments.planLine.transactions', 'installments.paidTransaction', 'household'])->orderBy('id')->get();

        DB::beginTransaction();

        try {
            foreach ($debts as $debt) {
                $day = $asOf ?? $this->today($debt);
                $before = $this->snapshot($debt, $day);
                $past = $this->pastFingerprint($debt);

                $this->convert($debt, $day);
                $debt->refresh()->load(['installments.planLine.transactions', 'installments.paidTransaction', 'household']);
                $after = $this->snapshot($debt, $day);
                $pastAfter = $this->pastFingerprint($debt);

                if ($past !== $pastAfter) {
                    $reasons[] = $debt->counterparty.': прошлые оплаты или оплаченные строки изменились.';
                }

                $closeShift = $this->shift($before['close_cents'], $after['close_cents']);
                $nextShift = $this->shift($before['next_cents'], $after['next_cents']);

                if ($closeShift !== null && $closeShift > self::CHANGE_LIMIT) {
                    $reasons[] = $debt->counterparty.': сумма закрытия изменилась больше чем на 5%.';
                }

                if ($nextShift !== null && $nextShift > self::CHANGE_LIMIT) {
                    $reasons[] = $debt->counterparty.': ближайший платёж изменился больше чем на 5%.';
                }

                $rows[] = [
                    'id' => (int) $debt->id,
                    'name' => $debt->counterparty,
                    'mode_before' => $before['mode'],
                    'mode_after' => $after['mode'],
                    'principal_before' => $before['principal_cents'],
                    'principal_after' => $after['principal_cents'],
                    'interest_before' => $before['interest_cents'],
                    'interest_after' => $after['interest_cents'],
                    'close_before' => $before['close_cents'],
                    'close_after' => $after['close_cents'],
                    'next_before' => $before['next_cents'],
                    'next_after' => $after['next_cents'],
                    'past_unchanged' => $past === $pastAfter,
                ];
            }

            $blocked = $reasons !== [];

            if ($apply && ! $blocked) {
                DB::commit();
            } else {
                DB::rollBack();
            }
        } catch (\Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        return [
            'applied' => $apply && ! $blocked,
            'blocked' => $blocked,
            'rows' => $rows,
            'reasons' => array_values(array_unique($reasons)),
        ];
    }

    public function accrue(?CarbonImmutable $asOf = null): int
    {
        $updated = 0;

        $debts = Debt::query()
            ->where('interest_mode', InterestMode::Daily)
            ->with('household')
            ->orderBy('id')
            ->get();

        foreach ($debts as $debt) {
            $day = $asOf ?? $this->today($debt);
            $through = $debt->interest_through === null
                ? null
                : CarbonImmutable::parse($debt->interest_through->toDateString())->startOfDay();

            if ($through !== null && $through->greaterThanOrEqualTo($day)) {
                continue;
            }

            $position = app(DailyInterest::class)->position($debt, $day);

            if ((int) $debt->accrued_cents === $position['accrued']
                && $through !== null
                && $through->equalTo($day)) {
                continue;
            }

            $debt->update([
                'accrued_cents' => $position['accrued'],
                'interest_through' => $day->toDateString(),
            ]);
            $updated++;
        }

        return $updated;
    }

    private function convert(Debt $debt, CarbonImmutable $asOf): void
    {
        if ($debt->usesDailyInterest()) {
            return;
        }

        $principal = $this->remainingPrincipal($debt);
        $through = $this->interestThrough($debt, $asOf);

        $debt->update([
            'interest_mode' => InterestMode::Daily,
            'principal_cents' => $principal,
            'accrued_cents' => 0,
            'interest_through' => $through->toDateString(),
        ]);

        $debt->refresh()->load(['installments.planLine.transactions', 'household']);
        $forecast = app(DailyInterest::class)->forecast($debt, $asOf);

        $kept = [];

        foreach ($forecast as $piece) {
            $row = $debt->installments->firstWhere('id', $piece['id']);

            if (! $row instanceof DebtInstallment || $row->hasRecordedPayment() || $row->isPaid()) {
                continue;
            }

            $kept[] = (int) $row->id;
            $row->update([
                'principal_before_cents' => (int) $piece['principal_before_cents'],
                'principal_cents' => (int) $piece['principal_cents'],
                'interest_cents' => (int) $piece['interest_cents'],
                'total_cents' => (int) $piece['total_cents'],
            ]);

            if ($row->planLine !== null && ! $row->planLine->transactions()->exists()) {
                $row->planLine->update(['amount_cents' => (int) $piece['total_cents']]);
            }
        }

        foreach ($debt->installments as $row) {
            if (in_array((int) $row->id, $kept, true) || $row->hasRecordedPayment() || $row->isPaid()) {
                continue;
            }

            $row->update([
                'principal_before_cents' => 0,
                'principal_cents' => 0,
                'interest_cents' => 0,
                'total_cents' => 0,
            ]);

            if ($row->planLine !== null && ! $row->planLine->transactions()->exists()) {
                $row->planLine->update(['amount_cents' => 0]);
            }
        }
    }

    /**
     * @return array{mode: string, principal_cents: int, interest_cents: int, close_cents: int, next_cents: int}
     */
    private function snapshot(Debt $debt, CarbonImmutable $asOf): array
    {
        $quote = app(EarlyPayoff::class)->quote($debt, $asOf);
        $next = $debt->installments->first(
            fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0,
        );

        if ($debt->usesDailyInterest()) {
            $forecast = app(DailyInterest::class)->forecast($debt, $asOf);
            $nextCents = (int) ($forecast[0]['total_cents'] ?? 0);

            if ($next !== null) {
                $nextCents = max(0, $nextCents - $next->paidCents());
            }

            $position = app(DailyInterest::class)->position($debt, $asOf);

            return [
                'mode' => 'daily',
                'principal_cents' => $position['principal'],
                'interest_cents' => $position['accrued'],
                'close_cents' => (int) $quote['total_cents'],
                'next_cents' => $nextCents,
            ];
        }

        return [
            'mode' => 'schedule',
            'principal_cents' => $debt->remainingCents(),
            'interest_cents' => (int) $quote['interest_cents'],
            'close_cents' => (int) $quote['total_cents'],
            'next_cents' => $next?->outstandingCents() ?? 0,
        ];
    }

    private function remainingPrincipal(Debt $debt): int
    {
        $next = $debt->installments->first(
            fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0,
        );

        if ($next !== null) {
            return max(0, (int) $next->principal_before_cents);
        }

        return max(0, (int) $debt->principal_cents);
    }

    private function interestThrough(Debt $debt, CarbonImmutable $asOf): CarbonImmutable
    {
        $lastPaid = $debt->installments
            ->filter(fn (DebtInstallment $row): bool => $row->paid_transaction_id !== null)
            ->sortByDesc('sequence')
            ->first();
        $paidOn = $lastPaid?->paidTransaction?->occurred_on;

        if ($paidOn !== null) {
            return CarbonImmutable::parse($paidOn)->startOfDay();
        }

        if ($debt->opened_on !== null) {
            return CarbonImmutable::parse($debt->opened_on)->startOfDay();
        }

        if ($debt->created_at !== null) {
            return CarbonImmutable::parse($debt->created_at)->startOfDay();
        }

        return $asOf;
    }

    private function pastFingerprint(Debt $debt): string
    {
        $parts = [];

        foreach ($debt->installments as $row) {
            if (! $row->isPaid() && ! $row->hasRecordedPayment()) {
                continue;
            }

            $parts[] = implode(':', [
                $row->id,
                $row->sequence,
                $row->principal_before_cents,
                $row->principal_cents,
                $row->interest_cents,
                $row->fee_cents,
                $row->other_cents,
                $row->total_cents,
                $row->paid_transaction_id,
                $row->paidCents(),
            ]);

            foreach ($row->planLine?->transactions ?? [] as $transaction) {
                $parts[] = implode(':', [
                    $transaction->id,
                    $transaction->occurred_on?->toDateString(),
                    $transaction->amount_cents,
                    $transaction->account_id,
                ]);
            }
        }

        return implode('|', $parts);
    }

    private function shift(int $before, int $after): ?float
    {
        if ($before === $after) {
            return 0.0;
        }

        if ($before === 0) {
            return $after === 0 ? 0.0 : 1.0;
        }

        return abs($after - $before) / $before;
    }

    private function today(Debt $debt): CarbonImmutable
    {
        $tz = $debt->household?->timezone ?: 'Europe/Riga';

        return CarbonImmutable::parse(CarbonImmutable::now($tz)->toDateString())->startOfDay();
    }
}
