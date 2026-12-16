<?php

namespace App\Models;

use App\Enums\PlanFulfillment;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['period_id', 'origin_period_id', 'origin_amount_cents', 'remainder_line_id', 'category_id', 'account_id', 'template_id', 'source_line_id', 'title', 'amount_cents', 'expected_on', 'fulfillment', 'fulfilled_cents'])]
class PlanLine extends Model
{
    protected $attributes = [
        'fulfillment' => 'expense',
        'fulfilled_cents' => 0,
    ];

    public function period(): BelongsTo
    {
        return $this->belongsTo(BudgetPeriod::class, 'period_id');
    }

    public function originPeriod(): BelongsTo
    {
        return $this->belongsTo(BudgetPeriod::class, 'origin_period_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(PlanTemplate::class, 'template_id');
    }

    public function sourceLine(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_line_id');
    }

    public function remainderLine(): BelongsTo
    {
        return $this->belongsTo(self::class, 'remainder_line_id');
    }

    public function splits(): HasMany
    {
        return $this->hasMany(self::class, 'remainder_line_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function installment(): HasOne
    {
        return $this->hasOne(DebtInstallment::class);
    }

    public function transfers(): HasMany
    {
        return $this->hasMany(Transfer::class);
    }

    public function isSavingsTransfer(): bool
    {
        return $this->fulfillment === PlanFulfillment::SavingsTransfer;
    }

    public function coveredCents(): int
    {
        return min((int) $this->amount_cents, (int) $this->fulfilled_cents);
    }

    public function outstandingCents(): int
    {
        return max(0, (int) $this->amount_cents - (int) $this->fulfilled_cents);
    }

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'origin_amount_cents' => 'integer',
            'fulfilled_cents' => 'integer',
            'expected_on' => 'date',
            'fulfillment' => PlanFulfillment::class,
        ];
    }
}
