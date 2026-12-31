<?php

namespace App\Services\Budget;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Enums\DebtDirection;
use App\Enums\DebtKind;
use App\Enums\InterestMode;
use App\Models\Account;
use App\Models\Category;
use App\Models\Debt;
use App\Models\DebtInstallment;
use App\Models\Household;
use App\Models\PlanLine;
use App\Models\Transaction;
use App\Support\CreditCalculator;
use App\Support\DailyInterest;
use App\Support\EarlyPayoff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class DebtBook
{
    public function __construct(private PeriodGenerator $periods) {}

    /**
     * @param  list<array{sequence: int, due_on: string, principal_before_cents: int, principal_cents: int, interest_cents: int, other_cents: int, fee_cents: int, total_cents: int}>  $installments
     */
    public function place(
        Household $household,
        Category $category,
        string $counterparty,
        ?string $contractNumber,
        ?string $reference,
        int $annualRateBps,
        array $installments,
        ?DebtDirection $direction = null,
        ?int $fixedBps = null,
        ?int $euriborBps = null,
        string $schedule = 'fixed',
        ?CarbonImmutable $openedOn = null,
        int $residualCents = 0,
        ?int $euriborTenorMonths = null,
        ?CarbonImmutable $rateResetOn = null,
        ?DebtKind $kind = null,
    ): Debt {
        if ($category->type !== CashflowType::Expense && $category->type !== CashflowType::Income) {
            throw new InvalidArgumentException(__('У долга должна быть категория плана.'));
        }

        $contractNumber = trim((string) $contractNumber);
        $contractNumber = $contractNumber === '' ? null : $contractNumber;
        $reference = trim((string) $reference);
        $reference = $reference === '' ? null : $reference;
        $direction ??= DebtDirection::Borrow;
        $kind ??= $direction === DebtDirection::Lend ? DebtKind::Personal : DebtKind::Bank;
        $fixedBps ??= $annualRateBps;
        $euriborBps ??= 0;

        if ($contractNumber !== null) {
            $existing = Debt::query()
                ->where('household_id', $household->id)
                ->where('contract_number', $contractNumber)
                ->first();

            if ($existing !== null) {
                return $existing->load('installments');
            }
        }

        $debt = Debt::query()->create([
            'household_id' => $household->id,
            'category_id' => $category->id,
            'direction' => $direction,
            'kind' => $kind,
            'counterparty' => trim($counterparty),
            'contract_number' => $contractNumber,
            'reference' => $reference,
            'annual_rate_bps' => $annualRateBps,
            'fixed_rate_bps' => $fixedBps,
            'euribor_rate_bps' => $euriborBps,
            'monthly_fee_cents' => (int) ($installments[0]['fee_cents'] ?? 0),
            'issuance_fee_cents' => (int) ($installments[0]['other_cents'] ?? 0),
            'residual_cents' => max(0, $residualCents),
            'euribor_tenor_months' => $euriborTenorMonths,
            'rate_reset_on' => $rateResetOn?->toDateString(),
            'schedule' => in_array($schedule, ['revolving', 'minimum'], true) ? $schedule : 'fixed',
            'opened_on' => $openedOn?->toDateString(),
            'interest_mode' => InterestMode::Daily,
            'principal_cents' => max(0, (int) ($installments[0]['principal_before_cents'] ?? 0)),
            'accrued_cents' => 0,
            'interest_through' => ($openedOn ?? $this->firstDue($installments)?->subMonthNoOverflow() ?? CarbonImmutable::now()->startOfDay())->toDateString(),
        ]);

        foreach ($installments as $row) {
            $due = isset($row['due_on']) && $row['due_on'] !== null && $row['due_on'] !== ''
                ? CarbonImmutable::parse($row['due_on'])->startOfDay()
                : null;
            $installment = $debt->installments()->create([
                'sequence' => $row['sequence'],
                'due_on' => $due?->toDateString(),
                'principal_before_cents' => $row['principal_before_cents'],
                'principal_cents' => $row['principal_cents'],
                'interest_cents' => $row['interest_cents'],
                'other_cents' => $row['other_cents'],
                'fee_cents' => $row['fee_cents'],
                'total_cents' => $row['total_cents'],
            ]);

            if ($due === null || ! $this->showsOnPlan($household, $due)) {
                continue;
            }

            $period = $this->periods->periodFor($household, $due);
            $line = $this->periods->addPlanLine($period, $category, $debt->counterparty, $row['total_cents'], $due);
            $installment->update(['plan_line_id' => $line->id]);
        }

        return $debt->load('installments');
    }

    /**
     * @param  list<array{due_on?: string|null}>  $installments
     */
    private function firstDue(array $installments): ?CarbonImmutable
    {
        foreach ($installments as $row) {
            if (! empty($row['due_on'])) {
                return CarbonImmutable::parse($row['due_on'])->startOfDay();
            }
        }

        return null;
    }

    public function removeUnpaidPlanLine(Household $household, string $monthStart, string $title, int $cents): string
    {
        $line = PlanLine::query()
            ->where('title', $title)
            ->where('amount_cents', $cents)
            ->whereHas('period', function ($query) use ($household, $monthStart): void {
                $query->where('household_id', $household->id)->whereDate('starts_on', $monthStart);
            })
            ->first();

        if ($line === null) {
            return 'missing';
        }

        if ($line->transactions()->exists()) {
            return 'has-payments';
        }

        $line->delete();

        return 'removed';
    }

    public function settle(PlanLine $planLine, Transaction $transaction, ?int $ignoreTransactionId = null): void
    {
        $installment = DebtInstallment::query()->where('plan_line_id', $planLine->id)->first();

        if ($installment === null) {
            return;
        }

        $debt = $installment->debt;

        if ($this->prepayCovers($debt, $transaction)) {
            return;
        }

        if ($this->closesCredit($debt, $transaction)) {
            $this->closeCredit($debt, $installment, $transaction);

            return;
        }

        if ($installment->paid_transaction_id !== null) {
            if ((int) $installment->paid_transaction_id === (int) $transaction->id) {
                return;
            }

            if ($debt->usesDailyInterest()) {
                $this->applyAnotherDaily($installment, $transaction, $ignoreTransactionId);

                return;
            }

            $this->absorbExtraPrincipal($debt, (int) $installment->sequence, (int) $transaction->amount_cents, $transaction, false);

            return;
        }

        if ($debt->usesDailyInterest()) {
            $this->settleDaily($installment, $transaction, $ignoreTransactionId);

            return;
        }

        $amount = $installment->paidCents();
        $planned = (int) $installment->total_cents;

        if ($amount > $planned) {
            $installment->update(['paid_transaction_id' => $transaction->id]);
            $this->absorbExtraPrincipal($debt, (int) $installment->sequence, $amount - $planned, $transaction, false);

            return;
        }

        if ($amount !== $planned) {
            return;
        }

        $installment->update(['paid_transaction_id' => $transaction->id]);
    }

    /**
     * A voluntary early payment reduces the loan on its own date.
     * It is not coverage of the next planned installment.
     */
    public function settleEarlyPayment(Debt $debt, Transaction $transaction): void
    {
        $debt->loadMissing(['installments.planLine.transactions', 'household']);

        if ($this->prepayCovers($debt, $transaction)) {
            return;
        }

        $next = $debt->installments->first(
            fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0,
        );

        if ($this->closesCredit($debt, $transaction)) {
            if ($next instanceof DebtInstallment) {
                $this->closeCredit($debt, $next, $transaction);
            }

            return;
        }

        if ($debt->usesDailyInterest()) {
            $this->applyVoluntaryDaily($debt, $transaction);

            return;
        }

        if ($next instanceof DebtInstallment) {
            $this->absorbExtraPrincipal($debt, (int) $next->sequence, (int) $transaction->amount_cents, $transaction, false);
        }
    }

    /**
     * An early payment from «Досрочно», including one already stored on a later installment.
     */
    public function isVoluntaryEarlyPayment(Transaction $transaction): bool
    {
        $debt = $this->debtForPayment($transaction);

        if ($debt === null) {
            return false;
        }

        foreach ($debt->prepay_log ?? [] as $item) {
            if ((int) ($item['transaction_id'] ?? 0) !== (int) $transaction->id) {
                continue;
            }

            $effect = $item['effect'] ?? null;

            if (($item['rows'] ?? []) !== [] && ($effect === EarlyPayoff::EFFECT_TERM || $effect === EarlyPayoff::EFFECT_PAYMENT)) {
                return true;
            }

            if (isset($item['closed_row']) && $transaction->plan_line_id === null) {
                return true;
            }
        }

        return $transaction->plan_line_id === null;
    }

    public function locksSchedule(Transaction $transaction): bool
    {
        return $this->debtForPayment($transaction) !== null;
    }

    public function isLastCreditPayment(Transaction $transaction): bool
    {
        $debt = $this->debtForPayment($transaction);

        if ($debt === null) {
            return false;
        }

        $last = $this->latestPayment($debt);

        return $last !== null && (int) $last->id === (int) $transaction->id;
    }

    public function debtForPayment(Transaction $transaction): ?Debt
    {
        if ($transaction->plan_line_id !== null) {
            $installment = DebtInstallment::query()
                ->where('plan_line_id', $transaction->plan_line_id)
                ->first();

            if ($installment !== null) {
                return $installment->debt;
            }
        }

        $paid = DebtInstallment::query()
            ->where('paid_transaction_id', $transaction->id)
            ->first();

        if ($paid !== null) {
            return $paid->debt;
        }

        $debts = Debt::query()
            ->where('household_id', $transaction->household_id)
            ->whereNotNull('prepay_log')
            ->get();

        foreach ($debts as $debt) {
            foreach ($debt->prepay_log ?? [] as $item) {
                if ((int) ($item['transaction_id'] ?? 0) === (int) $transaction->id) {
                    return $debt;
                }
            }
        }

        return null;
    }

    private function latestPayment(Debt $debt): ?Transaction
    {
        $ids = [];
        $lineIds = $debt->installments()->whereNotNull('plan_line_id')->pluck('plan_line_id');

        if ($lineIds->isNotEmpty()) {
            $ids = Transaction::query()
                ->whereIn('plan_line_id', $lineIds)
                ->pluck('id')
                ->all();
        }

        foreach ($debt->installments()->whereNotNull('paid_transaction_id')->pluck('paid_transaction_id') as $id) {
            $ids[] = (int) $id;
        }

        foreach ($debt->prepay_log ?? [] as $item) {
            $id = (int) ($item['transaction_id'] ?? 0);

            if ($id > 0) {
                $ids[] = $id;
            }
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));

        if ($ids === []) {
            return null;
        }

        return Transaction::query()
            ->whereIn('id', $ids)
            ->orderByDesc('occurred_on')
            ->orderByDesc('id')
            ->first();
    }

    public function reopen(Transaction $transaction): void
    {
        $installment = $transaction->plan_line_id === null
            ? null
            : DebtInstallment::query()->where('plan_line_id', $transaction->plan_line_id)->first();
        $installment ??= DebtInstallment::query()->where('paid_transaction_id', $transaction->id)->first();

        if ($installment === null) {
            $debt = $this->debtForPayment($transaction);
            $this->undoPrepay($transaction);

            if ($debt instanceof Debt && $debt->usesDailyInterest()) {
                $this->replayDailyPayments($debt->fresh(), $transaction);
                $this->overlayDailyForecast($debt->fresh(['installments.planLine.transactions', 'household']));
            }

            return;
        }

        $debt = $installment->debt;

        if ($debt->usesDailyInterest()) {
            $closed = $this->closesWith($debt, $transaction);
            $snapshot = $this->dailySnapshot($debt, $transaction);
            $restored = $this->undoPrepay($transaction);

            if ($closed) {
                $installment->update(['paid_transaction_id' => null]);
                $this->replayDailyPayments($debt->fresh(), $transaction);

                return;
            }

            if ($snapshot !== null) {
                $debt->fresh()->update($snapshot);
            } elseif ((int) $installment->paid_transaction_id === (int) $transaction->id
                || (! $restored && (int) $transaction->plan_line_id === (int) $installment->plan_line_id)) {
                $this->reopenDaily($debt->fresh(), $installment->fresh(), $transaction);
            } elseif (! $restored) {
                return;
            }

            $this->forgetDailyPayment($debt->fresh(), $transaction);

            $stillPaid = $installment->planLine === null
                ? 0
                : (int) $installment->planLine->transactions()
                    ->whereKeyNot($transaction->id)
                    ->get()
                    ->filter(fn (Transaction $row): bool => $installment->countsTowardInstallment($row))
                    ->sum('amount_cents');

            if ((int) $installment->fresh()->paid_transaction_id === (int) $transaction->id
                || $stillPaid < (int) $installment->total_cents) {
                $installment->update(['paid_transaction_id' => null]);
            }

            $this->replayDailyPayments($debt->fresh(), $transaction);
            $this->overlayDailyForecast($debt->fresh(['installments.planLine.transactions', 'household']));

            return;
        }

        if ($this->prepayCovers($debt, $transaction)
            && (int) $installment->paid_transaction_id !== (int) $transaction->id) {
            $this->undoPrepay($transaction);

            return;
        }

        if ($installment->paid_transaction_id === null) {
            return;
        }

        $marker = $installment->paidTransaction()->first();
        $restored = $marker === null ? false : $this->undoPrepay($marker);
        $remainingPaid = max(0, $installment->paidCents() - (int) $transaction->amount_cents);
        $installment->update(['paid_transaction_id' => null]);

        if ($remainingPaid >= (int) $installment->total_cents && $installment->plan_line_id !== null) {
            $replacement = Transaction::query()
                ->where('plan_line_id', $installment->plan_line_id)
                ->whereKeyNot($transaction->id)
                ->orderByDesc('occurred_on')
                ->orderByDesc('id')
                ->first();

            if ($replacement !== null) {
                $installment->update(['paid_transaction_id' => $replacement->id]);
                $extra = $remainingPaid - (int) $installment->total_cents;

                if ($extra > 0) {
                    $this->absorbExtraPrincipal($debt, (int) $installment->sequence, $extra, $replacement, false);
                }
            }

            return;
        }

        if (! $restored && in_array($debt->schedule, ['revolving', 'minimum'], true)) {
            $this->rewriteTail($debt, (int) $installment->sequence - 1, (int) $installment->principal_before_cents);
        }
    }

    public function reconcileSchedulePayments(Debt $debt): void
    {
        $debt->loadMissing('installments.planLine.transactions');

        if ($debt->usesDailyInterest()) {
            $this->reconcileDailyPayments($debt);

            return;
        }

        foreach ($debt->installments as $installment) {
            if ($installment->paid_transaction_id !== null
                || (int) $installment->total_cents <= 0
                || $installment->paidCents() < (int) $installment->total_cents
                || $installment->planLine === null) {
                continue;
            }

            $transaction = $installment->planLine->transactions
                ->sortBy([
                    ['occurred_on', 'desc'],
                    ['id', 'desc'],
                ])
                ->first();

            if ($transaction !== null) {
                $this->settle($installment->planLine, $transaction);
            }
        }
    }

    /**
     * Payments written onto the plan line without settle() are applied once, in date order.
     * A row whose principal has already moved is left alone, so a second open does not pay twice.
     */
    private function reconcileDailyPayments(Debt $debt): void
    {
        foreach ($debt->installments as $installment) {
            if ($installment->paid_transaction_id !== null
                || (int) $installment->total_cents <= 0
                || $installment->planLine === null
                || $installment->paidCents() <= 0) {
                continue;
            }

            if ((int) $debt->fresh()->principal_cents !== (int) $installment->principal_before_cents) {
                continue;
            }

            $through = $debt->interest_through === null
                ? null
                : CarbonImmutable::parse($debt->interest_through)->startOfDay();
            $transactions = $installment->planLine->transactions
                ->sortBy([
                    ['occurred_on', 'asc'],
                    ['id', 'asc'],
                ])
                ->values();

            foreach ($transactions as $transaction) {
                $paidOn = CarbonImmutable::parse($transaction->occurred_on)->startOfDay();

                if ($through !== null && $paidOn->lessThanOrEqualTo($through)) {
                    continue;
                }

                $this->settle($installment->planLine, $transaction);
                $through = $paidOn;
            }
        }
    }

    public function materialize(Household $household): void
    {
        Debt::query()
            ->where('household_id', $household->id)
            ->with('installments.planLine.transactions')
            ->get()
            ->each(fn (Debt $debt) => $this->reconcileSchedulePayments($debt));

        $limit = $this->forwardLimit($household);

        $rows = DebtInstallment::query()
            ->whereNull('plan_line_id')
            ->whereNull('paid_transaction_id')
            ->whereNotNull('due_on')
            ->where('total_cents', '>', 0)
            ->whereDate('due_on', '>=', $limit['from']->toDateString())
            ->whereDate('due_on', '<=', $limit['end']->toDateString())
            ->whereHas('debt', fn ($query) => $query->where('household_id', $household->id))
            ->with('debt.category')
            ->get();

        foreach ($rows as $row) {
            $due = CarbonImmutable::parse($row->due_on)->startOfDay();
            $period = $this->periods->periodFor($household, $due);
            $line = $this->periods->addPlanLine($period, $row->debt->category, $row->debt->counterparty, (int) $row->total_cents, $due);
            $row->update(['plan_line_id' => $line->id]);
        }
    }

    public function canOpen(Household $household, CarbonImmutable $nextStart): bool
    {
        return $nextStart->toDateString() <= $this->forwardLimit($household)['start']->toDateString();
    }

    /**
     * День ежемесячного платежа: неоплаченные строки с датой переносятся на этот день
     * того же месяца. Оплаченные и частично оплаченные строки не трогаем.
     * Связанные строки плана без операций получают новую дату и период бюджета.
     * У минимума проценты за дни пересчитываются. У ежедневных — прогноз поверх дат.
     *
     * @return 'updated'|'same'|'paid'
     */
    public function changePaymentDay(Debt $debt, int $day): string
    {
        $day = max(1, min(31, $day));
        $debt->loadMissing(['installments.planLine.transactions', 'household', 'category']);

        $open = $debt->installments
            ->filter(fn (DebtInstallment $row): bool => ! $row->isPaid()
                && (int) $row->total_cents > 0
                && $row->due_on !== null
                && ! $row->hasRecordedPayment())
            ->sortBy('sequence')
            ->values();

        if ($open->isEmpty()) {
            return 'paid';
        }

        $currentDay = (int) $open->first()->due_on->day;

        if ($currentDay === $day && $open->every(function (DebtInstallment $row) use ($day): bool {
            $due = CarbonImmutable::parse($row->due_on)->startOfDay();

            return (int) $due->day === min($day, $due->daysInMonth);
        })) {
            return 'same';
        }

        $moved = false;

        foreach ($open as $row) {
            $due = CarbonImmutable::parse($row->due_on)->startOfDay();
            $newDue = $due->day(min($day, $due->daysInMonth));

            if ($newDue->toDateString() === $due->toDateString()) {
                continue;
            }

            $row->update(['due_on' => $newDue->toDateString()]);
            $this->syncTermPlanLine($debt, $row->fresh(['planLine.transactions']));
            $moved = true;
        }

        if (! $moved) {
            return 'same';
        }

        $debt->refresh()->load(['installments.planLine.transactions', 'household']);

        if ($debt->schedule === 'minimum') {
            $first = $open->first();
            $prior = $debt->installments
                ->filter(fn (DebtInstallment $row): bool => (int) $row->sequence < (int) $first->sequence)
                ->sortByDesc('sequence')
                ->first();
            $balance = (int) $first->principal_before_cents;
            $later = $debt->installments
                ->filter(fn (DebtInstallment $row): bool => (int) $row->sequence >= (int) $first->sequence
                    && ! $row->isPaid()
                    && ! $row->hasRecordedPayment()
                    && (int) $row->total_cents > 0)
                ->sortBy('sequence')
                ->values();
            $this->rewriteMinimum($debt, $prior !== null ? (int) $prior->sequence : 0, $balance, $later);
        } elseif ($debt->usesDailyInterest()) {
            $this->overlayDailyForecast($debt->fresh(['installments.planLine.transactions', 'household']));
        }

        return 'updated';
    }

    /**
     * Новая ставка начинается в дату смены, а не в день платежа.
     * Платёж раньше этой даты остаётся. Платёж, чей период содержит дату,
     * складывает проценты по дням: до даты старая ставка, с даты новая.
     * Дальше оставшиеся платежи считаются аннуитетом по новой ставке.
     * Без даты — с ближайшего неоплаченного платежа, месяц целиком по новой ставке.
     * Оплаченные строки не трогаем. Дата окончания и число платежей не меняются.
     *
     * @return 'updated'|'rebuilt'|'last'|'paid'|'same'|'daily'|'held'
     */
    public function changeRate(Debt $debt, int $annualBps, ?int $fixedBps = null, ?int $euriborBps = null, ?CarbonImmutable $effectiveOn = null): string
    {
        $annualBps = max(0, $annualBps);
        $fixedBps = max(0, $fixedBps ?? $annualBps);
        $euriborBps = max(0, $euriborBps ?? 0);
        $parts = [
            'annual_rate_bps' => $annualBps,
            'fixed_rate_bps' => $fixedBps,
            'euribor_rate_bps' => $euriborBps,
        ];
        $partsChanged = (int) $debt->annual_rate_bps !== $annualBps
            || (int) $debt->fixed_rate_bps !== $fixedBps
            || (int) $debt->euribor_rate_bps !== $euriborBps;

        if ($debt->usesDailyInterest()) {
            if (! $partsChanged) {
                return 'same';
            }

            $saved = $this->rateParts($parts, $effectiveOn);

            if ($effectiveOn === null) {
                $saved['rate_started_on'] = null;
                $saved['prior_annual_rate_bps'] = null;
                $saved['rate_log'] = null;
            } else {
                $saved['rate_started_on'] = $effectiveOn->toDateString();
                $saved['prior_annual_rate_bps'] = $debt->annualRateOn($effectiveOn->subDay());
                $saved['rate_log'] = $debt->rateLogAfterChange($effectiveOn->toDateString(), $annualBps);
            }

            $debt->update($saved);

            return 'daily';
        }

        $tail = $this->pricedTail($debt, $annualBps, $effectiveOn);

        if ($tail === null) {
            if ($partsChanged) {
                $debt->update($this->datedRateParts($debt, $parts, $annualBps, $effectiveOn));
            }

            return $partsChanged ? 'paid' : 'same';
        }

        if ($tail === []) {
            $debt->update($this->datedRateParts($debt, $parts, $annualBps, $effectiveOn));

            return $effectiveOn === null ? 'last' : 'held';
        }

        foreach ($tail as $row) {
            $installment = $debt->installments->firstWhere('id', $row['id']);

            if ($installment === null) {
                continue;
            }

            $fields = [
                'principal_before_cents' => $row['principal_before_cents'],
                'principal_cents' => $row['principal_cents'],
                'interest_cents' => $row['interest_cents'],
                'fee_cents' => $row['fee_cents'],
                'total_cents' => $row['total_cents'],
            ];

            if (array_key_exists('other_cents', $row)) {
                $fields['other_cents'] = $row['other_cents'];
            }

            $installment->update($fields);

            if ($installment->plan_line_id !== null) {
                PlanLine::query()
                    ->whereKey($installment->plan_line_id)
                    ->whereDoesntHave('transactions')
                    ->update(['amount_cents' => $row['total_cents']]);
            }
        }

        if ($partsChanged) {
            $debt->update($this->datedRateParts($debt, $parts, $annualBps, $effectiveOn));
        }

        return $partsChanged ? 'updated' : 'rebuilt';
    }

    /**
     * @param  array{annual_rate_bps: int, fixed_rate_bps: int, euribor_rate_bps: int}  $parts
     * @return array{annual_rate_bps: int, fixed_rate_bps: int, euribor_rate_bps: int, rate_effective_on?: string}
     */
    private function rateParts(array $parts, ?CarbonImmutable $effectiveOn): array
    {
        if ($effectiveOn !== null) {
            $parts['rate_effective_on'] = $effectiveOn->toDateString();
        }

        return $parts;
    }

    /**
     * Ставка до даты смены нужна и графику: повторное сохранение той же даты
     * не должно брать дни до даты по промежуточной ставке.
     *
     * @param  array{annual_rate_bps: int, fixed_rate_bps: int, euribor_rate_bps: int}  $parts
     * @return array{annual_rate_bps: int, fixed_rate_bps: int, euribor_rate_bps: int, rate_effective_on?: string, rate_started_on?: string, prior_annual_rate_bps?: int}
     */
    private function datedRateParts(Debt $debt, array $parts, int $annualBps, ?CarbonImmutable $effectiveOn): array
    {
        $saved = $this->rateParts($parts, $effectiveOn);

        if ($effectiveOn === null && $annualBps !== (int) $debt->annual_rate_bps) {
            $saved['rate_started_on'] = null;
            $saved['prior_annual_rate_bps'] = null;
            $saved['rate_log'] = null;
        }

        if ($effectiveOn !== null && $annualBps !== (int) $debt->annual_rate_bps) {
            $saved['rate_started_on'] = $effectiveOn->toDateString();
            $saved['prior_annual_rate_bps'] = $debt->annualRateOn($effectiveOn->subDay());
            $saved['rate_log'] = $debt->rateLogAfterChange($effectiveOn->toDateString(), $annualBps);
        }

        return $saved;
    }

    /**
     * Пустая плата остаётся нулём. Без даты ближайший ещё не оплаченный платёж
     * не трогаем: плата входит со следующего месяца. С датой плата новая
     * с первого неоплаченного платежа в эту дату или позже.
     *
     * @return 'updated'|'same'|'last'|'held'
     */
    public function changeFees(Debt $debt, int $monthlyFeeCents, int $issuanceFeeCents, ?CarbonImmutable $effectiveOn = null): string
    {
        $monthlyFeeCents = max(0, $monthlyFeeCents);
        $issuanceFeeCents = max(0, $issuanceFeeCents);

        $debt->loadMissing('installments.planLine.transactions');
        $unpaid = $debt->installments
            ->filter(fn (DebtInstallment $row): bool => ! $row->isPaid() && ! ((int) $row->principal_cents === 0 && (int) $row->interest_cents === 0 && (int) $row->total_cents === 0))
            ->values();
        $future = $effectiveOn === null
            ? $unpaid->slice(1)->values()
            : $unpaid
                ->filter(fn (DebtInstallment $row): bool => $row->due_on === null || $row->due_on->toDateString() >= $effectiveOn->toDateString())
                ->values();
        $rowsMatch = $future->every(function (DebtInstallment $row) use ($monthlyFeeCents, $issuanceFeeCents): bool {
            $other = (int) $row->sequence === 1 ? $issuanceFeeCents : (int) $row->other_cents;

            return (int) $row->fee_cents === $monthlyFeeCents && (int) $row->other_cents === $other;
        });

        if ((int) $debt->monthly_fee_cents === $monthlyFeeCents
            && (int) $debt->issuance_fee_cents === $issuanceFeeCents
            && $rowsMatch) {
            return 'same';
        }

        foreach ($future as $row) {
            $other = (int) $row->sequence === 1 ? $issuanceFeeCents : (int) $row->other_cents;
            $total = (int) $row->principal_cents + (int) $row->interest_cents + $monthlyFeeCents + $other;
            $row->update([
                'fee_cents' => $monthlyFeeCents,
                'other_cents' => $other,
                'total_cents' => $total,
            ]);

            if ($row->plan_line_id !== null) {
                PlanLine::query()
                    ->whereKey($row->plan_line_id)
                    ->whereDoesntHave('transactions')
                    ->update(['amount_cents' => $total]);
            }
        }

        $saved = [
            'monthly_fee_cents' => $monthlyFeeCents,
            'issuance_fee_cents' => $issuanceFeeCents,
        ];

        if ($effectiveOn !== null) {
            $saved['rate_effective_on'] = $effectiveOn->toDateString();
        }

        $debt->update($saved);

        if ($future->isEmpty()) {
            return $effectiveOn === null ? 'last' : 'held';
        }

        return 'updated';
    }

    /**
     * Сколько неоплаченных платежей остаётся с даты смены.
     * Оплаченные строки и платежи раньше этой даты в срок не входят.
     */
    public function remainingTerm(Debt $debt, ?CarbonImmutable $effectiveOn = null): int
    {
        return $this->termWindow($debt, $effectiveOn)
            ->filter(fn (DebtInstallment $row): bool => (int) $row->total_cents > 0)
            ->count();
    }

    /**
     * Новый срок — число оставшихся платежей с даты смены.
     * Аннуитет пересчитывается от остатка основной суммы на этот срок и на ставку этой даты.
     * У лизинга выкуп остаётся отдельным последним платежом, если срок больше одного месяца.
     * Минимальный график держит свою формулу, последний платёж закрывает остаток.
     * Ежедневные проценты: плановый платёж тоже считается аннуитетом от основной суммы,
     * иначе короткий срок не закрыл бы долг, а длинный оставил бы прежний платёж.
     * Платежи раньше даты и уже оплаченные строки не меняются. Лишние неоплаченные строки
     * обнуляются на месте, новые месяцы добавляются без второй строки плана.
     *
     * @return 'updated'|'same'|'held'|'paid'
     */
    public function changeTerm(
        Debt $debt,
        int $remainingMonths,
        CarbonImmutable $effectiveOn,
        int $annualBps,
        int $fixedBps,
        int $euriborBps,
    ): string {
        $remainingMonths = max(1, min(600, $remainingMonths));
        $annualBps = max(0, $annualBps);
        $debt->loadMissing(['installments.planLine.transactions', 'household', 'category']);

        $preview = $this->previewTerm($debt, $remainingMonths, $effectiveOn, $annualBps);

        if ($preview === null) {
            return 'paid';
        }

        if ($preview['rows'] === []) {
            return 'held';
        }

        if ($this->remainingTerm($debt, $effectiveOn) === $remainingMonths
            && $annualBps === (int) $debt->annual_rate_bps
            && (int) $debt->fixed_rate_bps === $fixedBps
            && (int) $debt->euribor_rate_bps === $euriborBps) {
            return 'same';
        }

        foreach ($preview['rows'] as $piece) {
            $slot = $piece['id'] === null ? null : $debt->installments->firstWhere('id', $piece['id']);

            if ($slot !== null && $slot->hasRecordedPayment()) {
                return 'held';
            }
        }

        $this->writeTermRows($debt, $preview['rows'], $effectiveOn);

        $debt->update([
            'annual_rate_bps' => $annualBps,
            'fixed_rate_bps' => max(0, $fixedBps),
            'euribor_rate_bps' => max(0, $euriborBps),
            'rate_effective_on' => $effectiveOn->toDateString(),
            'rate_started_on' => $effectiveOn->toDateString(),
            'prior_annual_rate_bps' => $debt->annualRateOn($effectiveOn->subDay()),
            'rate_log' => $debt->conditionLogAfterChange($effectiveOn->toDateString(), $annualBps, $remainingMonths),
        ]);

        return 'updated';
    }

    /**
     * @return array{months: int, payment_cents: int, last_on: ?string, rows: list<array<string, mixed>>}|null
     */
    public function previewTerm(Debt $debt, int $remainingMonths, ?CarbonImmutable $effectiveOn, int $annualBps, ?int $monthlyFeeCents = null): ?array
    {
        $remainingMonths = max(1, min(600, $remainingMonths));
        $debt->loadMissing('installments.planLine.transactions');
        $open = $debt->installments->filter(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0);

        if ($open->isEmpty()) {
            return null;
        }

        $window = $this->termWindow($debt, $effectiveOn)->values();
        $locked = $window->filter(fn (DebtInstallment $row): bool => $row->hasRecordedPayment())->values();
        $slots = $window->filter(fn (DebtInstallment $row): bool => ! $row->hasRecordedPayment())->values();
        $active = $slots->filter(fn (DebtInstallment $row): bool => (int) $row->total_cents > 0)->values();
        $rebuildMonths = $remainingMonths - $locked->count();

        if ($locked->isEmpty() && $active->isEmpty()) {
            return [
                'months' => 0,
                'payment_cents' => 0,
                'last_on' => null,
                'rows' => [],
            ];
        }

        if ($rebuildMonths < 1 || ($locked->isEmpty() && $active->isEmpty())) {
            return [
                'months' => $remainingMonths,
                'payment_cents' => 0,
                'last_on' => null,
                'rows' => [],
            ];
        }

        $fee = $monthlyFeeCents ?? (int) $debt->monthly_fee_cents;
        $rows = $this->buildTermRows($debt, $slots, $active, $locked, $rebuildMonths, max(0, $annualBps), $effectiveOn, max(0, $fee));
        $kept = array_values(array_filter($rows, fn (array $row): bool => ! $row['clear']));
        $firstOpen = $locked->first() ?? null;
        $last = $kept === [] ? $locked->last() : null;
        $lastOn = $last?->due_on?->toDateString() ?? ($kept === [] ? null : $kept[array_key_last($kept)]['due_on']);
        $payment = $firstOpen !== null
            ? (int) $firstOpen->total_cents
            : (int) ($kept[0]['total_cents'] ?? 0);

        return [
            'months' => $remainingMonths,
            'payment_cents' => $payment,
            'last_on' => $lastOn,
            'rows' => $rows,
        ];
    }

    /**
     * @return list<array{id: int, due_on: ?string, principal_before_cents: int, principal_cents: int, interest_cents: int, fee_cents: int, total_cents: int, other_cents?: int}>|null
     */
    public function pricedTail(Debt $debt, int $annualBps, ?CarbonImmutable $effectiveOn = null): ?array
    {
        $debt->loadMissing('installments.planLine.transactions');
        $open = $debt->installments
            ->filter(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0)
            ->values();

        if ($open->isEmpty()) {
            return null;
        }

        $unpaid = $open
            ->filter(fn (DebtInstallment $row): bool => $effectiveOn === null || $row->due_on === null || $row->due_on->toDateString() >= $effectiveOn->toDateString())
            ->values();

        if ($unpaid->isEmpty()) {
            return [];
        }

        $anchor = $unpaid->first();
        $balance = (int) $anchor->principal_before_cents;

        $split = $this->splitInterest($debt, $anchor, $annualBps, $effectiveOn);

        if ($debt->schedule === 'minimum') {
            return $this->minimumPricedTail($debt, $unpaid, $balance, $annualBps, $split);
        }

        if ($debt->schedule !== 'fixed') {
            return $this->legacyPricedTail($debt, $unpaid, $balance, $annualBps, $split);
        }

        return $this->fixedPricedTail($debt, $unpaid, $balance, $annualBps, $split);
    }

    /**
     * Период платежа — дни после прошлого платежа по день этого платежа.
     * Дата смены — первый день новой ставки. Дни до даты берут ставку,
     * которая действовала до этой даты, а не ставку промежуточного сохранения.
     * Нет даты, ставка снова равна ставке до даты, или дата не внутри периода:
     * null, проценты остаются месячными.
     */
    private function splitInterest(Debt $debt, DebtInstallment $row, int $annualBps, ?CarbonImmutable $effectiveOn): ?int
    {
        if ($effectiveOn === null || $row->due_on === null || $annualBps === (int) $debt->annual_rate_bps) {
            return null;
        }

        $start = $this->interestWindowStart($debt, $row);
        $due = CarbonImmutable::parse($row->due_on)->startOfDay();
        $change = $effectiveOn->startOfDay();

        if ($start === null || $change->lessThanOrEqualTo($start) || $change->greaterThan($due)) {
            return null;
        }

        $periodDays = (int) $start->diff($due)->days;
        $newDays = (int) $change->diff($due)->days + 1;
        $oldDays = $periodDays - $newDays;

        if ($oldDays < 1 || $newDays < 1) {
            return null;
        }

        $basis = $debt->schedule === 'minimum' ? 36_500_000 : 36_000_000;
        $balance = (int) $row->principal_before_cents;
        $interest = 0;
        $spanRate = null;
        $spanDays = 0;
        $sameRate = true;
        $windowRate = null;

        for ($day = $start->addDay(); $day->lessThanOrEqualTo($due); $day = $day->addDay()) {
            $rate = $day->lessThan($change) ? $debt->annualRateOn($day) : $annualBps;

            if ($windowRate === null) {
                $windowRate = $rate;
            } elseif ($rate !== $windowRate) {
                $sameRate = false;
            }

            if ($spanRate === null) {
                $spanRate = $rate;
            }

            if ($rate !== $spanRate) {
                $interest += $this->dayInterest($balance, $spanRate, $spanDays, $basis);
                $spanRate = $rate;
                $spanDays = 0;
            }

            $spanDays++;
        }

        if ($sameRate) {
            return null;
        }

        return $interest + $this->dayInterest($balance, (int) $spanRate, $spanDays, $basis);
    }

    private function interestWindowStart(Debt $debt, DebtInstallment $row): ?CarbonImmutable
    {
        $prior = $debt->installments->first(
            fn (DebtInstallment $item): bool => (int) $item->sequence === (int) $row->sequence - 1,
        );

        if ($prior?->due_on !== null) {
            return CarbonImmutable::parse($prior->due_on)->startOfDay();
        }

        if ($debt->opened_on !== null) {
            return CarbonImmutable::parse($debt->opened_on)->startOfDay();
        }

        if ($row->due_on === null) {
            return null;
        }

        return CarbonImmutable::parse($row->due_on)->startOfDay()->subMonthNoOverflow();
    }

    private function dayInterest(int $balance, int $annualBps, int $days, int $basis): int
    {
        if ($balance <= 0 || $annualBps <= 0 || $days <= 0) {
            return 0;
        }

        return (int) round($balance * $annualBps * $days / $basis);
    }

    /**
     * Обычный кредит и ипотека: срок до даты окончания тот же, месячный платёж новый.
     * Выкуп в конце остаётся отдельной последней строкой, как в draft().
     *
     * @param  Collection<int, DebtInstallment>  $future
     * @return list<array{id: int, due_on: ?string, principal_before_cents: int, principal_cents: int, interest_cents: int, fee_cents: int, other_cents: int, total_cents: int}>
     */
    private function fixedPricedTail(Debt $debt, $future, int $balance, int $annualBps, ?int $splitInterest = null): array
    {
        $calculator = app(CreditCalculator::class);
        $milli = max(0, $annualBps);
        $count = $future->count();
        $residual = min(max(0, (int) $debt->residual_cents), max(0, $balance));
        $buyout = $residual > 0 && $count > 1;
        $amortizing = $buyout ? $count - 1 : $count;
        $payment = $calculator->annuity($balance - ($buyout ? $residual : 0), $amortizing, $milli)
            + $calculator->interest($buyout ? $residual : 0, $milli);
        $rows = [];
        $lumpDays = $count === 1 ? $this->lumpDays($debt, $future->first()) : null;

        foreach ($future->values() as $index => $row) {
            $dueOn = $row->due_on?->toDateString();
            $fee = (int) $row->fee_cents;
            $issuance = (int) $row->other_cents;

            if ($balance <= 0) {
                $rows[] = [
                    'id' => $row->id,
                    'due_on' => $dueOn,
                    'principal_before_cents' => 0,
                    'principal_cents' => 0,
                    'interest_cents' => 0,
                    'fee_cents' => 0,
                    'other_cents' => 0,
                    'total_cents' => 0,
                ];

                continue;
            }

            if ($buyout && $index === $count - 1) {
                $rows[] = [
                    'id' => $row->id,
                    'due_on' => $dueOn,
                    'principal_before_cents' => $balance,
                    'principal_cents' => $balance,
                    'interest_cents' => 0,
                    'fee_cents' => $fee,
                    'other_cents' => 0,
                    'total_cents' => $balance + $fee,
                ];
                $balance = 0;

                continue;
            }

            $interest = $index === 0 && $splitInterest !== null
                ? $splitInterest
                : ($lumpDays !== null
                    ? ($milli === 0 || $lumpDays === 0 ? 0 : (int) round($balance * $milli * $lumpDays / 36_000_000))
                    : $calculator->interest($balance, $milli));
            $floor = $buyout ? $residual : 0;
            $room = max(0, $balance - $floor);

            if ($index === $amortizing - 1) {
                $principal = $room;
                $due = $principal + $interest;
            } else {
                $slice = $payment - $interest;
                $principal = $slice > 0 ? min($room, $slice) : 0;
                $due = $principal + $interest;
            }

            $rows[] = [
                'id' => $row->id,
                'due_on' => $dueOn,
                'principal_before_cents' => $balance,
                'principal_cents' => $principal,
                'interest_cents' => $interest,
                'fee_cents' => $fee,
                'other_cents' => $issuance,
                'total_cents' => $due + $fee + $issuance,
            ];
            $balance -= $principal;
        }

        return $rows;
    }

    /**
     * Возобновляемый график. Срок может сжаться, если новый платёж закрывает остаток раньше.
     *
     * @param  Collection<int, DebtInstallment>  $future
     * @return list<array{id: int, due_on: ?string, principal_before_cents: int, principal_cents: int, interest_cents: int, fee_cents: int, total_cents: int}>
     */
    private function legacyPricedTail(Debt $debt, $future, int $balance, int $annualBps, ?int $splitInterest = null): array
    {
        $calculator = app(CreditCalculator::class);
        $milli = max(0, $annualBps);
        $count = $future->count();
        $residual = min(max(0, (int) $debt->residual_cents), $balance);
        $keepsBuyout = $residual > 0 && $count > 1;
        $amortizing = $keepsBuyout ? $count - 1 : $count;
        $payment = $calculator->annuity($balance - ($keepsBuyout ? $residual : 0), $amortizing, $milli)
            + ($keepsBuyout ? $calculator->interest($residual, $milli) : 0);
        $rows = [];
        $future = $future->values();

        foreach ($future as $index => $row) {
            $fee = (int) $row->fee_cents;

            if ($balance <= 0) {
                $rows[] = [
                    'id' => $row->id,
                    'due_on' => $row->due_on?->toDateString(),
                    'principal_before_cents' => 0,
                    'principal_cents' => 0,
                    'interest_cents' => 0,
                    'fee_cents' => 0,
                    'other_cents' => 0,
                    'total_cents' => 0,
                ];

                continue;
            }

            if ($keepsBuyout && $index === $count - 1) {
                $other = (int) $row->other_cents;
                $rows[] = [
                    'id' => $row->id,
                    'due_on' => $row->due_on?->toDateString(),
                    'principal_before_cents' => $balance,
                    'principal_cents' => $balance,
                    'interest_cents' => 0,
                    'fee_cents' => $fee,
                    'other_cents' => $other,
                    'total_cents' => $balance + $fee + $other,
                ];

                continue;
            }

            $interest = $index === 0 && $splitInterest !== null
                ? $splitInterest
                : $calculator->interest($balance, $milli);
            $floor = $keepsBuyout ? $residual : 0;
            $closes = $index === $amortizing - 1 || $payment >= $balance - $floor + $interest;

            if ($closes) {
                $principal = $balance - $floor;
                $due = $principal + $interest;
            } elseif ($payment <= $interest) {
                $principal = 0;
                $due = $interest;
            } else {
                $principal = $payment - $interest;
                $due = $payment;
            }

            $other = (int) $row->other_cents;
            $rows[] = [
                'id' => $row->id,
                'due_on' => $row->due_on?->toDateString(),
                'principal_before_cents' => $balance,
                'principal_cents' => $principal,
                'interest_cents' => $interest,
                'fee_cents' => $fee,
                'other_cents' => $other,
                'total_cents' => $due + $fee + $other,
            ];
            $balance -= $principal;
        }

        return $rows;
    }

    /**
     * Минимальный платёж: 3 % тела и проценты за дни с прошлой даты, с ближайшего неоплаченного месяца.
     *
     * @param  Collection<int, DebtInstallment>  $future
     * @return list<array{id: int, due_on: ?string, principal_before_cents: int, principal_cents: int, interest_cents: int, fee_cents: int, other_cents: int, total_cents: int}>
     */
    private function minimumPricedTail(Debt $debt, $future, int $balance, int $annualBps, ?int $splitInterest = null): array
    {
        $future = $future->values();
        $previous = $this->minimumCursor($debt, $future->first());
        $rows = [];
        $last = $future->count() - 1;

        foreach ($future as $index => $row) {
            $fee = (int) $row->fee_cents;
            $other = (int) $row->other_cents;

            if ($balance <= 0 || $row->due_on === null || $previous === null) {
                $rows[] = [
                    'id' => $row->id,
                    'due_on' => $row->due_on?->toDateString(),
                    'principal_before_cents' => 0,
                    'principal_cents' => 0,
                    'interest_cents' => 0,
                    'fee_cents' => 0,
                    'other_cents' => 0,
                    'total_cents' => 0,
                ];

                continue;
            }

            $due = CarbonImmutable::parse($row->due_on)->startOfDay();
            $split = $index === 0 && $splitInterest !== null
                ? $this->minimumSplitInterest($balance, $splitInterest)
                : $this->minimumSplit($balance, max(0, $annualBps), (int) $previous->diff($due)->days);

            if ($index === $last && $split['principal'] < $balance) {
                $split = [
                    'principal' => $balance,
                    'interest' => $split['interest'],
                    'total' => $balance + $split['interest'],
                ];
            }

            $rows[] = [
                'id' => $row->id,
                'due_on' => $due->toDateString(),
                'principal_before_cents' => $balance,
                'principal_cents' => $split['principal'],
                'interest_cents' => $split['interest'],
                'fee_cents' => $fee,
                'other_cents' => $other,
                'total_cents' => $split['total'] + $fee + $other,
            ];
            $balance -= $split['principal'];
            $previous = $due;
        }

        return $rows;
    }

    private function minimumCursor(Debt $debt, ?DebtInstallment $first): ?CarbonImmutable
    {
        if ($first === null) {
            return null;
        }

        if ((int) $first->sequence > 1) {
            $prior = $debt->installments->first(
                fn (DebtInstallment $row): bool => (int) $row->sequence === (int) $first->sequence - 1,
            );

            if ($prior?->due_on !== null) {
                return CarbonImmutable::parse($prior->due_on)->startOfDay();
            }
        }

        return $debt->opened_on === null ? null : CarbonImmutable::parse($debt->opened_on)->startOfDay();
    }

    /**
     * Один платёж «в срок» хранит проценты за фактические дни. Аннуитет на один месяц — нет.
     */
    private function lumpDays(Debt $debt, ?DebtInstallment $row): ?int
    {
        if ($row === null || $debt->opened_on === null || $row->due_on === null) {
            return null;
        }

        $days = CarbonImmutable::parse($debt->opened_on)->startOfDay()
            ->diff(CarbonImmutable::parse($row->due_on)->startOfDay())->days;
        $balance = (int) $row->principal_before_cents;
        $old = (int) $debt->annual_rate_bps;
        $dayInterest = $old === 0 || $days === 0
            ? 0
            : (int) round($balance * $old * $days / 36_000_000);

        if ((int) $row->interest_cents !== $dayInterest) {
            return null;
        }

        return (int) $days;
    }

    /**
     * @return list<array{sequence: int, due_on: ?string, principal_before_cents: int, principal_cents: int, interest_cents: int, other_cents: int, fee_cents: int, total_cents: int}>
     */
    public function draft(int $principalCents, string $mode, int $months, ?CarbonImmutable $dueOn, int $annualBps, CarbonImmutable $from, int $monthlyFeeCents = 0, int $issuanceFeeCents = 0, int $residualCents = 0): array
    {
        $annualBps = max(0, $annualBps);
        $principalCents = max(0, $principalCents);
        $monthlyFeeCents = max(0, $monthlyFeeCents);
        $issuanceFeeCents = max(0, $issuanceFeeCents);
        $residualCents = min(max(0, $residualCents), $principalCents);

        if ($mode === 'lump') {
            $days = 0;

            if ($dueOn !== null) {
                $days = $from->startOfDay()->diff($dueOn->startOfDay())->days;
            }

            $interest = $annualBps === 0 || $days === 0
                ? 0
                : (int) round($principalCents * $annualBps * $days / 36_000_000);

            return [[
                'sequence' => 1,
                'due_on' => $dueOn?->toDateString(),
                'principal_before_cents' => $principalCents,
                'principal_cents' => $principalCents,
                'interest_cents' => $interest,
                'other_cents' => $issuanceFeeCents,
                'fee_cents' => $monthlyFeeCents,
                'total_cents' => $principalCents + $interest + $monthlyFeeCents + $issuanceFeeCents,
            ]];
        }

        $calculator = app(CreditCalculator::class);
        $milli = $annualBps;
        $count = max(1, $months);
        $balance = $principalCents;
        $payment = $calculator->annuity($balance - $residualCents, $count, $milli) + $calculator->interest($residualCents, $milli);
        $cursor = $dueOn?->startOfDay();
        $rows = [];

        for ($index = 0; $index < $count && $balance > $residualCents; $index++) {
            $interest = $calculator->interest($balance, $milli);
            $floor = $residualCents > 0 ? $residualCents : 0;
            $closes = $index === $count - 1 || $payment >= $balance - $floor + $interest;

            if ($closes) {
                $principal = $balance - $floor;
                $due = $principal + $interest;
            } elseif ($payment <= $interest) {
                $principal = 0;
                $due = $interest;
            } else {
                $principal = $payment - $interest;
                $due = $payment;
            }

            $issuance = $index === 0 ? $issuanceFeeCents : 0;
            $rows[] = [
                'sequence' => $index + 1,
                'due_on' => $cursor?->toDateString(),
                'principal_before_cents' => $balance,
                'principal_cents' => $principal,
                'interest_cents' => $interest,
                'other_cents' => $issuance,
                'fee_cents' => $monthlyFeeCents,
                'total_cents' => $due + $monthlyFeeCents + $issuance,
            ];
            $balance -= $principal;
            $cursor = $cursor?->addMonthsNoOverflow(1);
        }

        if ($residualCents > 0 && $balance > 0) {
            $rows[] = [
                'sequence' => count($rows) + 1,
                'due_on' => $cursor?->toDateString(),
                'principal_before_cents' => $balance,
                'principal_cents' => $balance,
                'interest_cents' => 0,
                'other_cents' => 0,
                'fee_cents' => $monthlyFeeCents,
                'total_cents' => $balance + $monthlyFeeCents,
            ];
        }

        return $rows;
    }

    /**
     * Totals for the same schedule that open() stores. The rows come from draft().
     *
     * @return array{payment_cents: int, last_payment_cents: int, total_cents: int, overpayment_cents: int, charge_rate_milli: ?int, rows: list<array{sequence: int, due_on: ?string, principal_before_cents: int, principal_cents: int, interest_cents: int, other_cents: int, fee_cents: int, total_cents: int}>}|null
     */
    public function quote(int $principalCents, string $mode, int $months, ?CarbonImmutable $dueOn, int $annualBps, CarbonImmutable $from, int $monthlyFeeCents = 0, int $issuanceFeeCents = 0, int $residualCents = 0, int $receivedCents = 0): ?array
    {
        if ($principalCents <= 0 || $residualCents >= $principalCents) {
            return null;
        }

        $rows = $this->draft($principalCents, $mode, $months, $dueOn, $annualBps, $from, $monthlyFeeCents, $issuanceFeeCents, $residualCents);

        if ($rows === []) {
            return null;
        }

        $total = 0;
        $payments = [];

        foreach ($rows as $row) {
            $total += (int) $row['total_cents'];
            $payments[] = (int) $row['total_cents'];
        }

        $received = $receivedCents > 0 ? $receivedCents : $principalCents;

        return [
            'payment_cents' => (int) $rows[0]['total_cents'],
            'last_payment_cents' => (int) $rows[array_key_last($rows)]['total_cents'],
            'total_cents' => $total,
            'overpayment_cents' => $total - $received,
            'charge_rate_milli' => app(CreditCalculator::class)->chargeRateMilli($received, $payments),
            'rows' => $rows,
        ];
    }

    public function open(
        Household $household,
        DebtDirection $direction,
        string $counterparty,
        ?string $contractNumber,
        ?string $reference,
        int $principalCents,
        string $mode,
        int $months,
        ?CarbonImmutable $dueOn,
        int $fixedBps,
        int $euriborBps,
        CarbonImmutable $from,
        int $monthlyFeeCents = 0,
        int $issuanceFeeCents = 0,
        int $residualCents = 0,
        ?int $euriborTenorMonths = null,
        ?CarbonImmutable $rateResetOn = null,
        DebtKind $kind = DebtKind::Bank,
        ?Account $fromAccount = null,
        ?int $userId = null,
    ): Debt {
        if ($kind === DebtKind::Bank && $direction !== DebtDirection::Borrow) {
            throw new InvalidArgumentException(__('Банковский кредит только как обязательство, которое должны мы.'));
        }

        if ($direction === DebtDirection::Lend) {
            $kind = DebtKind::Personal;
            $this->assertOperatingAccount($household, $fromAccount, 'lend');
        }

        if ($kind === DebtKind::Personal && $direction === DebtDirection::Borrow) {
            $this->assertOperatingAccount($household, $fromAccount, 'borrow');
        }

        $rows = $this->draft($principalCents, $mode, $months, $dueOn, $fixedBps + $euriborBps, $from, $monthlyFeeCents, $issuanceFeeCents, $residualCents);
        $openedOn = $kind === DebtKind::Personal ? $from : null;

        $debt = $this->place(
            $household,
            $this->categoryFor($household, $direction, $kind),
            $counterparty,
            $contractNumber,
            $reference,
            $fixedBps + $euriborBps,
            $rows,
            $direction,
            $fixedBps,
            $euriborBps,
            'fixed',
            $openedOn,
            $residualCents,
            $euriborTenorMonths,
            $rateResetOn,
            $kind,
        );

        if ($direction === DebtDirection::Lend) {
            $transaction = $this->periods->record(
                $household,
                $this->issuanceExpenseCategory($household),
                CashflowType::Expense,
                $principalCents,
                $from,
                $counterparty,
                null,
                $userId,
                $fromAccount,
            );
            $debt->update([
                'account_id' => $fromAccount->id,
                'issued_transaction_id' => $transaction->id,
            ]);
        }

        if ($kind === DebtKind::Personal && $direction === DebtDirection::Borrow) {
            $transaction = $this->periods->record(
                $household,
                $this->issuanceExpenseCategory($household),
                CashflowType::LiabilityIn,
                $principalCents,
                $from,
                __('взяли в долг').': '.$counterparty,
                null,
                $userId,
                $fromAccount,
            );
            $debt->update([
                'account_id' => $fromAccount->id,
                'issued_transaction_id' => $transaction->id,
            ]);
        }

        return $debt->fresh(['installments']);
    }

    /**
     * Backfill cash-out for a personal loan that was recorded without debiting an account.
     */
    public function recordMissingIssuance(Debt $debt, Account $account, ?int $userId = null): Transaction
    {
        if ($debt->direction !== DebtDirection::Lend) {
            throw new InvalidArgumentException(__('Списание при выдаче только для выданного личного долга.'));
        }

        if ($debt->issued_transaction_id !== null) {
            throw new InvalidArgumentException(__('Выдача этого долга уже списана со счёта.'));
        }

        $this->assertOperatingAccount($debt->household, $account, 'lend');
        $principal = $debt->remainingCents();

        if ($principal <= 0) {
            $first = $debt->installments()->orderBy('sequence')->first();
            $principal = (int) ($first?->principal_before_cents ?? 0);
        }

        if ($principal <= 0) {
            throw new InvalidArgumentException(__('У долга нет суммы к списанию.'));
        }

        $on = $debt->opened_on?->toImmutable()?->startOfDay()
            ?? CarbonImmutable::parse($debt->created_at)->timezone($debt->household->timezone ?: 'Europe/Riga')->startOfDay();

        $transaction = $this->periods->record(
            $debt->household,
            $this->issuanceExpenseCategory($debt->household),
            CashflowType::Expense,
            $principal,
            $on,
            $debt->counterparty,
            null,
            $userId,
            $account,
        );

        $debt->update([
            'kind' => DebtKind::Personal,
            'account_id' => $account->id,
            'issued_transaction_id' => $transaction->id,
            'opened_on' => $debt->opened_on?->toDateString() ?? $on->toDateString(),
        ]);

        return $transaction;
    }

    private function assertOperatingAccount(Household $household, ?Account $account, string $purpose = 'lend'): void
    {
        if ($account === null
            || (int) $account->household_id !== (int) $household->id
            || $account->role !== AccountRole::Operating) {
            throw new InvalidArgumentException($purpose === 'borrow'
                ? __('Выберите расчётный счёт, на который зачисляете долг.')
                : __('Выберите расчётный счёт, с которого выдаёте долг.'));
        }
    }

    private function categoryFor(Household $household, DebtDirection $direction, DebtKind $kind = DebtKind::Bank): Category
    {
        $type = $direction === DebtDirection::Lend ? CashflowType::Income : CashflowType::Expense;
        $names = match (true) {
            $kind === DebtKind::Personal => ['Личные долги', $direction === DebtDirection::Lend ? 'Дебитовые обязательства' : 'Банк / лизинг', 'Кредитные обязательства'],
            default => ['Банк / лизинг', 'Кредитные обязательства'],
        };
        $category = $household->categories()
            ->whereIn('name', $names)
            ->where('type', $type)
            ->whereNull('parent_id')
            ->whereNull('archived_at')
            ->orderByRaw('case when name = ? then 0 else 1 end', [$names[0]])
            ->first();

        if ($category !== null) {
            return $category;
        }

        return $household->categories()->create([
            'parent_id' => null,
            'type' => $type,
            'name' => $names[0],
            'icon' => $direction === DebtDirection::Lend ? 'coins' : 'card',
            'sort' => ((int) $household->categories()->max('sort')) + 10,
        ]);
    }

    private function issuanceExpenseCategory(Household $household): Category
    {
        $category = $household->categories()
            ->whereIn('name', ['Личные долги', 'Дебитовые обязательства'])
            ->where('type', CashflowType::Expense)
            ->whereNull('parent_id')
            ->whereNull('archived_at')
            ->orderByRaw("case when name = 'Личные долги' then 0 else 1 end")
            ->first();

        if ($category !== null) {
            return $category;
        }

        return $household->categories()->create([
            'parent_id' => null,
            'type' => CashflowType::Expense,
            'name' => 'Личные долги',
            'icon' => 'coins',
            'sort' => ((int) $household->categories()->max('sort')) + 10,
        ]);
    }

    public function adjustDailyTotal(Debt $debt, int $totalCents, CarbonImmutable $on): void
    {
        if (! $debt->usesDailyInterest()) {
            throw new InvalidArgumentException(__('Подправить остаток можно у кредита с ежедневными процентами.'));
        }

        $debt->update([
            'principal_cents' => max(0, $totalCents),
            'accrued_cents' => 0,
            'interest_through' => $on->startOfDay()->toDateString(),
        ]);
    }

    private function settleDaily(DebtInstallment $installment, Transaction $transaction, ?int $ignoreTransactionId = null): void
    {
        $debt = $installment->debt()->firstOrFail();
        $asOf = CarbonImmutable::parse($transaction->occurred_on)->startOfDay();
        $interest = app(DailyInterest::class);
        $position = $interest->position($debt, $asOf);
        $charges = (int) $installment->fee_cents + (int) $installment->other_cents;
        $planned = (int) $installment->total_cents;
        $scheduledPrincipal = (int) $installment->principal_cents;
        $paidThrough = $this->paidThrough($installment, $transaction, $ignoreTransactionId);
        $previousPaid = max(0, $paidThrough - (int) $transaction->amount_cents);
        $feeDue = max(0, $charges - $previousPaid);
        $feePaid = min($feeDue, (int) $transaction->amount_cents);
        $applied = max(0, (int) $transaction->amount_cents - $feePaid);
        $split = $interest->applyPayment($position['principal'], $position['accrued'], $applied);
        $dailyState = [
            'principal_cents' => $position['principal'],
            'accrued_cents' => $position['accrued'],
            'interest_through' => $asOf->toDateString(),
        ];
        $covered = $paidThrough >= $planned;
        $closed = $split['principal'] === 0 && $split['accrued'] === 0;

        DB::transaction(function () use ($debt, $installment, $transaction, $split, $asOf, $position, $planned, $scheduledPrincipal, $dailyState, $covered, $closed, $paidThrough): void {
            $debt->update([
                'principal_cents' => $split['principal'],
                'accrued_cents' => $split['accrued'],
                'interest_through' => $asOf->toDateString(),
            ]);
            $installment->update([
                'principal_before_cents' => $position['principal'],
                'principal_cents' => $split['principal_paid'],
                'interest_cents' => $split['interest_paid'],
                'paid_transaction_id' => ($covered || $closed) ? $transaction->id : null,
            ]);

            if (! $covered && ! $closed) {
                return;
            }

            if ((int) $transaction->amount_cents <= $planned && ! $closed) {
                return;
            }

            $extraPrincipal = $closed
                ? (int) $debt->installments()->where('sequence', '>', $installment->sequence)->sum('principal_cents')
                : min(
                    max(0, $split['principal_paid'] - $scheduledPrincipal),
                    max(0, $paidThrough - $planned),
                );
            $this->absorbExtraPrincipal($debt, (int) $installment->sequence, $extraPrincipal, $transaction, true, $dailyState);
        });

        $this->rememberDailyPayment($debt->fresh(), $transaction, $dailyState);
        $this->overlayDailyForecast($debt->fresh(['installments.planLine.transactions', 'household']));
    }

    /**
     * Payments already on the line include later ones during a reconcile.
     * Coverage counts only this payment and the ones before it.
     */
    private function paidThrough(DebtInstallment $installment, Transaction $transaction, ?int $ignoreTransactionId = null): int
    {
        $installment->loadMissing('planLine.transactions');

        if ($installment->planLine === null) {
            return (int) $transaction->amount_cents;
        }

        $paidOn = CarbonImmutable::parse($transaction->occurred_on)->startOfDay();

        return (int) $installment->planLine->transactions
            ->filter(function (Transaction $row) use ($installment, $transaction, $paidOn, $ignoreTransactionId): bool {
                if ($ignoreTransactionId !== null && (int) $row->id === $ignoreTransactionId) {
                    return false;
                }

                if (! $installment->countsTowardInstallment($row)) {
                    return false;
                }

                $on = CarbonImmutable::parse($row->occurred_on)->startOfDay();

                return $on->lessThan($paidOn) || ($on->equalTo($paidOn) && (int) $row->id <= (int) $transaction->id);
            })
            ->sum('amount_cents');
    }

    private function applyVoluntaryDaily(Debt $debt, Transaction $transaction): void
    {
        $asOf = CarbonImmutable::parse($transaction->occurred_on)->startOfDay();
        $interest = app(DailyInterest::class);
        $position = $interest->position($debt, $asOf);
        $next = $debt->installments->first(
            fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0,
        );
        $feeDue = $next === null ? 0 : (int) $next->fee_cents + (int) $next->other_cents;
        $feePaid = min($feeDue, (int) $transaction->amount_cents);
        $split = $interest->applyPayment(
            $position['principal'],
            $position['accrued'],
            max(0, (int) $transaction->amount_cents - $feePaid),
        );
        $dailyState = [
            'principal_cents' => $position['principal'],
            'accrued_cents' => $position['accrued'],
            'interest_through' => $asOf->toDateString(),
        ];

        $debt->update([
            'principal_cents' => $split['principal'],
            'accrued_cents' => $split['accrued'],
            'interest_through' => $asOf->toDateString(),
        ]);

        $this->rememberDailyPayment($debt->fresh(), $transaction, $dailyState);
    }

    private function applyAnotherDaily(DebtInstallment $installment, Transaction $transaction, ?int $ignoreTransactionId = null): void
    {
        $debt = $installment->debt()->firstOrFail();
        $asOf = CarbonImmutable::parse($transaction->occurred_on)->startOfDay();
        $interest = app(DailyInterest::class);
        $position = $interest->position($debt, $asOf);
        $applied = max(0, (int) $transaction->amount_cents);
        $split = $interest->applyPayment($position['principal'], $position['accrued'], $applied);
        $dailyState = [
            'principal_cents' => $position['principal'],
            'accrued_cents' => $position['accrued'],
            'interest_through' => $asOf->toDateString(),
        ];

        DB::transaction(function () use ($debt, $installment, $transaction, $split, $asOf, $dailyState): void {
            $debt->update([
                'principal_cents' => $split['principal'],
                'accrued_cents' => $split['accrued'],
                'interest_through' => $asOf->toDateString(),
            ]);
            $this->absorbExtraPrincipal($debt, (int) $installment->sequence, $split['principal_paid'], $transaction, true, $dailyState);
        });

        $this->rememberDailyPayment($debt->fresh(), $transaction, $dailyState);
        $this->overlayDailyForecast($debt->fresh(['installments.planLine.transactions', 'household']));
    }

    /**
     * @param  array{principal_cents: int, accrued_cents: int, interest_through: ?string}  $before
     */
    private function rememberDailyPayment(Debt $debt, Transaction $transaction, array $before): void
    {
        $log = $debt->prepay_log ?? [];

        foreach ($log as $index => $item) {
            if ((int) ($item['transaction_id'] ?? 0) !== (int) $transaction->id) {
                continue;
            }

            $log[$index]['daily'] = true;
            $log[$index]['principal_cents'] = $before['principal_cents'];
            $log[$index]['accrued_cents'] = $before['accrued_cents'];
            $log[$index]['interest_through'] = $before['interest_through'];
            $debt->update(['prepay_log' => $log]);

            return;
        }

        $log[] = [
            'transaction_id' => (int) $transaction->id,
            'daily' => true,
            'effect' => 'settle',
            'principal_cents' => $before['principal_cents'],
            'accrued_cents' => $before['accrued_cents'],
            'interest_through' => $before['interest_through'],
            'rows' => [],
        ];
        $debt->update(['prepay_log' => $log]);
    }

    private function forgetDailyPayment(Debt $debt, Transaction $transaction): void
    {
        $kept = array_values(array_filter(
            $debt->prepay_log ?? [],
            fn (array $item): bool => (int) ($item['transaction_id'] ?? 0) !== (int) $transaction->id,
        ));

        $debt->update(['prepay_log' => $kept === [] ? null : $kept]);
    }

    private function replayDailyPayments(Debt $debt, Transaction $except): void
    {
        $debt->load(['installments.planLine.transactions']);
        $exceptOn = CarbonImmutable::parse($except->occurred_on)->startOfDay();
        $later = [];

        foreach ($debt->installments as $installment) {
            foreach ($installment->planLine?->transactions ?? [] as $transaction) {
                if ((int) $transaction->id === (int) $except->id) {
                    continue;
                }

                $on = CarbonImmutable::parse($transaction->occurred_on)->startOfDay();

                if ($on->greaterThan($exceptOn) || ($on->equalTo($exceptOn) && (int) $transaction->id > (int) $except->id)) {
                    $later[] = $transaction;
                }
            }
        }

        $laterIds = collect($later)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        foreach ($debt->prepay_log ?? [] as $item) {
            $id = (int) ($item['transaction_id'] ?? 0);

            if ($id < 1 || $id === (int) $except->id || in_array($id, $laterIds, true)) {
                continue;
            }

            $transaction = Transaction::query()->find($id);

            if ($transaction === null) {
                continue;
            }

            $on = CarbonImmutable::parse($transaction->occurred_on)->startOfDay();

            if ($on->greaterThan($exceptOn) || ($on->equalTo($exceptOn) && (int) $transaction->id > (int) $except->id)) {
                $later[] = $transaction;
                $laterIds[] = $id;
            }
        }

        usort($later, function (Transaction $left, Transaction $right): int {
            $byDate = strcmp($left->occurred_on->toDateString(), $right->occurred_on->toDateString());

            return $byDate !== 0 ? $byDate : $left->id <=> $right->id;
        });

        $kept = [];
        $effects = [];
        $snapshots = [];

        foreach ($debt->fresh()->prepay_log ?? [] as $item) {
            $id = (int) ($item['transaction_id'] ?? 0);
            $replayed = collect($later)->contains(fn (Transaction $transaction): bool => (int) $transaction->id === $id);
            $effect = $item['effect'] ?? null;

            if ($replayed && ($item['rows'] ?? []) !== []) {
                $snapshots[$id] = $item['rows'];
            }

            if ($replayed && ($item['rows'] ?? []) !== [] && ($effect === EarlyPayoff::EFFECT_PAYMENT || $effect === EarlyPayoff::EFFECT_TERM)) {
                $effects[$id] = $effect;
            }

            if (! $replayed) {
                $kept[] = $item;
            }
        }

        $debt->update(['prepay_log' => $kept === [] ? null : $kept]);

        foreach ($later as $transaction) {
            $line = $transaction->plan_line_id === null
                ? null
                : PlanLine::query()->find($transaction->plan_line_id);

            if ($line === null && $transaction->plan_line_id !== null) {
                continue;
            }

            foreach ($snapshots[(int) $transaction->id] ?? [] as $snap) {
                $row = DebtInstallment::query()->find($snap['id'] ?? 0);

                if ($row === null) {
                    continue;
                }

                $row->update([
                    'principal_before_cents' => (int) $snap['principal_before_cents'],
                    'principal_cents' => (int) $snap['principal_cents'],
                    'interest_cents' => (int) $snap['interest_cents'],
                    'other_cents' => (int) $snap['other_cents'],
                    'fee_cents' => (int) $snap['fee_cents'],
                    'total_cents' => (int) $snap['total_cents'],
                ]);

                if ($row->plan_line_id !== null) {
                    PlanLine::query()
                        ->whereKey($row->plan_line_id)
                        ->whereDoesntHave('transactions')
                        ->update(['amount_cents' => (int) $snap['total_cents']]);
                }
            }

            if ($line === null) {
                $this->settleEarlyPayment($debt->fresh(['installments.planLine.transactions', 'household']), $transaction->fresh());
            } else {
                $this->settle($line, $transaction->fresh(), (int) $except->id);
            }

            $effect = $effects[(int) $transaction->id] ?? null;

            if ($effect === null) {
                continue;
            }

            $credit = $debt->fresh(['installments.planLine.transactions', 'household']);
            app(EarlyPayoff::class)->rememberEffect($credit, $effect);
            $this->applyEarlyRemainder($credit, $transaction->fresh(), $effect);
        }
    }

    /**
     * The schedule choice saved with an early payment that rewrote later rows.
     */
    public function storedEarlyEffect(Debt $debt, Transaction $transaction): ?string
    {
        foreach ($debt->prepay_log ?? [] as $item) {
            $effect = $item['effect'] ?? null;

            if ((int) ($item['transaction_id'] ?? 0) !== (int) $transaction->id || ($item['rows'] ?? []) === []) {
                continue;
            }

            if ($effect === EarlyPayoff::EFFECT_PAYMENT || $effect === EarlyPayoff::EFFECT_TERM) {
                return $effect;
            }
        }

        return null;
    }

    private function reopenDaily(Debt $debt, DebtInstallment $installment, Transaction $transaction): void
    {
        $asOf = CarbonImmutable::parse($transaction->occurred_on)->startOfDay();

        DB::transaction(function () use ($debt, $installment, $asOf): void {
            $debt->update([
                'principal_cents' => (int) $installment->principal_before_cents,
                'accrued_cents' => (int) $installment->interest_cents + (int) $debt->accrued_cents,
                'interest_through' => $asOf->toDateString(),
            ]);
            $installment->update(['paid_transaction_id' => null]);
        });
    }

    /**
     * @return array{principal_cents: int, accrued_cents: int, interest_through: ?string}
     */
    private function dailyState(Debt $debt): array
    {
        return [
            'principal_cents' => (int) $debt->principal_cents,
            'accrued_cents' => (int) $debt->accrued_cents,
            'interest_through' => $debt->interest_through?->toDateString(),
        ];
    }

    /**
     * Extra principal shortens the term from the end. Surviving installments keep their payment.
     * A schedule-mode row that no longer covers a full installment becomes the smaller final payment.
     *
     * @param  array{principal_cents: int, accrued_cents: int, interest_through: ?string}|null  $dailyState
     */
    private function closesCredit(Debt $debt, Transaction $transaction): bool
    {
        $quote = app(EarlyPayoff::class)->quote(
            $debt->loadMissing(['installments.planLine.transactions', 'household']),
            CarbonImmutable::parse($transaction->occurred_on)->startOfDay(),
            $transaction,
        );

        return $quote['total_cents'] > 0 && (int) $transaction->amount_cents >= $quote['total_cents'];
    }

    private function closeCredit(Debt $debt, DebtInstallment $installment, Transaction $transaction): void
    {
        $asOf = CarbonImmutable::parse($transaction->occurred_on)->startOfDay();
        $quote = app(EarlyPayoff::class)->quote($debt, $asOf, $transaction);
        $daily = $debt->usesDailyInterest();
        $dailyState = $daily ? $this->dailyState($debt) : null;
        $futurePrincipal = (int) $debt->installments()->where('sequence', '>', $installment->sequence)->sum('principal_cents');

        $closedRow = [
            'id' => (int) $installment->id,
            'plan_line_id' => $installment->plan_line_id !== null ? (int) $installment->plan_line_id : null,
            'principal_before_cents' => (int) $installment->principal_before_cents,
            'principal_cents' => (int) $installment->principal_cents,
            'interest_cents' => (int) $installment->interest_cents,
            'other_cents' => (int) $installment->other_cents,
            'fee_cents' => (int) $installment->fee_cents,
            'total_cents' => (int) $installment->total_cents,
        ];

        DB::transaction(function () use ($debt, $installment, $transaction, $asOf, $quote, $daily, $dailyState, $futurePrincipal, $closedRow): void {
            if ($daily) {
                $debt->update([
                    'principal_cents' => 0,
                    'accrued_cents' => 0,
                    'interest_through' => $asOf->toDateString(),
                ]);
            }

            $installment->update([
                'principal_cents' => $quote['principal_cents'],
                'interest_cents' => $quote['interest_cents'],
                'fee_cents' => $quote['fee_cents'],
                'total_cents' => $quote['total_cents'],
                'paid_transaction_id' => $transaction->id,
            ]);

            $this->absorbExtraPrincipal(
                $debt,
                (int) $installment->sequence,
                max($futurePrincipal, $quote['principal_cents']),
                $transaction,
                $daily,
                $dailyState,
            );

            $debt->refresh();
            $log = $debt->prepay_log ?? [];

            if ($log !== []) {
                $log[array_key_last($log)]['closed_row'] = $closedRow;
                $debt->update(['prepay_log' => $log]);
            }
        });
    }

    private function absorbExtraPrincipal(Debt $debt, int $afterSequence, int $extra, Transaction $transaction, bool $daily, ?array $dailyState = null): void
    {
        if ($this->prepayCovers($debt, $transaction)) {
            return;
        }

        $rows = $debt->installments()->where('sequence', '>', $afterSequence)->orderBy('sequence')->get();
        $extra = max(0, $extra);

        if ($rows->isNotEmpty() && $extra > 0) {
            $cap = $daily
                ? (int) $rows->sum('principal_before_cents')
                : (int) $rows->sum('principal_cents');
            $extra = min($extra, $cap);
        }

        $snapshot = [];
        $reduce = $extra > 0 && app(EarlyPayoff::class)->effectFor($debt) === EarlyPayoff::EFFECT_PAYMENT;
        $balanceBefore = $daily
            ? max(0, (int) $debt->principal_cents)
            : max(0, (int) ($rows->first(fn (DebtInstallment $row): bool => (int) $row->total_cents > 0)?->principal_before_cents ?? 0) - $extra);

        foreach ($rows as $row) {
            $snapshot[] = [
                'id' => (int) $row->id,
                'plan_line_id' => $row->plan_line_id !== null ? (int) $row->plan_line_id : null,
                'principal_before_cents' => (int) $row->principal_before_cents,
                'principal_cents' => (int) $row->principal_cents,
                'interest_cents' => (int) $row->interest_cents,
                'other_cents' => (int) $row->other_cents,
                'fee_cents' => (int) $row->fee_cents,
                'total_cents' => (int) $row->total_cents,
            ];

            if ($reduce || $extra <= 0) {
                continue;
            }

            $row->principal_before_cents = max(0, (int) $row->principal_before_cents - $extra);

            if ((int) $row->principal_before_cents <= 0) {
                $this->clearInstallment($row);

                continue;
            }

            if (! $daily && (int) $row->principal_before_cents < (int) $row->principal_cents) {
                $cut = (int) $row->principal_cents - (int) $row->principal_before_cents;
                $row->principal_cents = (int) $row->principal_before_cents;
                $row->total_cents = max(0, (int) $row->total_cents - $cut);
                $row->save();

                if ($row->plan_line_id !== null) {
                    PlanLine::query()
                        ->whereKey($row->plan_line_id)
                        ->whereDoesntHave('transactions')
                        ->update(['amount_cents' => (int) $row->total_cents]);
                }

                continue;
            }

            $row->save();
        }

        if ($daily && ! $reduce && (int) $debt->fresh()->principal_cents > 0) {
            $this->overlayDailyForecast($debt->fresh(['installments.planLine.transactions', 'household']));
        }

        if ($reduce) {
            $asOf = CarbonImmutable::parse($transaction->occurred_on)->startOfDay();
            $next = $debt->installments()->where('sequence', $afterSequence)->first();
            $draft = $this->previewEarlyTail($debt->fresh(['installments.planLine.transactions']), $next, $extra, $balanceBefore, $asOf, EarlyPayoff::EFFECT_PAYMENT);
            $this->writeEarlyRows($debt, $draft['rows']);
        }

        $log = $debt->prepay_log ?? [];
        $entry = [
            'transaction_id' => (int) $transaction->id,
            'daily' => $daily,
            'effect' => app(EarlyPayoff::class)->effectFor($debt),
            'rows' => $snapshot,
        ];

        if ($daily && $dailyState !== null) {
            $entry['principal_cents'] = $dailyState['principal_cents'];
            $entry['accrued_cents'] = $dailyState['accrued_cents'];
            $entry['interest_through'] = $dailyState['interest_through'];
        }

        $log[] = $entry;
        $debt->update(['prepay_log' => $log]);
    }

    private function closesWith(Debt $debt, Transaction $transaction): bool
    {
        foreach ($debt->prepay_log ?? [] as $item) {
            if ((int) ($item['transaction_id'] ?? 0) === (int) $transaction->id) {
                return isset($item['closed_row']) && is_array($item['closed_row']);
            }
        }

        return false;
    }

    /**
     * @return array{principal_cents: int, accrued_cents: int, interest_through: ?string}|null
     */
    private function dailySnapshot(Debt $debt, Transaction $transaction): ?array
    {
        foreach ($debt->prepay_log ?? [] as $item) {
            if ((int) ($item['transaction_id'] ?? 0) !== (int) $transaction->id || ! ($item['daily'] ?? false)) {
                continue;
            }

            if (! array_key_exists('principal_cents', $item)) {
                return null;
            }

            return [
                'principal_cents' => (int) $item['principal_cents'],
                'accrued_cents' => (int) ($item['accrued_cents'] ?? 0),
                'interest_through' => $item['interest_through'] ?? null,
            ];
        }

        return null;
    }

    private function prepayCovers(Debt $debt, Transaction $transaction): bool
    {
        foreach ($debt->prepay_log ?? [] as $item) {
            if ((int) ($item['transaction_id'] ?? 0) !== (int) $transaction->id) {
                continue;
            }

            if (($item['rows'] ?? []) !== [] || isset($item['closed_row'])) {
                return true;
            }
        }

        return false;
    }

    private function undoPrepay(Transaction $transaction): bool
    {
        $installment = $transaction->plan_line_id
            ? DebtInstallment::query()->where('plan_line_id', $transaction->plan_line_id)->first()
            : null;
        $debt = $installment?->debt;

        if ($debt === null) {
            $debt = DebtInstallment::query()->where('paid_transaction_id', $transaction->id)->first()?->debt;
        }

        $debt ??= $this->debtForPayment($transaction);

        if ($debt === null || ! $this->prepayCovers($debt, $transaction)) {
            return false;
        }

        $kept = [];
        $mine = [];

        foreach ($debt->prepay_log ?? [] as $item) {
            if ((int) ($item['transaction_id'] ?? 0) === (int) $transaction->id) {
                $mine[] = $item;

                continue;
            }

            $kept[] = $item;
        }

        if ($mine === []) {
            return false;
        }

        $entry = $mine[0];

        foreach ($mine as $item) {
            if (($item['rows'] ?? []) !== [] || isset($item['closed_row'])) {
                $entry = $item;
            }
        }

        foreach ($mine as $item) {
            if (array_key_exists('principal_cents', $item) && ($item['daily'] ?? false)) {
                $entry['principal_cents'] = $item['principal_cents'];
                $entry['accrued_cents'] = $item['accrued_cents'] ?? 0;
                $entry['interest_through'] = $item['interest_through'] ?? null;
                $entry['daily'] = true;
                break;
            }
        }

        if (isset($entry['closed_row']) && is_array($entry['closed_row'])) {
            $closed = $entry['closed_row'];
            $closedRow = DebtInstallment::query()->find($closed['id'] ?? 0);

            if ($closedRow !== null) {
                $closedPlanLine = $closed['plan_line_id'] ?? $closedRow->plan_line_id;

                if ($closedPlanLine) {
                    PlanLine::query()
                        ->whereKey($closedPlanLine)
                        ->update(['amount_cents' => (int) $closed['total_cents']]);
                }

                $closedRow->update([
                    'principal_before_cents' => (int) $closed['principal_before_cents'],
                    'principal_cents' => (int) $closed['principal_cents'],
                    'interest_cents' => (int) $closed['interest_cents'],
                    'other_cents' => (int) $closed['other_cents'],
                    'fee_cents' => (int) $closed['fee_cents'],
                    'total_cents' => (int) $closed['total_cents'],
                ]);
            }
        }

        foreach ($entry['rows'] ?? [] as $snap) {
            $row = DebtInstallment::query()->find($snap['id'] ?? 0);

            if ($row === null) {
                continue;
            }

            $planLineId = $snap['plan_line_id'] ?? null;

            if ($planLineId && ! PlanLine::query()->whereKey($planLineId)->exists()) {
                $planLineId = $this->restorePlanLine($debt, $row, $snap);
            } elseif ($planLineId) {
                PlanLine::query()
                    ->whereKey($planLineId)
                    ->whereDoesntHave('transactions')
                    ->update(['amount_cents' => (int) $snap['total_cents']]);
            }

            $row->update([
                'principal_before_cents' => (int) $snap['principal_before_cents'],
                'principal_cents' => (int) $snap['principal_cents'],
                'interest_cents' => (int) $snap['interest_cents'],
                'other_cents' => (int) $snap['other_cents'],
                'fee_cents' => (int) $snap['fee_cents'],
                'total_cents' => (int) $snap['total_cents'],
                'plan_line_id' => $planLineId,
            ]);
        }

        $settlesThis = DebtInstallment::query()->where('paid_transaction_id', $transaction->id)->exists();
        $closed = isset($entry['closed_row']) && is_array($entry['closed_row']);

        if (($entry['daily'] ?? false) && array_key_exists('principal_cents', $entry)) {
            $debt->update([
                'principal_cents' => (int) $entry['principal_cents'],
                'accrued_cents' => (int) ($entry['accrued_cents'] ?? 0),
                'interest_through' => $entry['interest_through'] ?? null,
            ]);
        }

        $debt->update(['prepay_log' => $kept === [] ? null : array_values($kept)]);

        return true;
    }

    /**
     * @param  array{plan_line_id: ?int, total_cents: int}  $snap
     */
    private function restorePlanLine(Debt $debt, DebtInstallment $row, array $snap): ?int
    {
        if ($row->due_on === null) {
            return null;
        }

        $debt->loadMissing('household', 'category');
        $due = CarbonImmutable::parse($row->due_on)->startOfDay();

        if (! $this->showsOnPlan($debt->household, $due)) {
            return null;
        }

        $period = $this->periods->periodFor($debt->household, $due);
        $line = $this->periods->addPlanLine($period, $debt->category, $debt->counterparty, (int) $snap['total_cents'], $due);

        return (int) $line->id;
    }

    /**
     * Forecast rows after a partial early payment, without saving.
     * Daily credits use the same day interest as the card forecast.
     * A schedule credit keeps its stored rows until the current payment is covered.
     *
     * @return list<array<string, mixed>>
     */
    public function previewEarlyForecast(Debt $debt, int $paymentCents, CarbonImmutable $asOf, string $effect, bool $coversInstallment = true): array
    {
        $debt->loadMissing(['installments.planLine.transactions', 'household']);
        $payoff = app(EarlyPayoff::class);
        $quote = $payoff->quote($debt, $asOf);

        if ($paymentCents <= 0 || ($quote['total_cents'] > 0 && $paymentCents >= $quote['total_cents'])) {
            return [];
        }

        if (! $debt->usesDailyInterest()) {
            return $this->previewScheduleForecast($debt, $paymentCents, $asOf, $effect, $coversInstallment);
        }

        $copy = $this->debtAfterEarlyPayment($debt, $paymentCents, $asOf, $quote, $coversInstallment);

        if ($effect === EarlyPayoff::EFFECT_PAYMENT) {
            $next = $debt->installments->first(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0);
            $covered = $coversInstallment && $next !== null && $next->paidCents() + $paymentCents >= (int) $next->total_cents;
            $this->recastDailyCopy($copy, $asOf, ! $covered);
        }

        return app(DailyInterest::class)->forecast($copy, $asOf);
    }

    /**
     * Save the chosen early-payment schedule when the current row stayed open.
     * A covered overpayment is already rewritten by the settlement that recorded the extra principal.
     */
    public function applyEarlyRemainder(Debt $debt, Transaction $transaction, string $effect): void
    {
        if (! $debt->usesDailyInterest()) {
            return;
        }

        $debt->loadMissing(['installments.planLine.transactions', 'household']);

        if ((int) $debt->principal_cents <= 0 && (int) $debt->accrued_cents <= 0) {
            return;
        }

        foreach ($debt->prepay_log ?? [] as $item) {
            if ((int) ($item['transaction_id'] ?? 0) === (int) $transaction->id && ($item['rows'] ?? []) !== []) {
                return;
            }
        }

        $next = $debt->installments->first(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0);

        if ($next === null || $next->isPaid()) {
            return;
        }

        $effect = $effect === EarlyPayoff::EFFECT_PAYMENT ? EarlyPayoff::EFFECT_PAYMENT : EarlyPayoff::EFFECT_TERM;
        $asOf = CarbonImmutable::parse($transaction->occurred_on)->startOfDay();
        $snapshot = [];

        foreach ($debt->installments as $row) {
            if ($row->isPaid() || (int) $row->total_cents <= 0) {
                continue;
            }

            $snapshot[] = [
                'id' => (int) $row->id,
                'plan_line_id' => $row->plan_line_id !== null ? (int) $row->plan_line_id : null,
                'principal_before_cents' => (int) $row->principal_before_cents,
                'principal_cents' => (int) $row->principal_cents,
                'interest_cents' => (int) $row->interest_cents,
                'other_cents' => (int) $row->other_cents,
                'fee_cents' => (int) $row->fee_cents,
                'total_cents' => (int) $row->total_cents,
            ];
        }

        if ($effect === EarlyPayoff::EFFECT_PAYMENT) {
            $this->recastOpenDailyRows($debt, $asOf);
        }

        $this->overlayDailyForecast($debt->fresh(['installments.planLine.transactions', 'household']));

        if ($effect === EarlyPayoff::EFFECT_TERM) {
            $this->dropForecastTail($debt->fresh(['installments.planLine.transactions', 'household']), $asOf);
        }

        $log = $debt->fresh()->prepay_log ?? [];
        $log[] = [
            'transaction_id' => (int) $transaction->id,
            'daily' => true,
            'effect' => $effect,
            'rows' => $snapshot,
        ];
        $debt->update(['prepay_log' => $log]);
    }

    /**
     * Schedule after an early repayment, without saving.
     * Reduce payment keeps the remaining unpaid months and recasts the payment.
     * Shorten term keeps the current tail: extra principal is taken from later rows and empty months drop from the end.
     *
     * @return array{payment_cents: int, months: int, last_on: ?string, balance_cents: int, interest_cents: int, rows: list<array<string, mixed>>}
     */
    public function previewEarlyTail(Debt $debt, ?DebtInstallment $next, int $extra, int $balance, CarbonImmutable $asOf, string $effect): array
    {
        $debt->loadMissing('installments.planLine.transactions');
        $later = $debt->installments
            ->filter(fn (DebtInstallment $row): bool => $next !== null && (int) $row->sequence > (int) $next->sequence && ((int) $row->total_cents > 0 || $row->paidCents() > 0))
            ->sortBy('sequence')
            ->values();

        $rows = $effect === EarlyPayoff::EFFECT_TERM
            ? $this->shortenedEarlyRows($later, $extra, $debt->usesDailyInterest())
            : $this->reducedEarlyRows($debt, $later, max(0, $balance), $asOf);

        $open = array_values(array_filter($rows, fn (array $row): bool => (int) $row['total_cents'] > 0 && empty($row['paid'])));
        $interest = 0;
        $balanceLeft = 0;

        if ($debt->usesDailyInterest() && $effect === EarlyPayoff::EFFECT_PAYMENT) {
            $forecastDebt = $debt->replicate();
            $forecastDebt->id = $debt->id;
            $forecastDebt->setRelation('installments', $debt->installments->map(function (DebtInstallment $row) use ($rows, $next): DebtInstallment {
                $copy = $row->replicate();
                $copy->id = $row->id;
                $copy->paid_transaction_id = $next !== null && (int) $row->id === (int) $next->id ? 1 : $row->paid_transaction_id;

                foreach ($rows as $piece) {
                    if ((int) $piece['id'] === (int) $row->id) {
                        $copy->total_cents = (int) $piece['total_cents'];
                        $copy->fee_cents = (int) $piece['fee_cents'];
                    }
                }

                return $copy;
            }));
            $forecastDebt->principal_cents = max(0, $balance);
            $forecast = app(DailyInterest::class)->forecast($forecastDebt, $asOf);

            foreach ($forecast as $piece) {
                $interest += (int) $piece['interest_cents'];
                $balanceLeft += (int) $piece['total_cents'];
            }

            $first = $forecast[0] ?? null;

            return [
                'payment_cents' => (int) ($first['total_cents'] ?? 0),
                'months' => count($forecast),
                'last_on' => $forecast === [] ? null : ($forecast[array_key_last($forecast)]['due_on'] ?? null),
                'balance_cents' => $balanceLeft,
                'interest_cents' => $interest,
                'rows' => $rows,
            ];
        }

        foreach ($open as $row) {
            $interest += (int) $row['interest_cents'];
            $balanceLeft += max(0, (int) $row['total_cents'] - (int) ($row['paid_cents'] ?? 0));
        }

        if ($debt->usesDailyInterest()) {
            $forecastDebt = $debt->replicate();
            $forecastDebt->principal_cents = max(0, $balance);
            $forecastDebt->setRelation('installments', $debt->installments->map(function (DebtInstallment $row) use ($rows, $next): DebtInstallment {
                $copy = $row->replicate();
                $copy->id = $row->id;

                if ($next !== null && (int) $row->id === (int) $next->id) {
                    $copy->paid_transaction_id = 1;
                }

                foreach ($rows as $piece) {
                    if ((int) $piece['id'] === (int) $row->id) {
                        $copy->total_cents = (int) $piece['total_cents'];
                        $copy->principal_before_cents = (int) $piece['principal_before_cents'];
                        $copy->principal_cents = (int) $piece['principal_cents'];
                        $copy->interest_cents = (int) $piece['interest_cents'];
                    }
                }

                return $copy;
            }));
            $forecast = app(DailyInterest::class)->forecast($forecastDebt, $asOf);
            $interest = 0;
            $balanceLeft = 0;

            foreach ($forecast as $piece) {
                $interest += (int) $piece['interest_cents'];
                $balanceLeft += (int) $piece['total_cents'];
            }

            $open = $forecast;
        }

        $first = $open[0] ?? null;
        $last = $open === [] ? null : $open[array_key_last($open)];

        return [
            'payment_cents' => (int) ($first['total_cents'] ?? 0),
            'months' => count($open),
            'last_on' => is_array($last) ? ($last['due_on'] ?? null) : null,
            'balance_cents' => $balanceLeft,
            'interest_cents' => $interest,
            'rows' => $rows,
        ];
    }

    /**
     * @param  Collection<int, DebtInstallment>  $later
     * @return list<array<string, mixed>>
     */
    private function shortenedEarlyRows(Collection $later, int $extra, bool $daily): array
    {
        $rows = [];

        foreach ($later as $row) {
            $piece = [
                'id' => (int) $row->id,
                'due_on' => $row->due_on?->toDateString(),
                'principal_before_cents' => (int) $row->principal_before_cents,
                'principal_cents' => (int) $row->principal_cents,
                'interest_cents' => (int) $row->interest_cents,
                'other_cents' => (int) $row->other_cents,
                'fee_cents' => (int) $row->fee_cents,
                'total_cents' => (int) $row->total_cents,
                'paid_cents' => $row->paidCents(),
                'paid' => $row->paidCents() > 0,
                'clear' => false,
            ];

            if ($row->paidCents() > 0 || $extra <= 0) {
                $rows[] = $piece;

                continue;
            }

            $piece['principal_before_cents'] = max(0, $piece['principal_before_cents'] - $extra);

            if ($piece['principal_before_cents'] <= 0) {
                $piece['principal_before_cents'] = 0;
                $piece['principal_cents'] = 0;
                $piece['interest_cents'] = 0;
                $piece['other_cents'] = 0;
                $piece['fee_cents'] = 0;
                $piece['total_cents'] = 0;
                $piece['clear'] = true;
                $rows[] = $piece;

                continue;
            }

            if (! $daily && $piece['principal_before_cents'] < $piece['principal_cents']) {
                $cut = $piece['principal_cents'] - $piece['principal_before_cents'];
                $piece['principal_cents'] = $piece['principal_before_cents'];
                $piece['total_cents'] = max(0, $piece['total_cents'] - $cut);
            }

            $rows[] = $piece;
        }

        return $rows;
    }

    /**
     * @param  Collection<int, DebtInstallment>  $later
     * @return list<array<string, mixed>>
     */
    private function reducedEarlyRows(Debt $debt, Collection $later, int $balance, CarbonImmutable $asOf): array
    {
        $locked = $later->filter(fn (DebtInstallment $row): bool => $row->paidCents() > 0)->values();
        $open = $later->filter(fn (DebtInstallment $row): bool => $row->paidCents() === 0 && (int) $row->total_cents > 0)->values();
        $rows = [];

        foreach ($locked as $row) {
            $rows[] = [
                'id' => (int) $row->id,
                'due_on' => $row->due_on?->toDateString(),
                'principal_before_cents' => (int) $row->principal_before_cents,
                'principal_cents' => (int) $row->principal_cents,
                'interest_cents' => (int) $row->interest_cents,
                'other_cents' => (int) $row->other_cents,
                'fee_cents' => (int) $row->fee_cents,
                'total_cents' => (int) $row->total_cents,
                'paid_cents' => $row->paidCents(),
                'paid' => true,
                'clear' => false,
            ];
        }

        if ($open->isEmpty() || $balance <= 0) {
            foreach ($open as $row) {
                $rows[] = [
                    'id' => (int) $row->id,
                    'due_on' => $row->due_on?->toDateString(),
                    'principal_before_cents' => 0,
                    'principal_cents' => 0,
                    'interest_cents' => 0,
                    'other_cents' => 0,
                    'fee_cents' => 0,
                    'total_cents' => 0,
                    'paid_cents' => 0,
                    'paid' => false,
                    'clear' => true,
                ];
            }

            return $rows;
        }

        $lockedPrincipal = (int) $locked
            ->filter(fn (DebtInstallment $row): bool => ! $row->isPaid())
            ->sum('principal_cents');
        $recast = max(0, $balance - ($debt->usesDailyInterest() ? 0 : $lockedPrincipal));
        $rateDay = $open->first()?->due_on === null ? $asOf : CarbonImmutable::parse($open->first()->due_on)->startOfDay();
        $rate = $debt->annualRateOn($rateDay);
        $draft = $debt->usesDailyInterest()
            ? $this->dailyTermDraft($recast, $open->count(), $rate, (int) $debt->monthly_fee_cents, (int) $debt->residual_cents)
            : $this->scheduleTermDraft(
                $debt,
                $open->first(),
                $recast,
                $open->count(),
                $rate,
                null,
                (int) $debt->monthly_fee_cents,
                $open->map(fn (DebtInstallment $row): ?string => $row->due_on?->toDateString())->all(),
            );

        foreach ($open->values() as $index => $row) {
            $piece = $draft[$index] ?? null;

            if ($piece === null) {
                $rows[] = [
                    'id' => (int) $row->id,
                    'due_on' => $row->due_on?->toDateString(),
                    'principal_before_cents' => 0,
                    'principal_cents' => 0,
                    'interest_cents' => 0,
                    'other_cents' => 0,
                    'fee_cents' => 0,
                    'total_cents' => 0,
                    'paid_cents' => 0,
                    'paid' => false,
                    'clear' => true,
                ];

                continue;
            }

            $rows[] = [
                'id' => (int) $row->id,
                'due_on' => $row->due_on?->toDateString(),
                'principal_before_cents' => $debt->usesDailyInterest() ? (int) $row->principal_before_cents : (int) $piece['principal_before_cents'],
                'principal_cents' => $debt->usesDailyInterest() ? (int) $row->principal_cents : (int) $piece['principal_cents'],
                'interest_cents' => $debt->usesDailyInterest() ? (int) $row->interest_cents : (int) $piece['interest_cents'],
                'other_cents' => (int) ($piece['other_cents'] ?? $row->other_cents),
                'fee_cents' => (int) $piece['fee_cents'],
                'total_cents' => (int) $piece['total_cents'],
                'paid_cents' => 0,
                'paid' => false,
                'clear' => false,
            ];
        }

        if ($debt->usesDailyInterest()) {
            $forecastDebt = $debt->replicate();
            $forecastDebt->id = $debt->id;
            $forecastDebt->principal_cents = max(0, $balance);
            $forecastDebt->setRelation('installments', $debt->installments->map(function (DebtInstallment $row) use ($rows): DebtInstallment {
                $copy = $row->replicate();
                $copy->id = $row->id;

                foreach ($rows as $piece) {
                    if ((int) $piece['id'] === (int) $row->id) {
                        $copy->total_cents = (int) $piece['total_cents'];
                        $copy->fee_cents = (int) $piece['fee_cents'];
                    }
                }

                return $copy;
            }));
            $forecast = [];

            foreach (app(DailyInterest::class)->forecast($forecastDebt, $asOf) as $piece) {
                $forecast[(int) $piece['id']] = $piece;
            }

            foreach ($rows as $index => $piece) {
                $daily = $forecast[(int) $piece['id']] ?? null;

                if ($daily === null || ! empty($piece['paid'])) {
                    continue;
                }

                $rows[$index]['principal_before_cents'] = (int) $daily['principal_before_cents'];
                $rows[$index]['principal_cents'] = (int) $daily['principal_cents'];
                $rows[$index]['interest_cents'] = (int) $daily['interest_cents'];
                $rows[$index]['total_cents'] = (int) $daily['total_cents'];
            }
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function writeEarlyRows(Debt $debt, array $rows): void
    {
        $debt->loadMissing(['household', 'category', 'installments']);

        foreach ($rows as $piece) {
            $row = $debt->installments->firstWhere('id', $piece['id']);

            if ($row === null || ! empty($piece['paid'])) {
                continue;
            }

            if (! empty($piece['clear']) || (int) $piece['total_cents'] <= 0) {
                $this->clearInstallment($row);

                continue;
            }

            $row->update([
                'principal_before_cents' => (int) $piece['principal_before_cents'],
                'principal_cents' => (int) $piece['principal_cents'],
                'interest_cents' => (int) $piece['interest_cents'],
                'other_cents' => (int) $piece['other_cents'],
                'fee_cents' => (int) $piece['fee_cents'],
                'total_cents' => (int) $piece['total_cents'],
            ]);
            $this->syncTermPlanLine($debt, $row->fresh());
        }
    }

    private function rewriteTail(Debt $debt, int $afterSequence, int $balance): void
    {
        $later = $debt->installments()->where('sequence', '>', $afterSequence)->orderBy('sequence')->get();

        if ($later->isEmpty()) {
            return;
        }

        if ($debt->schedule === 'minimum') {
            $this->rewriteMinimum($debt, $afterSequence, $balance, $later);

            return;
        }

        $draft = [];

        if ($balance > 0) {
            $firstDue = $later->first()->due_on ? CarbonImmutable::parse($later->first()->due_on) : null;
            $issuance = (int) $later->first()->sequence === 1 ? (int) $debt->issuance_fee_cents : 0;
            $residual = (int) $debt->residual_cents;
            $periods = $later->count();

            if ($residual > 0 && $periods > 1) {
                $periods--;
            }

            $draft = $this->draft($balance, 'parts', $periods, $firstDue, (int) $debt->annual_rate_bps, CarbonImmutable::now(), (int) $debt->monthly_fee_cents, $issuance, $residual);
        }

        foreach ($later->values() as $index => $row) {
            $next = $draft[$index] ?? null;

            if ($next === null || (int) $next['total_cents'] <= 0) {
                $this->clearInstallment($row);

                continue;
            }

            $row->update([
                'principal_before_cents' => $next['principal_before_cents'],
                'principal_cents' => $next['principal_cents'],
                'interest_cents' => $next['interest_cents'],
                'other_cents' => $next['other_cents'],
                'fee_cents' => $next['fee_cents'],
                'total_cents' => $next['total_cents'],
            ]);

            if ($row->plan_line_id !== null) {
                PlanLine::query()
                    ->whereKey($row->plan_line_id)
                    ->whereDoesntHave('transactions')
                    ->update(['amount_cents' => $next['total_cents']]);
            }
        }
    }

    /**
     * Минимум: 3 % непогашенной основной суммы плюс проценты за дни с прошлой даты. Пол 20 €, последний платёж закрывает остаток.
     *
     * @return list<array{sequence: int, due_on: string, principal_before_cents: int, principal_cents: int, interest_cents: int, other_cents: int, fee_cents: int, total_cents: int}>
     */
    public function minimumInstallments(int $principalCents, int $annualBps, CarbonImmutable $openedOn, CarbonImmutable $firstDue): array
    {
        $balance = max(0, $principalCents);
        $previous = $openedOn->startOfDay();
        $due = $firstDue->startOfDay();
        $rows = [];

        for ($sequence = 1; $balance > 0 && $sequence <= 360; $sequence++) {
            $days = $previous->diff($due)->days;
            $split = $this->minimumSplit($balance, $annualBps, (int) $days);
            $rows[] = [
                'sequence' => $sequence,
                'due_on' => $due->toDateString(),
                'principal_before_cents' => $balance,
                'principal_cents' => $split['principal'],
                'interest_cents' => $split['interest'],
                'other_cents' => 0,
                'fee_cents' => 0,
                'total_cents' => $split['total'],
            ];
            $balance -= $split['principal'];
            $previous = $due;
            $due = $due->addMonthsNoOverflow(1);
        }

        return $rows;
    }

    /**
     * @param  Collection<int, DebtInstallment>  $later
     */
    private function rewriteMinimum(Debt $debt, int $afterSequence, int $balance, $later): void
    {
        $previous = $debt->installments()->where('sequence', $afterSequence)->first()?->due_on;
        $cursor = $previous ? CarbonImmutable::parse($previous)->startOfDay() : ($debt->opened_on?->startOfDay() ?? CarbonImmutable::now()->startOfDay());

        foreach ($later->values() as $row) {
            if ($balance <= 0 || $row->due_on === null) {
                $this->clearInstallment($row);

                continue;
            }

            $due = CarbonImmutable::parse($row->due_on)->startOfDay();
            $split = $this->minimumSplit($balance, (int) $debt->annual_rate_bps, (int) $cursor->diff($due)->days);
            $row->update([
                'principal_before_cents' => $balance,
                'principal_cents' => $split['principal'],
                'interest_cents' => $split['interest'],
                'other_cents' => 0,
                'fee_cents' => 0,
                'total_cents' => $split['total'],
            ]);

            if ($row->plan_line_id !== null) {
                PlanLine::query()
                    ->whereKey($row->plan_line_id)
                    ->whereDoesntHave('transactions')
                    ->update(['amount_cents' => $split['total']]);
            }

            $balance -= $split['principal'];
            $cursor = $due;
        }
    }

    /**
     * @return array{principal: int, interest: int, total: int}
     */
    private function minimumSplitInterest(int $balance, int $interest): array
    {
        $slice = (int) round($balance * 300 / 10_000);
        $obligations = $balance + $interest;
        $formula = $interest + $slice;

        if ($obligations <= $formula || $obligations <= 2000) {
            return ['principal' => $balance, 'interest' => $interest, 'total' => $obligations];
        }

        if ($formula < 2000) {
            return ['principal' => 2000 - $interest, 'interest' => $interest, 'total' => 2000];
        }

        return ['principal' => $slice, 'interest' => $interest, 'total' => $formula];
    }

    /**
     * @return array{principal: int, interest: int, total: int}
     */
    private function minimumSplit(int $balance, int $annualBps, int $days): array
    {
        $interest = $balance > 0 && $annualBps > 0 && $days > 0
            ? (int) round($balance * $annualBps * $days / 36_500_000)
            : 0;
        $slice = (int) round($balance * 300 / 10_000);
        $obligations = $balance + $interest;
        $formula = $interest + $slice;

        if ($obligations <= $formula || $obligations <= 2000) {
            return ['principal' => $balance, 'interest' => $interest, 'total' => $obligations];
        }

        if ($formula < 2000) {
            return ['principal' => 2000 - $interest, 'interest' => $interest, 'total' => 2000];
        }

        return ['principal' => $slice, 'interest' => $interest, 'total' => $formula];
    }

    private function clearInstallment(DebtInstallment $row): void
    {
        if ($row->plan_line_id !== null) {
            $deleted = PlanLine::query()
                ->whereKey($row->plan_line_id)
                ->whereDoesntHave('transactions')
                ->delete();

            if ($deleted > 0) {
                $row->plan_line_id = null;
            }
        }

        $row->update([
            'plan_line_id' => $row->plan_line_id,
            'principal_before_cents' => 0,
            'principal_cents' => 0,
            'interest_cents' => 0,
            'other_cents' => 0,
            'fee_cents' => 0,
            'total_cents' => 0,
        ]);
    }

    /**
     * Неоплаченные строки с даты смены, включая обнулённые хвосты, которые можно занять снова.
     *
     * @return Collection<int, DebtInstallment>
     */
    private function termWindow(Debt $debt, ?CarbonImmutable $effectiveOn): Collection
    {
        $debt->loadMissing('installments.planLine.transactions');

        return $debt->installments
            ->filter(function (DebtInstallment $row) use ($effectiveOn): bool {
                if ($row->paid_transaction_id !== null) {
                    return false;
                }

                if ((int) $row->total_cents > 0 && $row->paidCents() >= (int) $row->total_cents) {
                    return false;
                }

                if ($effectiveOn !== null && $row->due_on !== null && $row->due_on->toDateString() < $effectiveOn->toDateString()) {
                    return false;
                }

                return (int) $row->total_cents > 0 || ($row->paidCents() === 0 && $row->plan_line_id === null);
            })
            ->sortBy([
                ['sequence', 'asc'],
                ['id', 'asc'],
            ])
            ->values();
    }

    /**
     * @param  Collection<int, DebtInstallment>  $slots
     * @param  Collection<int, DebtInstallment>  $active
     * @return list<array{id: ?int, sequence: int, due_on: ?string, principal_before_cents: int, principal_cents: int, interest_cents: int, fee_cents: int, other_cents: int, total_cents: int, clear: bool}>
     */
    private function buildTermRows(Debt $debt, Collection $slots, Collection $active, Collection $locked, int $remainingMonths, int $annualBps, ?CarbonImmutable $effectiveOn, int $fee): array
    {
        $dues = [];
        $cursor = $locked->last()?->due_on === null ? null : CarbonImmutable::parse($locked->last()->due_on)->startOfDay();

        foreach ($slots as $slot) {
            if (count($dues) >= $remainingMonths) {
                break;
            }

            $dues[] = $slot->due_on?->toDateString();
            $cursor = $slot->due_on === null ? $cursor : CarbonImmutable::parse($slot->due_on)->startOfDay();
        }

        $lockedDue = $locked->last()?->due_on === null ? null : CarbonImmutable::parse($locked->last()->due_on)->startOfDay();

        if ($lockedDue !== null && ($cursor === null || $lockedDue->greaterThan($cursor))) {
            $cursor = $lockedDue;
        }

        while (count($dues) < $remainingMonths) {
            $cursor = $cursor?->addMonthsNoOverflow(1);
            $dues[] = $cursor?->toDateString();
        }

        $anchor = $active->first() ?? $slots->first();

        if ($anchor === null) {
            return [];
        }

        if ($debt->usesDailyInterest()) {
            $balance = max(0, (int) $debt->principal_cents);
        } else {
            $balance = (int) $anchor->principal_before_cents;
        }

        $draft = $debt->usesDailyInterest()
            ? $this->dailyTermDraft($balance, $remainingMonths, $annualBps, $fee, (int) $debt->residual_cents)
            : $this->scheduleTermDraft($debt, $anchor, $balance, $remainingMonths, $annualBps, $effectiveOn, $fee, $dues);

        $rows = [];
        $nextSequence = (int) $debt->installments->max('sequence') + 1;

        foreach ($draft as $index => $piece) {
            $slot = $slots->get($index);
            $rows[] = [
                'id' => $slot?->id,
                'sequence' => $slot !== null ? (int) $slot->sequence : $nextSequence++,
                'due_on' => $dues[$index] ?? null,
                'principal_before_cents' => $piece['principal_before_cents'],
                'principal_cents' => $piece['principal_cents'],
                'interest_cents' => $piece['interest_cents'],
                'fee_cents' => $piece['fee_cents'],
                'other_cents' => $piece['other_cents'],
                'total_cents' => $piece['total_cents'],
                'clear' => false,
            ];
        }

        foreach ($slots->slice($remainingMonths) as $slot) {
            if ((int) $slot->total_cents <= 0 && $slot->plan_line_id === null) {
                continue;
            }

            $rows[] = [
                'id' => $slot->id,
                'sequence' => (int) $slot->sequence,
                'due_on' => $slot->due_on?->toDateString(),
                'principal_before_cents' => 0,
                'principal_cents' => 0,
                'interest_cents' => 0,
                'fee_cents' => 0,
                'other_cents' => 0,
                'total_cents' => 0,
                'clear' => true,
            ];
        }

        return $rows;
    }

    /**
     * @param  list<?string>  $dues
     * @return list<array{principal_before_cents: int, principal_cents: int, interest_cents: int, fee_cents: int, other_cents: int, total_cents: int}>
     */
    private function scheduleTermDraft(Debt $debt, DebtInstallment $anchor, int $balance, int $remainingMonths, int $annualBps, ?CarbonImmutable $effectiveOn, int $fee, array $dues): array
    {
        if ($debt->schedule === 'minimum') {
            return $this->minimumTermDraft($debt, $anchor, $balance, $remainingMonths, $annualBps, $effectiveOn, $fee, $dues);
        }

        $calculator = app(CreditCalculator::class);
        $residual = min(max(0, (int) $debt->residual_cents), max(0, $balance));
        $buyout = $residual > 0 && $remainingMonths > 1;
        $amortizing = $buyout ? $remainingMonths - 1 : $remainingMonths;
        $payment = $calculator->annuity($balance - ($buyout ? $residual : 0), $amortizing, $annualBps)
            + $calculator->interest($buyout ? $residual : 0, $annualBps);
        $rows = [];
        $previousDue = $this->termWindowStart($debt, $anchor);
        $lumpDays = $remainingMonths === 1 ? $this->lumpDays($debt, $anchor) : null;

        for ($index = 0; $index < $remainingMonths; $index++) {
            $dueOn = $dues[$index] ?? null;
            $issuance = (int) $anchor->sequence === 1 && $index === 0 ? (int) $debt->issuance_fee_cents : 0;

            if ($balance <= 0) {
                break;
            }

            if ($buyout && $index === $remainingMonths - 1) {
                $rows[] = [
                    'principal_before_cents' => $balance,
                    'principal_cents' => $balance,
                    'interest_cents' => 0,
                    'fee_cents' => $fee,
                    'other_cents' => 0,
                    'total_cents' => $balance + $fee,
                ];
                $balance = 0;

                continue;
            }

            $due = $dueOn === null ? null : CarbonImmutable::parse($dueOn)->startOfDay();
            $interest = $index === 0
                ? $this->termOpeningInterest($debt, $anchor, $balance, $annualBps, $effectiveOn, $lumpDays)
                : $calculator->interest($balance, $annualBps);
            $floor = $buyout ? $residual : 0;
            $room = max(0, $balance - $floor);

            if ($index === $amortizing - 1) {
                $principal = $room;
                $dueAmount = $principal + $interest;
            } else {
                $slice = $payment - $interest;
                $principal = $slice > 0 ? min($room, $slice) : 0;
                $dueAmount = $principal + $interest;
            }

            $rows[] = [
                'principal_before_cents' => $balance,
                'principal_cents' => $principal,
                'interest_cents' => $interest,
                'fee_cents' => $fee,
                'other_cents' => $issuance,
                'total_cents' => $dueAmount + $fee + $issuance,
            ];
            $balance -= $principal;
            $previousDue = $due ?? $previousDue;
        }

        return $rows;
    }

    /**
     * @param  list<?string>  $dues
     * @return list<array{principal_before_cents: int, principal_cents: int, interest_cents: int, fee_cents: int, other_cents: int, total_cents: int}>
     */
    private function minimumTermDraft(Debt $debt, DebtInstallment $anchor, int $balance, int $remainingMonths, int $annualBps, ?CarbonImmutable $effectiveOn, int $fee, array $dues): array
    {
        $previous = $this->minimumCursor($debt, $anchor) ?? $this->termWindowStart($debt, $anchor);
        $rows = [];

        for ($index = 0; $index < $remainingMonths && $balance > 0; $index++) {
            $dueOn = $dues[$index] ?? null;

            if ($dueOn === null || $previous === null) {
                break;
            }

            $due = CarbonImmutable::parse($dueOn)->startOfDay();
            $splitInterest = $index === 0 ? $this->splitInterest($debt, $anchor, $annualBps, $effectiveOn) : null;
            $split = $splitInterest !== null
                ? $this->minimumSplitInterest($balance, $splitInterest)
                : $this->minimumSplit($balance, $annualBps, (int) $previous->diff($due)->days);

            if ($index === $remainingMonths - 1 && $split['principal'] < $balance) {
                $split = [
                    'principal' => $balance,
                    'interest' => $split['interest'],
                    'total' => $balance + $split['interest'],
                ];
            }

            $rows[] = [
                'principal_before_cents' => $balance,
                'principal_cents' => $split['principal'],
                'interest_cents' => $split['interest'],
                'fee_cents' => $fee,
                'other_cents' => 0,
                'total_cents' => $split['total'] + $fee,
            ];
            $balance -= $split['principal'];
            $previous = $due;
        }

        return $rows;
    }

    /**
     * @return list<array{principal_before_cents: int, principal_cents: int, interest_cents: int, fee_cents: int, other_cents: int, total_cents: int}>
     */
    private function dailyTermDraft(int $balance, int $remainingMonths, int $annualBps, int $fee, int $residualCents = 0): array
    {
        $residual = min(max(0, $residualCents), max(0, $balance));
        $buyout = $residual > 0 && $remainingMonths > 1;
        $amortizing = $buyout ? $remainingMonths - 1 : $remainingMonths;
        $payment = app(CreditCalculator::class)->annuity(max(0, $balance - ($buyout ? $residual : 0)), max(1, $amortizing), $annualBps)
            + app(CreditCalculator::class)->interest($buyout ? $residual : 0, $annualBps);
        $rows = [];

        for ($index = 0; $index < $remainingMonths; $index++) {
            if ($buyout && $index === $remainingMonths - 1) {
                $rows[] = [
                    'principal_before_cents' => $residual,
                    'principal_cents' => $residual,
                    'interest_cents' => 0,
                    'fee_cents' => $fee,
                    'other_cents' => 0,
                    'total_cents' => $residual + $fee,
                ];

                continue;
            }

            $rows[] = [
                'principal_before_cents' => $balance,
                'principal_cents' => 0,
                'interest_cents' => 0,
                'fee_cents' => $fee,
                'other_cents' => 0,
                'total_cents' => $payment + $fee,
            ];
        }

        return $rows;
    }

    private function termOpeningInterest(Debt $debt, DebtInstallment $anchor, int $balance, int $annualBps, ?CarbonImmutable $effectiveOn, ?int $lumpDays): int
    {
        $split = $this->splitInterest($debt, $anchor, $annualBps, $effectiveOn);

        if ($split !== null) {
            return $split;
        }

        if ($lumpDays !== null) {
            return $annualBps === 0 || $lumpDays === 0 ? 0 : (int) round($balance * $annualBps * $lumpDays / 36_000_000);
        }

        return app(CreditCalculator::class)->interest($balance, $annualBps);
    }

    private function termWindowStart(Debt $debt, DebtInstallment $anchor): ?CarbonImmutable
    {
        return $this->interestWindowStart($debt, $anchor);
    }

    /**
     * @param  list<array{id: ?int, sequence: int, due_on: ?string, principal_before_cents: int, principal_cents: int, interest_cents: int, fee_cents: int, other_cents: int, total_cents: int, clear: bool}>  $rows
     */
    private function writeTermRows(Debt $debt, array $rows, ?CarbonImmutable $from = null): void
    {
        $debt->loadMissing(['household', 'category', 'installments']);

        foreach ($rows as $piece) {
            if ($piece['clear']) {
                $slot = $debt->installments->firstWhere('id', $piece['id']);

                if ($slot !== null) {
                    $this->clearInstallment($slot);
                }

                continue;
            }

            $fields = [
                'due_on' => $piece['due_on'],
                'principal_before_cents' => $piece['principal_before_cents'],
                'principal_cents' => $piece['principal_cents'],
                'interest_cents' => $piece['interest_cents'],
                'fee_cents' => $piece['fee_cents'],
                'other_cents' => $piece['other_cents'],
                'total_cents' => $piece['total_cents'],
            ];

            if ($piece['id'] !== null) {
                $slot = DebtInstallment::query()->find($piece['id']);

                if ($slot === null) {
                    continue;
                }

                $slot->update($fields);
                $this->syncTermPlanLine($debt, $slot->fresh());

                continue;
            }

            $created = $debt->installments()->create($fields + ['sequence' => $piece['sequence']]);
            $this->syncTermPlanLine($debt, $created);
        }

        if ($debt->usesDailyInterest()) {
            $this->overlayDailyForecast($debt->fresh(['installments.planLine.transactions', 'household']), $from);
        }
    }

    /**
     * @param  array{principal_cents: int, interest_cents: int, fee_cents: int, total_cents: int}  $quote
     */
    private function debtAfterEarlyPayment(Debt $debt, int $paymentCents, CarbonImmutable $asOf, array $quote, bool $coversInstallment = true): Debt
    {
        $split = app(DailyInterest::class)->applyPayment(
            $quote['principal_cents'],
            $quote['interest_cents'],
            max(0, $paymentCents - $quote['fee_cents']),
        );
        $copy = $debt->replicate();
        $copy->id = $debt->id;
        $copy->principal_cents = $split['principal'];
        $copy->accrued_cents = $split['accrued'];
        $copy->interest_through = $asOf->toDateString();
        $copy->setRelation('household', $debt->household);
        $next = $debt->installments->first(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0);
        $covered = $coversInstallment && $next !== null && $next->paidCents() + $paymentCents >= (int) $next->total_cents;
        $closed = $split['principal'] === 0 && $split['accrued'] === 0;
        $copy->setRelation('installments', $debt->installments->map(function (DebtInstallment $row) use ($next, $covered, $closed): DebtInstallment {
            $piece = $row->replicate();
            $piece->id = $row->id;
            $piece->setRelation('planLine', $row->planLine);

            if ($next !== null && (int) $row->id === (int) $next->id && ($covered || $closed)) {
                $piece->paid_transaction_id = 1;
            }

            return $piece;
        }));

        return $copy;
    }

    private function recastDailyCopy(Debt $copy, CarbonImmutable $asOf, bool $keepCurrent = false): void
    {
        $unpaid = $copy->installments
            ->filter(fn (DebtInstallment $row): bool => $row->paid_transaction_id === null && (int) $row->total_cents > 0)
            ->values();

        if ($unpaid->isEmpty()) {
            return;
        }

        $forecast = app(DailyInterest::class)->forecast($copy, $asOf);
        $first = $forecast[0] ?? null;
        $later = $unpaid;

        if ($keepCurrent && $first !== null && (int) $first['id'] === (int) $unpaid->first()->id) {
            $later = $unpaid->slice(1)->values();
            $balance = max(0, (int) $copy->principal_cents - (int) $first['principal_cents']);
        } else {
            $balance = max(0, (int) $copy->principal_cents);
        }

        if ($later->isEmpty()) {
            return;
        }

        $totals = $this->dailyRecastTotals($copy, $later, $balance, $asOf);

        foreach ($copy->installments as $row) {
            if (isset($totals[(int) $row->id])) {
                $row->total_cents = $totals[(int) $row->id]['total_cents'];
                $row->fee_cents = $totals[(int) $row->id]['fee_cents'];
            }
        }
    }

    private function recastOpenDailyRows(Debt $debt, CarbonImmutable $asOf): void
    {
        $copy = $debt->replicate();
        $copy->id = $debt->id;
        $copy->setRelation('household', $debt->household);
        $copy->setRelation('installments', $debt->installments);
        $next = $debt->installments->first(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0);
        $this->recastDailyCopy($copy, $asOf, $next !== null);

        foreach ($copy->installments as $row) {
            if ($row->isPaid() || ($next !== null && (int) $row->id === (int) $next->id)) {
                continue;
            }

            $stored = $debt->installments->firstWhere('id', $row->id);

            if ($stored === null) {
                continue;
            }

            $savedTotal = (int) $stored->getOriginal('total_cents');
            $savedFee = (int) $stored->getOriginal('fee_cents');

            if ($savedTotal === (int) $row->total_cents && $savedFee === (int) $row->fee_cents) {
                continue;
            }

            $stored->update([
                'total_cents' => (int) $row->total_cents,
                'fee_cents' => (int) $row->fee_cents,
            ]);
            $this->syncTermPlanLine($debt, $stored->fresh());
        }
    }

    /**
     * @param  Collection<int, DebtInstallment>  $rows
     * @return array<int, array{total_cents: int, fee_cents: int}>
     */
    private function dailyRecastTotals(Debt $debt, Collection $rows, int $balance, CarbonImmutable $asOf): array
    {
        $rateDay = $rows->first()?->due_on === null ? $asOf : CarbonImmutable::parse($rows->first()->due_on)->startOfDay();
        $draft = $this->dailyTermDraft(
            $balance,
            $rows->count(),
            $debt->annualRateOn($rateDay),
            (int) $debt->monthly_fee_cents,
            (int) $debt->residual_cents,
        );
        $totals = [];

        foreach ($rows->values() as $index => $row) {
            $piece = $draft[$index] ?? null;

            if ($piece === null) {
                continue;
            }

            $totals[(int) $row->id] = [
                'total_cents' => (int) $piece['total_cents'],
                'fee_cents' => (int) $piece['fee_cents'],
            ];
        }

        return $totals;
    }

    private function dropForecastTail(Debt $debt, CarbonImmutable $asOf): void
    {
        $keep = [];

        foreach (app(DailyInterest::class)->forecast($debt, $asOf) as $piece) {
            $keep[(int) $piece['id']] = true;
        }

        $residual = max(0, (int) $debt->residual_cents);
        $last = $debt->installments
            ->filter(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0)
            ->last();

        foreach ($debt->installments as $row) {
            if ($row->isPaid() || $row->hasRecordedPayment() || (int) $row->total_cents <= 0 || isset($keep[(int) $row->id])) {
                continue;
            }

            if ($residual > 0 && $last !== null && (int) $row->id === (int) $last->id && (int) $debt->principal_cents > 0) {
                continue;
            }

            $this->clearInstallment($row);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function previewScheduleForecast(Debt $debt, int $paymentCents, CarbonImmutable $asOf, string $effect, bool $coversInstallment = true): array
    {
        $next = $debt->installments->first(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0);
        $covered = $coversInstallment && $next !== null && $next->paidCents() + $paymentCents >= (int) $next->total_cents;

        if ($next === null || ($coversInstallment && ! $covered)) {
            return $this->openScheduleRows($debt, $next);
        }

        $extra = $coversInstallment
            ? $next->paidCents() + $paymentCents - (int) $next->total_cents
            : $paymentCents;
        $principal = (int) $next->principal_before_cents;
        $laterBefore = (int) ($debt->installments
            ->first(fn (DebtInstallment $row): bool => (int) $row->sequence > (int) $next->sequence && (int) $row->total_cents > 0)
            ?->principal_before_cents ?? 0);
        $balance = $coversInstallment
            ? max(0, $principal - (int) $next->principal_cents - $extra)
            : max(0, $laterBefore - $extra);
        $tail = $this->previewEarlyTail($debt, $next, $extra, $balance, $asOf, $effect);
        $rows = [];

        if (! $coversInstallment) {
            $rows[] = [
                'id' => (int) $next->id,
                'due_on' => $next->due_on?->toDateString(),
                'principal_before_cents' => (int) $next->principal_before_cents,
                'principal_cents' => (int) $next->principal_cents,
                'interest_cents' => (int) $next->interest_cents,
                'fee_cents' => (int) $next->fee_cents,
                'other_cents' => (int) $next->other_cents,
                'total_cents' => (int) $next->total_cents,
                'upcoming' => true,
            ];
        }

        foreach ($tail['rows'] as $piece) {
            if (! empty($piece['paid']) || (int) $piece['total_cents'] <= 0) {
                continue;
            }

            $rows[] = $piece;
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function openScheduleRows(Debt $debt, ?DebtInstallment $next): array
    {
        $rows = [];

        foreach ($debt->installments as $row) {
            if ($row->isPaid() || (int) $row->total_cents <= 0) {
                continue;
            }

            $rows[] = [
                'id' => (int) $row->id,
                'due_on' => $row->due_on?->toDateString(),
                'principal_before_cents' => (int) $row->principal_before_cents,
                'principal_cents' => (int) $row->principal_cents,
                'interest_cents' => (int) $row->interest_cents,
                'fee_cents' => (int) $row->fee_cents,
                'other_cents' => (int) $row->other_cents,
                'total_cents' => (int) $row->total_cents,
                'upcoming' => $next !== null && (int) $row->id === (int) $next->id,
            ];
        }

        return $rows;
    }

    private function overlayDailyForecast(Debt $debt, ?CarbonImmutable $from = null): void
    {
        $forecast = app(DailyInterest::class)->forecast($debt);

        foreach ($forecast as $piece) {
            $row = $debt->installments->firstWhere('id', $piece['id']);

            if (! $row instanceof DebtInstallment || $row->hasRecordedPayment() || $row->isPaid()) {
                continue;
            }

            if ($from !== null && $row->due_on !== null && $row->due_on->toDateString() < $from->toDateString()) {
                continue;
            }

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
    }

    private function syncTermPlanLine(Debt $debt, DebtInstallment $row): void
    {
        if ($row->due_on === null || (int) $row->total_cents <= 0) {
            return;
        }

        $debt->loadMissing(['household', 'category']);
        $due = CarbonImmutable::parse($row->due_on)->startOfDay();

        if ($row->plan_line_id !== null) {
            $line = PlanLine::query()
                ->whereKey($row->plan_line_id)
                ->whereDoesntHave('transactions')
                ->first();

            if ($line === null) {
                return;
            }

            $fields = [
                'amount_cents' => (int) $row->total_cents,
                'expected_on' => $due->toDateString(),
            ];

            if ($this->showsOnPlan($debt->household, $due)) {
                $period = $this->periods->periodFor($debt->household, $due);

                if ((int) $line->period_id !== (int) $period->id) {
                    $fields['period_id'] = $period->id;
                }
            }

            $line->update($fields);

            return;
        }

        if (! $this->showsOnPlan($debt->household, $due)) {
            return;
        }

        $period = $this->periods->periodFor($debt->household, $due);
        $line = $this->periods->addPlanLine($period, $debt->category, $debt->counterparty, (int) $row->total_cents, $due);
        $row->update(['plan_line_id' => $line->id]);
    }

    /**
     * @return array{from: CarbonImmutable, start: CarbonImmutable, end: CarbonImmutable}
     */
    private function forwardLimit(Household $household): array
    {
        $today = CarbonImmutable::now($household->timezone ?: 'Europe/Riga')->startOfDay();
        $current = $this->periods->periodFor($household, $today);
        $start = CarbonImmutable::parse($current->starts_on)->startOfDay();
        $last = $start->addMonthsNoOverflow(6)->startOfDay();

        return [
            'from' => $start,
            'start' => $last,
            'end' => $last->endOfMonth()->startOfDay(),
        ];
    }

    private function showsOnPlan(Household $household, CarbonImmutable $due): bool
    {
        return $due->startOfDay()->toDateString() <= $this->forwardLimit($household)['end']->toDateString();
    }
}
