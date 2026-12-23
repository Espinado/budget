<?php

namespace App\Services\Budget;

use App\Enums\CashflowType;
use App\Enums\DebtDirection;
use App\Models\DebtInstallment;
use App\Models\Household;
use App\Models\PaymentReminderSend;
use App\Models\PlanLine;
use App\Models\User;
use App\Support\AppDate;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\App;

final class UpcomingPaymentReminders
{
    /**
     * Reminders due now for one person. Empty when the setting is off, the
     * household morning window has not started, or nothing unpaid has a date.
     *
     * @return list<array{occurrence_key: string, payment_on: string, kind: string, title: string, amount_cents: int, body: string}>
     */
    public function dueFor(User $user, ?CarbonImmutable $now = null): array
    {
        if (! $user->payment_reminders_enabled) {
            return [];
        }

        $household = $user->households()->first();

        if ($household === null) {
            return [];
        }

        $local = ($now ?? CarbonImmutable::now('UTC'))->timezone($household->timezoneName());
        $hour = (int) config('webpush.morning_hour', 8);

        if ((int) $local->format('G') < $hour) {
            return [];
        }

        $today = $local->toDateString();
        $tomorrow = $local->addDay()->toDateString();
        $due = [];

        foreach ($this->occurrences($household, [$today, $tomorrow]) as $occurrence) {
            $kind = $occurrence['payment_on'] === $today
                ? PaymentReminderSend::KindOnDay
                : PaymentReminderSend::KindDayBefore;

            if ($occurrence['payment_on'] !== $today && $occurrence['payment_on'] !== $tomorrow) {
                continue;
            }

            if ($this->alreadySent($user, $occurrence['occurrence_key'], $occurrence['payment_on'], $kind)) {
                continue;
            }

            $due[] = [
                ...$occurrence,
                'kind' => $kind,
                'body' => $this->body($user, $occurrence, $kind),
            ];
        }

        return $due;
    }

    /**
     * @param  list<string>  $days
     * @return list<array{occurrence_key: string, payment_on: string, title: string, amount_cents: int}>
     */
    public function occurrences(Household $household, array $days): array
    {
        $found = [];
        $coveredInstallments = [];

        $lines = PlanLine::query()
            ->whereHas('period', fn ($query) => $query->where('household_id', $household->id))
            ->whereNotNull('expected_on')
            ->where(function ($query) use ($days) {
                foreach ($days as $day) {
                    $query->orWhereDate('expected_on', $day);
                }
            })
            ->with(['category', 'installment.debt', 'installment.planLine.transactions', 'transactions'])
            ->orderBy('id')
            ->get();

        foreach ($lines as $line) {
            if (! $this->isPaymentLine($line) || $line->expected_on === null || $line->isPaidForOccurrence()) {
                continue;
            }

            if ($line->installment !== null) {
                $coveredInstallments[(int) $line->installment->id] = true;
            }

            $found[] = [
                'occurrence_key' => 'plan-line:'.$line->id,
                'payment_on' => $line->expected_on->toDateString(),
                'title' => $line->title,
                'amount_cents' => $line->unpaidCents(),
            ];
        }

        $installments = DebtInstallment::query()
            ->whereHas('debt', fn ($query) => $query
                ->where('household_id', $household->id)
                ->where('direction', DebtDirection::Borrow))
            ->whereNotNull('due_on')
            ->where(function ($query) use ($days) {
                foreach ($days as $day) {
                    $query->orWhereDate('due_on', $day);
                }
            })
            ->with(['debt', 'planLine.transactions'])
            ->orderBy('id')
            ->get();

        foreach ($installments as $installment) {
            if (isset($coveredInstallments[(int) $installment->id]) || $installment->due_on === null || $installment->isPaid()) {
                continue;
            }

            if ($installment->plan_line_id !== null) {
                continue;
            }

            $found[] = [
                'occurrence_key' => 'installment:'.$installment->id,
                'payment_on' => $installment->due_on->toDateString(),
                'title' => (string) $installment->debt?->counterparty,
                'amount_cents' => $installment->outstandingCents(),
            ];
        }

        return $found;
    }

    public function markSent(User $user, string $occurrenceKey, string $paymentOn, string $kind): void
    {
        PaymentReminderSend::query()->firstOrCreate(
            [
                'user_id' => $user->id,
                'occurrence_key' => $occurrenceKey,
                'payment_on' => $paymentOn,
                'kind' => $kind,
            ],
            [
                'sent_at' => now(),
            ],
        );
    }

    private function isPaymentLine(PlanLine $line): bool
    {
        if ((int) $line->amount_cents <= 0) {
            return false;
        }

        if ($line->isSavingsTransfer()) {
            return true;
        }

        return $line->category?->type === CashflowType::Expense;
    }

    private function alreadySent(User $user, string $occurrenceKey, string $paymentOn, string $kind): bool
    {
        return PaymentReminderSend::query()
            ->where('user_id', $user->id)
            ->where('occurrence_key', $occurrenceKey)
            ->whereDate('payment_on', $paymentOn)
            ->where('kind', $kind)
            ->exists();
    }

    /**
     * @param  array{title: string, amount_cents: int, payment_on: string}  $occurrence
     */
    private function body(User $user, array $occurrence, string $kind): string
    {
        $previous = App::getLocale();
        App::setLocale($user->preferredLocale());

        $text = $kind === PaymentReminderSend::KindOnDay
            ? __('Сегодня платёж: :title, :amount, :date.', [
                'title' => $occurrence['title'],
                'amount' => Money::format($occurrence['amount_cents']),
                'date' => AppDate::format($occurrence['payment_on']),
            ])
            : __('Завтра платёж: :title, :amount, :date.', [
                'title' => $occurrence['title'],
                'amount' => Money::format($occurrence['amount_cents']),
                'date' => AppDate::format($occurrence['payment_on']),
            ]);

        App::setLocale($previous);

        return $text;
    }
}
