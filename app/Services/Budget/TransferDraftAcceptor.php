<?php

namespace App\Services\Budget;

use App\Models\Account;
use App\Models\Household;
use App\Models\Transfer;
use App\Models\TransferDraftKey;
use App\Models\User;
use App\Support\AppDate;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransferDraftAcceptor
{
    public function __construct(private PeriodGenerator $periods) {}

    /**
     * @param  array{client_key: string, amount: string, from_account_id: int, to_account_id: int, occurred_on: string, note?: string|null}  $draft
     */
    public function accept(Household $household, User $user, array $draft): Transfer
    {
        $existing = $this->accepted($household, $draft['client_key']);

        if ($existing instanceof Transfer) {
            return $existing;
        }

        $cents = Money::toCents(Money::normalize($draft['amount']));

        if ($cents === null || $cents <= 0) {
            throw ValidationException::withMessages([
                'amount' => __('Сумма должна быть больше нуля.'),
            ]);
        }

        $date = AppDate::parse($draft['occurred_on']);

        if ($date === null) {
            throw ValidationException::withMessages([
                'occurred_on' => __('Укажите дату.'),
            ]);
        }

        $today = CarbonImmutable::now($household->timezone ?: 'Europe/Riga')->startOfDay();
        $current = $this->periods->periodFor($household, $today);
        $day = $date->toDateString();

        if ($day < $current->starts_on->toDateString() || $day > $current->ends_on->toDateString()) {
            throw ValidationException::withMessages([
                'occurred_on' => __('Операцию можно записать только в текущем месяце.'),
            ]);
        }

        if ((int) $draft['from_account_id'] === (int) $draft['to_account_id']) {
            throw ValidationException::withMessages([
                'to_account_id' => __('Выберите разные счета.'),
            ]);
        }

        $from = Account::query()
            ->where('household_id', $household->id)
            ->find($draft['from_account_id']);
        $to = Account::query()
            ->where('household_id', $household->id)
            ->find($draft['to_account_id']);

        if (! $from instanceof Account) {
            throw ValidationException::withMessages([
                'from_account_id' => __('Выберите счёт, откуда перевести.'),
            ]);
        }

        if (! $to instanceof Account) {
            throw ValidationException::withMessages([
                'to_account_id' => __('Выберите счёт, куда перевести.'),
            ]);
        }

        try {
            return DB::transaction(function () use ($household, $user, $draft, $from, $to, $cents, $date): Transfer {
                $again = $this->accepted($household, $draft['client_key'], lock: true);

                if ($again instanceof Transfer) {
                    return $again;
                }

                $transfer = Transfer::query()->create([
                    'household_id' => $household->id,
                    'from_account_id' => $from->id,
                    'to_account_id' => $to->id,
                    'amount_cents' => $cents,
                    'occurred_on' => $date->toDateString(),
                    'note' => filled($draft['note'] ?? null) ? (string) $draft['note'] : null,
                    'created_by' => $user->id,
                ]);

                $from->decrement('balance_cents', $cents);
                $to->increment('balance_cents', $cents);

                TransferDraftKey::query()->create([
                    'household_id' => $household->id,
                    'user_id' => $user->id,
                    'client_key' => $draft['client_key'],
                    'transfer_id' => $transfer->id,
                ]);

                FamilyActivity::tell($household, $user->name.': '.__('перевод ').money($cents).__(' с ').$from->name.__(' на ').$to->name);

                return $transfer->fresh();
            });
        } catch (UniqueConstraintViolationException) {
            $accepted = $this->accepted($household, $draft['client_key']);

            if ($accepted instanceof Transfer) {
                return $accepted;
            }

            throw ValidationException::withMessages([
                'client_key' => __('Черновик без ключа не принят.'),
            ]);
        }
    }

    private function accepted(Household $household, string $clientKey, bool $lock = false): ?Transfer
    {
        $query = TransferDraftKey::query()
            ->where('household_id', $household->id)
            ->where('client_key', $clientKey);

        if ($lock) {
            $query->lockForUpdate();
        }

        $key = $query->first();

        if (! $key instanceof TransferDraftKey) {
            return null;
        }

        return $key->transfer()->first();
    }
}
