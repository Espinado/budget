<?php

namespace App\Services\Budget;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Enums\PlanFulfillment;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\PlanLine;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class BudgetOfflineCatalog
{
    public function __construct(private PeriodGenerator $periods) {}

    /**
     * Catalog for a phone draft. Balances stay on the page and are not listed here.
     *
     * @return array{
     *     user_id: int,
     *     today: string,
     *     period_from: string,
     *     period_to: string,
     *     snapshot_label: string,
     *     accept_url: string,
     *     income_accept_url: string,
     *     transfer_accept_url: string,
     *     default_account_id: int|null,
     *     default_income_account_id: int|null,
     *     transfer_from_id: int|null,
     *     transfer_to_id: int|null,
     *     accounts: list<array{id: int, name: string}>,
     *     income_accounts: list<array{id: int, name: string}>,
     *     transfer_accounts: list<array{id: int, name: string}>,
     *     categories: list<array{id: int, name: string}>,
     *     income_categories: list<array{id: int, name: string}>,
     *     recent_category_ids: list<int>,
     *     recent_income_category_ids: list<int>,
     *     lines: list<array{id: int, category_id: int, title: string, remaining: string}>,
     *     income_lines: list<array{id: int, category_id: int, title: string, remaining: string}>,
     *     labels: array<string, string>
     * }
     */
    public function for(Household $household, User $user): array
    {
        $now = CarbonImmutable::now($household->timezone ?: 'Europe/Riga');
        $today = $now->startOfDay();
        $period = $this->periods->periodFor($household, $today);

        $operatingAccounts = $household->accounts()
            ->where('role', AccountRole::Operating)
            ->orderBy('sort')
            ->orderBy('id')
            ->get(['id', 'name']);

        $allAccounts = $household->accounts()
            ->orderBy('sort')
            ->orderBy('id')
            ->get();

        $lines = PlanLine::query()
            ->with('installment')
            ->where('period_id', $period->id)
            ->orderBy('id')
            ->get();

        $ordinaryLines = $lines
            ->filter(fn (PlanLine $line): bool => $line->installment === null && $line->fulfillment !== PlanFulfillment::SavingsTransfer)
            ->values();

        $blockedCategoryIds = $lines
            ->groupBy('category_id')
            ->filter(function ($group) use ($ordinaryLines): bool {
                $ids = $group->pluck('id');

                return $ordinaryLines->whereIn('id', $ids)->isEmpty();
            })
            ->keys()
            ->map(fn ($id): int => (int) $id)
            ->all();

        $categories = Category::query()
            ->where('household_id', $household->id)
            ->where('type', CashflowType::Expense)
            ->whereNull('archived_at')
            ->withoutSavingsPlan()
            ->orderBy('sort')
            ->orderBy('id')
            ->with('parent')
            ->get()
            ->reject(fn (Category $category): bool => in_array((int) $category->id, $blockedCategoryIds, true) || Solvency::tracksCreditPlan($category))
            ->values();

        $incomeCategories = Category::query()
            ->where('household_id', $household->id)
            ->where('type', CashflowType::Income)
            ->whereNull('archived_at')
            ->orderBy('sort')
            ->orderBy('id')
            ->get()
            ->values();

        $categoryIds = $categories->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $incomeCategoryIds = $incomeCategories->pluck('id')->map(fn ($id): int => (int) $id)->all();
        [$transferFromId, $transferToId] = Account::transferPair($allAccounts);

        return [
            'user_id' => (int) $user->id,
            'today' => $today->format('d/m/Y'),
            'period_from' => $period->starts_on->format('d/m/Y'),
            'period_to' => $period->ends_on->format('d/m/Y'),
            'snapshot_label' => $now->format('d/m/Y, H:i'),
            'accept_url' => route('budget.expense-drafts'),
            'income_accept_url' => route('budget.income-drafts'),
            'transfer_accept_url' => route('budget.transfer-drafts'),
            'default_account_id' => $this->defaultAccountId($household, $user, $operatingAccounts->pluck('id')->all(), CashflowType::Expense),
            'default_income_account_id' => $this->defaultAccountId($household, $user, $allAccounts->pluck('id')->all(), CashflowType::Income),
            'transfer_from_id' => $transferFromId,
            'transfer_to_id' => $transferToId,
            'accounts' => $this->accountRows($operatingAccounts),
            'income_accounts' => $this->accountRows($allAccounts),
            'transfer_accounts' => $this->accountRows($allAccounts),
            'categories' => $categories->map(fn (Category $category): array => [
                'id' => (int) $category->id,
                'name' => (string) $category->name,
            ])->values()->all(),
            'income_categories' => $incomeCategories->map(fn (Category $category): array => [
                'id' => (int) $category->id,
                'name' => (string) $category->name,
            ])->values()->all(),
            'recent_category_ids' => $this->recentCategoryIds($household, $user, $categoryIds, CashflowType::Expense),
            'recent_income_category_ids' => $this->recentCategoryIds($household, $user, $incomeCategoryIds, CashflowType::Income),
            'lines' => $this->lineRows($ordinaryLines, $categoryIds),
            'income_lines' => $this->lineRows($ordinaryLines, $incomeCategoryIds),
            'labels' => [
                'offline' => __('Офлайн. Остаток будет пересчитан, когда снова будет связь с сервером.'),
                'need_connection' => __('Нужна связь'),
                'save_draft' => __('Записать в черновики'),
                'amount' => __('Сумма, €'),
                'category' => __('Категория'),
                'account' => __('Счёт'),
                'date' => __('Дата'),
                'note' => __('Примечание'),
                'receipt' => __('Чек'),
                'line' => __('К какой строке'),
                'income_line' => __('Пункт плана'),
                'from' => __('Откуда'),
                'to' => __('Куда'),
                'choose_category' => __('Выберите категорию'),
                'choose_account' => __('Выберите счёт'),
                'choose_from' => __('Выберите счёт, откуда перевести.'),
                'choose_to' => __('Выберите счёт, куда перевести.'),
                'choose_different' => __('Выберите разные счета.'),
                'choose_line' => __('Выберите пункт плана.'),
                'delete' => __('Удалить'),
                'saved_local' => __('Черновик сохранён на этом телефоне.'),
                'need_amount' => __('Укажите сумму.'),
                'need_transfer_amount' => __('Укажите сумму перевода.'),
                'outside_period' => __('По снимку эта дата вне текущего периода. Сервер проверит ещё раз при отправке.'),
                'new_expense' => __('Новый расход'),
                'new_income' => __('Новый приход'),
                'new_transfer' => __('Перевод между счетами'),
            ],
        ];
    }

    /**
     * @param  Collection<int, Account>  $accounts
     * @return list<array{id: int, name: string}>
     */
    private function accountRows(Collection $accounts): array
    {
        return $accounts->map(fn (Account $account): array => [
            'id' => (int) $account->id,
            'name' => (string) $account->name,
        ])->values()->all();
    }

    /**
     * @param  Collection<int, PlanLine>  $ordinaryLines
     * @param  list<int>  $categoryIds
     * @return list<array{id: int, category_id: int, title: string, remaining: string}>
     */
    private function lineRows(Collection $ordinaryLines, array $categoryIds): array
    {
        return $ordinaryLines
            ->filter(fn (PlanLine $line): bool => in_array((int) $line->category_id, $categoryIds, true))
            ->map(fn (PlanLine $line): array => [
                'id' => (int) $line->id,
                'category_id' => (int) $line->category_id,
                'title' => (string) $line->title,
                'remaining' => Money::toInput($line->unpaidCents()),
            ])->values()->all();
    }

    /**
     * @param  list<int|string>  $accountIds
     */
    private function defaultAccountId(Household $household, User $user, array $accountIds, CashflowType $type): ?int
    {
        $ids = array_map(fn ($id): int => (int) $id, $accountIds);

        $lastAccountId = Transaction::query()
            ->where('household_id', $household->id)
            ->where('created_by', $user->id)
            ->where('type', $type)
            ->whereIn('account_id', $ids)
            ->orderByDesc('occurred_on')
            ->orderByDesc('id')
            ->value('account_id');

        if ($lastAccountId !== null && in_array((int) $lastAccountId, $ids, true)) {
            return (int) $lastAccountId;
        }

        if (count($ids) === 1) {
            return $ids[0];
        }

        return null;
    }

    /**
     * @param  list<int>  $validIds
     * @return list<int>
     */
    private function recentCategoryIds(Household $household, User $user, array $validIds, CashflowType $type): array
    {
        $valid = array_fill_keys($validIds, true);
        $ordered = [];

        $mine = Transaction::query()
            ->where('household_id', $household->id)
            ->where('created_by', $user->id)
            ->where('type', $type)
            ->whereNotNull('category_id')
            ->orderByDesc('occurred_on')
            ->orderByDesc('id')
            ->value('category_id');

        if ($mine !== null && isset($valid[(int) $mine])) {
            $ordered[] = (int) $mine;
        }

        $recent = Transaction::query()
            ->where('household_id', $household->id)
            ->where('type', $type)
            ->whereNotNull('category_id')
            ->orderByDesc('occurred_on')
            ->orderByDesc('id')
            ->limit(80)
            ->pluck('category_id');

        foreach ($recent as $categoryId) {
            $id = (int) $categoryId;

            if (! isset($valid[$id]) || in_array($id, $ordered, true)) {
                continue;
            }

            $ordered[] = $id;

            if (count($ordered) >= 6) {
                break;
            }
        }

        return $ordered;
    }
}
