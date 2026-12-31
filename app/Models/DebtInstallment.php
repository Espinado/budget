<?php

namespace App\Models;

use App\Support\EarlyPayoff;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['debt_id', 'sequence', 'due_on', 'principal_before_cents', 'principal_cents', 'interest_cents', 'other_cents', 'fee_cents', 'total_cents', 'plan_line_id', 'paid_transaction_id'])]
class DebtInstallment extends Model
{
    public function debt(): BelongsTo
    {
        return $this->belongsTo(Debt::class);
    }

    public function planLine(): BelongsTo
    {
        return $this->belongsTo(PlanLine::class);
    }

    public function paidTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'paid_transaction_id');
    }

    public function paidCents(): int
    {
        if ($this->plan_line_id === null) {
            return (int) ($this->paidTransaction?->amount_cents ?? 0);
        }

        $planLine = $this->relationLoaded('planLine')
            ? $this->planLine
            : $this->planLine()->with('transactions')->first();

        if ($planLine === null) {
            return 0;
        }

        $transactions = $planLine->relationLoaded('transactions')
            ? $planLine->transactions
            : $planLine->transactions()->get();

        $this->loadMissing('debt');

        $paid = (int) $transactions
            ->filter(fn (Transaction $transaction): bool => $this->countsTowardInstallment($transaction))
            ->sum('amount_cents');

        if ($this->paid_transaction_id !== null && ! $transactions->contains('id', $this->paid_transaction_id)) {
            $marker = $this->relationLoaded('paidTransaction')
                ? $this->paidTransaction
                : $this->paidTransaction()->first();

            if ($marker !== null && $this->countsTowardInstallment($marker)) {
                $paid += (int) $marker->amount_cents;
            }
        }

        return $paid;
    }

    /**
     * A recorded early payment stays on the loan. It covers this installment only when it closed the row.
     */
    public function countsTowardInstallment(Transaction $transaction): bool
    {
        if ((int) $this->paid_transaction_id === (int) $transaction->id) {
            return true;
        }

        $debt = $this->relationLoaded('debt')
            ? $this->debt
            : $this->debt()->first();

        if ($debt === null) {
            return true;
        }

        foreach ($debt->prepay_log ?? [] as $item) {
            if ((int) ($item['transaction_id'] ?? 0) !== (int) $transaction->id) {
                continue;
            }

            $effect = $item['effect'] ?? null;

            if (($item['rows'] ?? []) !== [] && ($effect === EarlyPayoff::EFFECT_TERM || $effect === EarlyPayoff::EFFECT_PAYMENT)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The row already has a payment, including an early payment that does not reduce this installment.
     */
    public function hasRecordedPayment(): bool
    {
        if ($this->paid_transaction_id !== null || $this->paidCents() > 0) {
            return true;
        }

        if ($this->plan_line_id === null) {
            return false;
        }

        $planLine = $this->relationLoaded('planLine')
            ? $this->planLine
            : $this->planLine()->with('transactions')->first();

        if ($planLine === null) {
            return false;
        }

        $transactions = $planLine->relationLoaded('transactions')
            ? $planLine->transactions
            : $planLine->transactions()->get();

        return $transactions->isNotEmpty();
    }

    public function isPaid(): bool
    {
        return (int) $this->total_cents <= 0
            || $this->paid_transaction_id !== null
            || $this->paidCents() >= (int) $this->total_cents;
    }

    public function outstandingCents(): int
    {
        return max(0, (int) $this->total_cents - $this->paidCents());
    }

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'due_on' => 'date',
            'principal_before_cents' => 'integer',
            'principal_cents' => 'integer',
            'interest_cents' => 'integer',
            'other_cents' => 'integer',
            'fee_cents' => 'integer',
            'total_cents' => 'integer',
        ];
    }
}
