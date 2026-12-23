<?php

namespace App\Services\Budget;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Enums\PlanFulfillment;
use App\Models\Account;
use App\Models\BudgetPeriod;
use App\Models\Category;
use App\Models\DebtInstallment;
use App\Models\ExpenseDraftKey;
use App\Models\Household;
use App\Models\PlanLine;
use App\Models\Transaction;
use App\Models\User;
use App\Support\AppDate;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExpenseDraftAcceptor
{
    public function __construct(private PeriodGenerator $periods) {}

    /**
     * @param  array{client_key: string, amount: string, category_id: int, account_id: int, occurred_on: string, note?: string|null, plan_line_id?: int|null}  $draft
     */
    public function accept(Household $household, User $user, array $draft, ?UploadedFile $receipt = null): Transaction
    {
        $existing = $this->accepted($household, $draft['client_key']);

        if ($existing instanceof Transaction) {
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

        $category = Category::query()
            ->where('household_id', $household->id)
            ->where('type', CashflowType::Expense)
            ->whereNull('archived_at')
            ->withoutSavingsPlan()
            ->find($draft['category_id']);

        if (! $category instanceof Category) {
            throw ValidationException::withMessages([
                'category_id' => __('Выберите категорию.'),
            ]);
        }

        $category->loadMissing('parent');

        if (Solvency::tracksCreditPlan($category)) {
            throw ValidationException::withMessages([
                'category_id' => __('Кредитный платёж можно записать только при связи.'),
            ]);
        }

        $account = Account::query()
            ->where('household_id', $household->id)
            ->where('role', AccountRole::Operating)
            ->find($draft['account_id']);

        if (! $account instanceof Account) {
            throw ValidationException::withMessages([
                'account_id' => __('Выберите счёт.'),
            ]);
        }

        $period = $this->periods->periodFor($household, $date);
        $line = $this->planLine($period, $category, $account, $draft['plan_line_id'] ?? null);

        try {
            return DB::transaction(function () use ($household, $user, $draft, $category, $account, $cents, $date, $line, $receipt): Transaction {
                $again = $this->accepted($household, $draft['client_key'], lock: true);

                if ($again instanceof Transaction) {
                    return $again;
                }

                $transaction = $this->periods->record(
                    $household,
                    $category,
                    CashflowType::Expense,
                    $cents,
                    $date,
                    filled($draft['note'] ?? null) ? (string) $draft['note'] : null,
                    $line,
                    $user->id,
                    $account,
                );

                if ($receipt !== null) {
                    $transaction->update([
                        'receipt_path' => $receipt->store('receipts', 'public'),
                    ]);
                }

                ExpenseDraftKey::query()->create([
                    'household_id' => $household->id,
                    'user_id' => $user->id,
                    'client_key' => $draft['client_key'],
                    'transaction_id' => $transaction->id,
                ]);

                FamilyActivity::tell($household, $user->name.': '.__('новый ').__('расход').' '.money($cents).', '.$category->name);

                return $transaction->fresh();
            });
        } catch (UniqueConstraintViolationException) {
            $accepted = $this->accepted($household, $draft['client_key']);

            if ($accepted instanceof Transaction) {
                return $accepted;
            }

            throw ValidationException::withMessages([
                'client_key' => __('Черновик без ключа не принят.'),
            ]);
        }
    }

    private function accepted(Household $household, string $clientKey, bool $lock = false): ?Transaction
    {
        $query = ExpenseDraftKey::query()
            ->where('household_id', $household->id)
            ->where('client_key', $clientKey);

        if ($lock) {
            $query->lockForUpdate();
        }

        $key = $query->first();

        if (! $key instanceof ExpenseDraftKey) {
            return null;
        }

        return $key->transaction()->first();
    }

    private function planLine(BudgetPeriod $period, Category $category, Account $account, mixed $planLineId): ?PlanLine
    {
        $lines = PlanLine::query()
            ->where('period_id', $period->id)
            ->where('category_id', $category->id)
            ->orderByDesc('amount_cents')
            ->orderBy('id')
            ->get();

        $creditIds = DebtInstallment::query()
            ->whereIn('plan_line_id', $lines->pluck('id'))
            ->pluck('plan_line_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $ordinary = $lines
            ->reject(fn (PlanLine $line): bool => in_array((int) $line->id, $creditIds, true) || $line->fulfillment === PlanFulfillment::SavingsTransfer)
            ->values();

        if ($planLineId !== null && $planLineId !== '') {
            $chosen = $lines->firstWhere('id', (int) $planLineId);

            if (! $chosen instanceof PlanLine) {
                throw ValidationException::withMessages([
                    'plan_line_id' => __('Выберите пункт плана.'),
                ]);
            }

            if (in_array((int) $chosen->id, $creditIds, true)) {
                throw ValidationException::withMessages([
                    'plan_line_id' => __('Кредитный платёж можно записать только при связи.'),
                ]);
            }

            if ($chosen->fulfillment === PlanFulfillment::SavingsTransfer) {
                throw ValidationException::withMessages([
                    'plan_line_id' => __('Отложить можно записать только при связи.'),
                ]);
            }

            return $chosen;
        }

        if ($lines->count() > 1) {
            throw ValidationException::withMessages([
                'plan_line_id' => __('Выберите пункт плана.'),
            ]);
        }

        if ($ordinary->count() === 1) {
            return $ordinary->first();
        }

        if ($lines->isNotEmpty()) {
            throw ValidationException::withMessages([
                'plan_line_id' => __('Кредитный платёж можно записать только при связи.'),
            ]);
        }

        return $this->periods->resolvePlanLine($period, $category, $account);
    }
}
