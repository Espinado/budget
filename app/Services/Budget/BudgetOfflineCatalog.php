<?php

namespace App\Services\Budget;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Enums\PlanFulfillment;
use App\Models\Category;
use App\Models\Household;
use App\Models\PlanLine;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;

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
     *     default_account_id: int|null,
     *     accounts: list<array{id: int, name: string}>,
     *     categories: list<array{id: int, name: string}>,
     *     recent_category_ids: list<int>,
     *     lines: list<array{id: int, category_id: int, title: string}>,
     *     labels: array<string, string>
     * }
     */
    public function for(Household $household, User $user): array
    {
        $now = CarbonImmutable::now($household->timezone ?: 'Europe/Riga');
        $today = $now->startOfDay();
        $period = $this->periods->periodFor($household, $today);

        $accounts = $household->accounts()
            ->where('role', AccountRole::Operating)
            ->orderBy('sort')
            ->orderBy('id')
            ->get(['id', 'name']);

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

        $categoryIds = $categories->pluck('id')->map(fn ($id): int => (int) $id)->all();

        return [
            'user_id' => (int) $user->id,
            'today' => $today->format('d/m/Y'),
            'period_from' => $period->starts_on->format('d/m/Y'),
            'period_to' => $period->ends_on->format('d/m/Y'),
            'snapshot_label' => $now->format('d/m/Y, H:i'),
            'accept_url' => route('budget.expense-drafts'),
            'default_account_id' => $this->defaultAccountId($household, $user, $accounts->pluck('id')->all()),
            'accounts' => $accounts->map(fn ($account): array => [
                'id' => (int) $account->id,
                'name' => (string) $account->name,
            ])->values()->all(),
            'categories' => $categories->map(fn (Category $category): array => [
                'id' => (int) $category->id,
                'name' => (string) $category->name,
            ])->values()->all(),
            'recent_category_ids' => $this->recentCategoryIds($household, $user, $categoryIds),
            'lines' => $ordinaryLines
                ->filter(fn (PlanLine $line): bool => in_array((int) $line->category_id, $categoryIds, true))
                ->map(fn (PlanLine $line): array => [
                    'id' => (int) $line->id,
                    'category_id' => (int) $line->category_id,
                    'title' => (string) $line->title,
                ])->values()->all(),
            'labels' => [
                'stale' => __('данные на :when, без сети могут быть старше', ['when' => $now->format('d/m/Y, H:i')]),
                'fresh' => __('данные на :when', ['when' => $now->format('d/m/Y, H:i')]),
                'waiting' => __('Черновики ждут связи'),
                'not_in_book' => __('Ещё не в книге. В остаток и в «останется» эти суммы не входят.'),
                'save_draft' => __('Записать в черновики'),
                'send_now' => __('Отправить сейчас'),
                'offline_expense' => __('Расход без сети'),
                'read_only' => __('Без сети можно смотреть снимок и записать черновик обычного расхода. Остальное ждёт связи.'),
                'amount' => __('Сумма, €'),
                'category' => __('Категория'),
                'account' => __('Счёт'),
                'date' => __('Дата'),
                'note' => __('Примечание'),
                'receipt' => __('Чек'),
                'line' => __('К какой строке'),
                'choose_category' => __('Выберите категорию'),
                'choose_account' => __('Выберите счёт'),
                'choose_line' => __('Выберите пункт плана.'),
                'delete' => __('Удалить'),
                'saved_local' => __('Черновик сохранён на этом телефоне.'),
                'need_amount' => __('Укажите сумму.'),
                'outside_period' => __('По снимку эта дата вне текущего периода. Сервер проверит ещё раз при отправке.'),
            ],
        ];
    }

    /**
     * @param  list<int|string>  $operatingIds
     */
    private function defaultAccountId(Household $household, User $user, array $operatingIds): ?int
    {
        $ids = array_map(fn ($id): int => (int) $id, $operatingIds);

        $lastAccountId = Transaction::query()
            ->where('household_id', $household->id)
            ->where('created_by', $user->id)
            ->where('type', CashflowType::Expense)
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
    private function recentCategoryIds(Household $household, User $user, array $validIds): array
    {
        $valid = array_fill_keys($validIds, true);
        $ordered = [];

        $mine = Transaction::query()
            ->where('household_id', $household->id)
            ->where('created_by', $user->id)
            ->where('type', CashflowType::Expense)
            ->whereNotNull('category_id')
            ->orderByDesc('occurred_on')
            ->orderByDesc('id')
            ->value('category_id');

        if ($mine !== null && isset($valid[(int) $mine])) {
            $ordered[] = (int) $mine;
        }

        $recent = Transaction::query()
            ->where('household_id', $household->id)
            ->where('type', CashflowType::Expense)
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
