<?php

namespace App\Models;

use App\Enums\DebtDirection;
use App\Enums\DebtKind;
use App\Enums\InterestMode;
use App\Support\DailyInterest;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['household_id', 'category_id', 'account_id', 'issued_transaction_id', 'direction', 'kind', 'counterparty', 'contract_number', 'reference', 'annual_rate_bps', 'fixed_rate_bps', 'euribor_rate_bps', 'euribor_tenor_months', 'rate_reset_on', 'rate_effective_on', 'rate_started_on', 'prior_annual_rate_bps', 'rate_log', 'monthly_fee_cents', 'issuance_fee_cents', 'residual_cents', 'schedule', 'opened_on', 'interest_mode', 'principal_cents', 'accrued_cents', 'interest_through', 'prepay_log'])]
class Debt extends Model
{
    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'interest_mode' => 'daily',
    ];

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function issuedTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'issued_transaction_id');
    }

    public function installments(): HasMany
    {
        return $this->hasMany(DebtInstallment::class)->orderBy('due_on')->orderBy('sequence');
    }

    public function usesDailyInterest(): bool
    {
        return $this->interest_mode === InterestMode::Daily;
    }

    /**
     * @return array{paid: int, total: int}
     */
    public function scheduleProgress(): array
    {
        $this->loadMissing('installments.planLine.transactions');

        return [
            'paid' => $this->installments->filter(fn (DebtInstallment $row): bool => $row->isPaid())->count(),
            'total' => $this->installments->count(),
        ];
    }

    public function remainingCents(): int
    {
        if ($this->usesDailyInterest()) {
            return app(DailyInterest::class)->position($this)['total'];
        }

        $this->loadMissing('installments.planLine.transactions');
        $next = $this->installments->first(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0);

        return $next === null ? 0 : (int) $next->principal_before_cents;
    }

    /**
     * Amount still to pay if the credit keeps the schedule. Schedule credits sum unpaid installments,
     * including a partial payment. Daily credits sum the same forecast that builds the visible schedule.
     */
    public function remainingToPayCents(): int
    {
        $this->loadMissing('installments.planLine.transactions');

        if ($this->usesDailyInterest()) {
            $forecast = app(DailyInterest::class)->forecast($this);

            if ($forecast === []) {
                return app(DailyInterest::class)->position($this)['total'];
            }

            $paidById = $this->installments->mapWithKeys(
                fn (DebtInstallment $row): array => [(int) $row->id => $row->paidCents()],
            );
            $left = 0;

            foreach ($forecast as $row) {
                $owed = (int) $row['total_cents'];

                // A closing forecast row already states what is still owed after recorded payments.
                if (! ($row['closing'] ?? false)) {
                    $owed -= (int) ($paidById[(int) $row['id']] ?? 0);
                }

                $left += max(0, $owed);
            }

            return $left;
        }

        $left = 0;

        foreach ($this->installments as $row) {
            if ($row->isPaid() || (int) $row->total_cents <= 0) {
                continue;
            }

            $left += $row->outstandingCents();
        }

        return $left;
    }

    public function shownBalanceCents(): int
    {
        if ($this->kind === DebtKind::Bank) {
            return $this->remainingToPayCents();
        }

        return $this->remainingCents();
    }

    public function balanceCaption(): string
    {
        if ($this->kind !== DebtKind::Bank) {
            return __('основная сумма');
        }

        if ($this->usesDailyInterest() && app(DailyInterest::class)->forecast($this) === []) {
            return __('основная сумма и начисленные проценты');
        }

        return __('сумма оставшихся платежей');
    }

    public function principalShownCents(): int
    {
        if ($this->usesDailyInterest()) {
            return max(0, (int) $this->principal_cents);
        }

        return $this->remainingCents();
    }

    /**
     * Parts of the amount still to pay if the credit keeps the schedule.
     * Principal here is the principal inside those payments. It can be a little
     * smaller than today's principal when the last planned payment does not close the loan.
     * A daily credit without a schedule shows principal and interest already accrued.
     *
     * @return array{principal_cents: int, interest_cents: int, fee_cents: int, other_cents: int, paid_cents: int, accrued_today: bool}
     */
    public function remainingPaymentParts(): array
    {
        $this->loadMissing('installments.planLine.transactions');

        $parts = [
            'principal_cents' => 0,
            'interest_cents' => 0,
            'fee_cents' => 0,
            'other_cents' => 0,
            'paid_cents' => 0,
            'accrued_today' => false,
        ];

        if ($this->usesDailyInterest()) {
            $forecast = app(DailyInterest::class)->forecast($this);

            if ($forecast === []) {
                $position = app(DailyInterest::class)->position($this);

                return [
                    'principal_cents' => $position['principal'],
                    'interest_cents' => $position['accrued'],
                    'fee_cents' => 0,
                    'other_cents' => 0,
                    'paid_cents' => 0,
                    'accrued_today' => true,
                ];
            }

            $paidById = $this->installments->mapWithKeys(
                fn (DebtInstallment $row): array => [(int) $row->id => $row->paidCents()],
            );

            foreach ($forecast as $row) {
                $parts['principal_cents'] += (int) $row['principal_cents'];
                $parts['interest_cents'] += (int) $row['interest_cents'];
                $parts['fee_cents'] += (int) $row['fee_cents'];
                $parts['other_cents'] += (int) $row['other_cents'];

                if (! ($row['closing'] ?? false)) {
                    $paid = (int) ($paidById[(int) $row['id']] ?? 0);
                    $parts['paid_cents'] += min($paid, (int) $row['total_cents']);
                }
            }

            return $parts;
        }

        foreach ($this->installments as $row) {
            if ($row->isPaid() || (int) $row->total_cents <= 0) {
                continue;
            }

            $parts['principal_cents'] += (int) $row->principal_cents;
            $parts['interest_cents'] += (int) $row->interest_cents;
            $parts['fee_cents'] += (int) $row->fee_cents;
            $parts['other_cents'] += (int) $row->other_cents;
            $parts['paid_cents'] += min($row->paidCents(), (int) $row->total_cents);
        }

        return $parts;
    }

    public function rateLabel(): string
    {
        return self::formatMilli((int) $this->annual_rate_bps).'%';
    }

    /**
     * Interest before a dated change keeps the rate that was active that day.
     * A later change stays in rate_log, so an earlier change is not rewritten.
     * A later fee change may move rate_effective_on and does not move this start.
     */
    public function annualRateOn(CarbonInterface $day): int
    {
        $log = $this->rate_log;

        if (is_array($log) && $log !== []) {
            $entries = [];

            foreach ($log as $entry) {
                if (is_array($entry) && isset($entry['annual_rate_bps'])) {
                    $entries[] = $entry;
                }
            }

            usort($entries, function (array $left, array $right): int {
                return $this->rateLogDay($left) <=> $this->rateLogDay($right);
            });

            $rate = (int) $this->annual_rate_bps;

            foreach ($entries as $entry) {
                $on = $this->rateLogDay($entry);

                if ($on === '') {
                    $rate = (int) $entry['annual_rate_bps'];

                    continue;
                }

                if ($day->toDateString() >= $on) {
                    $rate = (int) $entry['annual_rate_bps'];
                }
            }

            return $rate;
        }

        if ($this->prior_annual_rate_bps !== null
            && $this->rate_started_on !== null
            && $day->toDateString() < $this->rate_started_on->toDateString()) {
            return (int) $this->prior_annual_rate_bps;
        }

        return (int) $this->annual_rate_bps;
    }

    /**
     * @return list<array{on: string|null, annual_rate_bps: int}>
     */
    public function rateLogAfterChange(string $effectiveOn, int $annualBps): array
    {
        $log = is_array($this->rate_log) ? array_values($this->rate_log) : [];

        if ($log === []) {
            $opening = $this->prior_annual_rate_bps !== null && $this->rate_started_on !== null
                ? (int) $this->prior_annual_rate_bps
                : (int) $this->annual_rate_bps;
            $log[] = [
                'on' => null,
                'annual_rate_bps' => $opening,
            ];

            if ($this->rate_started_on !== null && (int) $this->annual_rate_bps !== $opening) {
                $log[] = [
                    'on' => $this->rate_started_on->toDateString(),
                    'annual_rate_bps' => (int) $this->annual_rate_bps,
                ];
            }
        }

        foreach ($log as $index => $entry) {
            if (is_array($entry) && ($entry['on'] ?? null) === $effectiveOn) {
                $saved = [
                    'on' => $effectiveOn,
                    'annual_rate_bps' => $annualBps,
                ];

                if (isset($entry['remaining_months'])) {
                    $saved['remaining_months'] = (int) $entry['remaining_months'];
                }

                $log[$index] = $saved;

                return $log;
            }
        }

        $log[] = [
            'on' => $effectiveOn,
            'annual_rate_bps' => $annualBps,
        ];

        return $log;
    }

    /**
     * Term changes share the rate log. A later save on the same date replaces that date
     * and keeps the rate that date already stored.
     *
     * @return list<array{on: string|null, annual_rate_bps: int, remaining_months?: int}>
     */
    public function conditionLogAfterChange(string $effectiveOn, int $annualBps, int $remainingMonths): array
    {
        $log = $this->rateLogAfterChange($effectiveOn, $annualBps);

        foreach ($log as $index => $entry) {
            if (is_array($entry) && ($entry['on'] ?? null) === $effectiveOn) {
                $log[$index]['remaining_months'] = $remainingMonths;
            }
        }

        return $log;
    }

    /**
     * @param  array{on?: string|null, annual_rate_bps?: int}  $entry
     */
    private function rateLogDay(array $entry): string
    {
        $on = $entry['on'] ?? null;

        return $on === null || $on === '' ? '' : (string) $on;
    }

    public static function formatMilli(int $milli): string
    {
        $milli = max(0, $milli);
        $whole = intdiv($milli, 1000);
        $fraction = str_pad((string) ($milli % 1000), 3, '0', STR_PAD_LEFT);
        $trimmed = rtrim($fraction, '0');

        if (strlen($trimmed) < 2) {
            $trimmed = str_pad($trimmed, 2, '0');
        }

        return $whole.','.$trimmed;
    }

    public static function milliFromInput(string $raw): ?int
    {
        $raw = str_replace([' ', "\u{00A0}"], '', trim($raw));
        $raw = str_replace('.', ',', $raw);

        if ($raw === '') {
            return null;
        }

        if (str_starts_with($raw, ',')) {
            $raw = '0'.$raw;
        }

        $raw = str_replace(',', '.', $raw);

        if (! preg_match('/^\d+(\.\d{1,3})?$/', $raw)) {
            return null;
        }

        $parts = explode('.', $raw);
        $fraction = substr(($parts[1] ?? '').'000', 0, 3);

        return ((int) $parts[0] * 1000) + (int) $fraction;
    }

    protected function casts(): array
    {
        return [
            'direction' => DebtDirection::class,
            'kind' => DebtKind::class,
            'interest_mode' => InterestMode::class,
            'annual_rate_bps' => 'integer',
            'fixed_rate_bps' => 'integer',
            'euribor_rate_bps' => 'integer',
            'euribor_tenor_months' => 'integer',
            'rate_reset_on' => 'date',
            'rate_effective_on' => 'date',
            'rate_started_on' => 'date',
            'prior_annual_rate_bps' => 'integer',
            'rate_log' => 'array',
            'monthly_fee_cents' => 'integer',
            'issuance_fee_cents' => 'integer',
            'residual_cents' => 'integer',
            'opened_on' => 'date',
            'interest_through' => 'date',
            'prepay_log' => 'array',
        ];
    }
}
