<?php

namespace App\Models;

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

        return (int) $transactions->sum('amount_cents');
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
