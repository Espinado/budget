@php
    $periodEnded = ! $progress['underway'] && $progress['remaining'] === 0;
    $periodPct = $progress['length'] > 0 ? (int) round($progress['elapsed'] / $progress['length'] * 100) : 0;
    $incomePct = $figures->plannedIncome > 0 ? (int) min(100, round($figures->actualIncome / $figures->plannedIncome * 100)) : 0;
    $expensePct = $figures->plannedExpense > 0 ? (int) min(100, round($figures->actualExpense / $figures->plannedExpense * 100)) : ($figures->actualExpense > 0 ? 100 : 0);
    $expenseOver = $figures->actualExpense > $figures->plannedExpense;
    $monthCurrent = $asOf >= $period->starts_on->toDateString() && $asOf <= $period->ends_on->toDateString();
    $monthFuture = $asOf < $period->starts_on->toDateString();
    $monthOpen = $asOf <= $period->ends_on->toDateString();
@endphp

<div
    class="space-y-4"
    data-budget-day="{{ $asOf }}"
    data-budget-midnight="{{ $dayRefreshAt }}"
    data-budget-now="{{ $serverNow }}"
>
    @include('livewire.budget.partials.offline-drafts')
    @foreach (['income', 'expense'] as $noteKind)
        <datalist id="note-suggestions-{{ $noteKind }}">
            @foreach ($noteSuggestions[$noteKind] ?? [] as $suggestion)
                <option value="{{ $suggestion }}"></option>
            @endforeach
        </datalist>
    @endforeach
    <section class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div class="flex min-w-0 items-center gap-2">
            <button type="button" wire:click="previous" class="flex h-12 w-12 shrink-0 items-center justify-center rounded-full bg-sky-800 text-white shadow-sm" aria-label="{{ __('Предыдущий месяц') }}">
                <svg class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M15 6l-6 6 6 6" />
                </svg>
            </button>
            <div class="min-w-0">
                <div class="flex items-center gap-2">
                    <span class="inline-grid h-8 w-8 shrink-0 place-items-center rounded-full" style="background: conic-gradient(var(--ink) {{ $periodPct }}%, var(--line) 0)" title="{{ __('День :elapsed из :length', ['elapsed' => $progress['elapsed'], 'length' => $progress['length']]) }}">
                        <span class="h-6 w-6 rounded-full bg-paper"></span>
                    </span>
                    <div class="min-w-0">
                        <h1 class="text-2xl font-semibold leading-tight tracking-tight">
                            {{ ru_month($period->starts_on) }}
                        </h1>
                        <p class="break-words text-base text-stone-600">
                            {{ ru_date($period->starts_on) }} — {{ ru_date($period->ends_on) }}
                            @if ($progress['underway'])
                                · {{ __('день :elapsed из :length', ['elapsed' => $progress['elapsed'], 'length' => $progress['length']]) }}
                                @if ($progress['remaining'] > 0)
                                    · {{ __('ещё') }} {{ ru_days($progress['remaining']) }}
                                @endif
                            @elseif ($progress['remaining'] === 0)
                                {{ __('Период уже закончился') }}
                            @else
                                {{ __('Период ещё не начался') }}
                            @endif
                        </p>
                    </div>
                </div>
            </div>
            <button type="button" wire:click="next" @disabled(! $canGoForward) class="flex h-12 w-12 shrink-0 items-center justify-center rounded-full bg-sky-800 text-white shadow-sm {{ $canGoForward ? '' : 'opacity-40' }}" aria-label="{{ __('Следующий месяц') }}">
                <svg class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M9 6l6 6-6 6" />
                </svg>
            </button>
        </div>
    </section>

    @if (session('status'))
        <p class="rounded-2xl bg-tide-soft px-4 py-3 text-base text-tide">{{ session('status') }}</p>
    @endif

    @php
        $stillIncome = (int) $incomeGroups->sum(fn ($group) => $group->outstanding());
        $stillExpense = (int) $expenseGroups->sum(fn ($group) => $group->outstanding());
        $operatingAccounts = $accounts->filter(fn ($account) => $account->role !== \App\Enums\AccountRole::Savings);
        $savingsAccounts = $accounts->filter(fn ($account) => $account->role === \App\Enums\AccountRole::Savings);
        $savingsTotal = (int) $savingsAccounts->sum(fn ($account) => $walletBalances[$account->id] ?? 0);
        $showWallet = $asOf >= $period->starts_on->toDateString();
        $previousBalance = $cashNow + $priorPlanNet;
        $planIncome = (int) $figures->plannedIncome;
        $planExpense = (int) $figures->plannedExpense + (int) $expenseGroups->sum(fn ($group) => $group->overspend());
        $savingsLines = $period->planLines
            ->filter(fn ($line) => $line->fulfillment === \App\Enums\PlanFulfillment::SavingsTransfer)
            ->sortBy(fn ($line) => sprintf('%s-%08d', $line->expected_on?->toDateString() ?? '9999-99-99', $line->id))
            ->values();
        $planSavings = (int) $savingsLines->sum('amount_cents');
        $stillSavings = (int) $savingsLines->sum(fn ($line) => $line->outstandingCents());
        $periodBalance = $planIncome - $planExpense - $planSavings;
        // Closed months: operating wallets as of period end (savings excluded).
        // cashNow is already reconstructed through ends_on in Dashboard::postedBalances.
        $forecast = $periodEnded ? $cashNow : $previousBalance + $stillIncome - $stillExpense - $stillSavings;
        $structureSlices = [];
        foreach ($expenseGroups as $group) {
            if ($group->category->parent_id !== null) {
                continue;
            }
            $descendantIds = \App\Support\CategoryTree::descendantIds(
                $expenseGroups->map(fn ($item) => $item->category),
                $group->category->id,
            );
            $planned = $group->planned + (int) $expenseGroups
                ->filter(fn ($item) => in_array($item->category->id, $descendantIds, true))
                ->sum('planned');
            if ($planned <= 0) {
                continue;
            }
            $structureSlices[] = [
                'id' => $group->category->id,
                'name' => $group->category->name,
                'planned' => $planned,
            ];
        }
        usort($structureSlices, fn (array $left, array $right): int => $right['planned'] <=> $left['planned']);
        $structureColors = ['#38bdf8', '#34d399', '#fde68a', '#fb923c', '#fb7185', '#a78bfa', '#94a3b8', '#f472b6', '#2dd4bf'];
        $structureTotal = max(1, (int) array_sum(array_column($structureSlices, 'planned')));
        foreach ($structureSlices as $index => $slice) {
            $share = $slice['planned'] / $structureTotal * 100;
            $structureSlices[$index]['color'] = $structureColors[$index % count($structureColors)];
            $structureSlices[$index]['percent'] = (int) round($share);
            $structureSlices[$index]['share'] = $share;
        }
    @endphp

    <section class="grid gap-3 lg:grid-cols-5" wire:key="budget-summary-{{ $previousBalance }}-{{ $periodBalance }}-{{ $forecast }}-{{ $structureTotal }}">
        <article class="min-w-0 rounded-2xl bg-sky-50 p-3 ring-1 ring-sky-100 sm:p-4 lg:col-span-3">
            @if ($showWallet)
                <dl class="space-y-1.5 text-lg">
                    <div class="flex items-start justify-between gap-3 font-semibold">
                        <dt class="min-w-0">{{ __('Всего денег на счетах') }}</dt>
                        <dd class="shrink-0 whitespace-nowrap tabular-nums">{{ money($cashNow) }}</dd>
                    </div>
                    @foreach ($operatingAccounts as $account)
                        <div class="flex items-center justify-between gap-3 text-stone-600">
                            <dt class="flex min-w-0 items-center gap-2">
                                <x-account-icon :account="$account" />
                                <span class="min-w-0 break-words">{{ $account->name }}</span>
                            </dt>
                            <dd class="shrink-0 whitespace-nowrap tabular-nums">{{ money($walletBalances[$account->id]) }}</dd>
                        </div>
                    @endforeach
                </dl>
                @if ($savingsAccounts->isNotEmpty())
                    <dl class="mt-3 space-y-1.5 border-t border-sky-200 pt-3 text-lg">
                        <div class="flex items-start justify-between gap-3 font-semibold">
                            <dt class="min-w-0">{{ __('Накопления') }}</dt>
                            <dd class="shrink-0 whitespace-nowrap tabular-nums">{{ money($savingsTotal) }}</dd>
                        </div>
                        @foreach ($savingsAccounts as $account)
                            <div class="flex items-center justify-between gap-3 text-stone-600">
                                <dt class="flex min-w-0 items-center gap-2">
                                    <x-account-icon :account="$account" />
                                    <span class="min-w-0 break-words">{{ $account->name }}</span>
                                </dt>
                                <dd class="shrink-0 whitespace-nowrap tabular-nums">{{ money($walletBalances[$account->id]) }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif
            @endif
            <dl class="space-y-1.5 text-lg {{ $showWallet ? 'mt-3 border-t border-sky-200 pt-3' : '' }}">
                <div class="flex items-start justify-between gap-3 font-semibold {{ $periodBalance < 0 ? 'text-rose-700' : 'text-emerald-700' }}">
                    <dt class="min-w-0">{{ __('План месяца') }}</dt>
                    <dd class="shrink-0 whitespace-nowrap tabular-nums">{{ $periodBalance > 0 ? '+' : '' }}{{ money($periodBalance) }}</dd>
                </div>
                <div class="flex items-start justify-between gap-3 pl-3 text-emerald-700">
                    <dt class="min-w-0">{{ __('Доход') }}</dt>
                    <dd class="shrink-0 whitespace-nowrap tabular-nums">{{ money($planIncome) }}</dd>
                </div>
                <div class="flex items-start justify-between gap-3 pl-3 text-stone-700">
                    <dt class="min-w-0">{{ __('Расход') }}</dt>
                    <dd class="shrink-0 whitespace-nowrap tabular-nums">{{ money($planExpense) }}</dd>
                </div>
                @if ($planSavings > 0)
                    <div class="flex items-start justify-between gap-3 pl-3 text-sky-800">
                        <dt class="min-w-0">{{ __('Отложить') }}</dt>
                        <dd class="shrink-0 whitespace-nowrap tabular-nums">{{ money($planSavings) }}</dd>
                    </div>
                @endif
            </dl>
            <a href="{{ route('debts') }}" class="fm-debts-link mt-3">
                <span class="fm-debts-link-head">
                    <span class="text-lg font-medium">{{ __('Долги') }}</span>
                    <span class="fm-debts-chevron" aria-hidden="true">›</span>
                </span>
                <span class="flex items-start justify-between gap-3 text-base font-semibold tabular-nums">
                    <span class="min-w-0 text-emerald-700">{{ __('Нам должны') }}</span>
                    <span class="shrink-0 whitespace-nowrap text-emerald-700">{{ money($receivableDebts) }}</span>
                </span>
                <span class="flex items-start justify-between gap-3 text-base font-semibold tabular-nums">
                    <span class="min-w-0 text-rose-700">{{ __('Мы должны') }}</span>
                    <span class="shrink-0 whitespace-nowrap text-rose-700">{{ money($payableDebts) }}</span>
                </span>
            </a>
        </article>
        <article class="min-w-0 rounded-2xl bg-white p-3 shadow-sm ring-1 ring-stone-900/5 sm:p-4 lg:col-span-2">
            @foreach ($priorPlans as $prior)
                <div class="flex items-center justify-between gap-3 {{ $loop->first ? '' : 'mt-3 border-t border-stone-200 pt-3' }}">
                    <p class="min-w-0 text-base font-medium text-stone-600">{{ __('Остаток') }} {{ $prior['label'] }}</p>
                    <p class="shrink-0 rounded-full px-3 py-1 text-base font-semibold text-white tabular-nums {{ $prior['net'] < 0 ? 'bg-rose-600' : 'bg-emerald-600' }}">{{ money($prior['net']) }}</p>
                </div>
            @endforeach
            <div class="{{ $priorPlans->isNotEmpty() ? 'mt-3 border-t border-stone-200 pt-3' : '' }}">
                <p class="text-base font-medium text-stone-600">
                    @if ($periodEnded)
                        {{ __('Остаток') }} {{ ru_month($period->starts_on) }}
                    @else
                        {{ __('Останется к :date', ['date' => app_day_month($period->ends_on)]) }}
                    @endif
                </p>
                <div class="mt-2 flex items-center gap-2">
                    <p class="text-3xl font-semibold tracking-tight tabular-nums sm:text-4xl {{ $forecast < 0 ? 'text-rose-700' : 'text-emerald-700' }}">{{ money($forecast) }}</p>
                    @unless ($periodEnded)
                        <details class="forecast-tip">
                            <summary aria-label="{{ __('Как считается остаток') }}">i</summary>
                            <div class="forecast-bubble" role="tooltip">
                                <dl class="space-y-1.5">
                                    <div class="flex items-start justify-between gap-3">
                                        <dt>{{ __('Деньги на счетах') }}</dt>
                                        <dd class="shrink-0 whitespace-nowrap tabular-nums">{{ money($cashNow) }}</dd>
                                    </div>
                                    @if ($priorPlanNet !== 0)
                                        <div class="flex items-start justify-between gap-3">
                                            <dt>{{ __('Остаток плана прошлых месяцев') }}</dt>
                                            <dd class="shrink-0 whitespace-nowrap tabular-nums">{{ $priorPlanNet > 0 ? '+' : '' }}{{ money($priorPlanNet) }}</dd>
                                        </div>
                                    @endif
                                    <div class="flex items-start justify-between gap-3">
                                        <dt>{{ __('Ожидаемые доходы') }}</dt>
                                        <dd class="shrink-0 whitespace-nowrap tabular-nums">+{{ money($stillIncome) }}</dd>
                                    </div>
                                    <div class="flex items-start justify-between gap-3">
                                        <dt>{{ __('Ожидаемые расходы') }}</dt>
                                        <dd class="shrink-0 whitespace-nowrap tabular-nums">−{{ money($stillExpense) }}</dd>
                                    </div>
                                    @if ($stillSavings > 0)
                                        <div class="flex items-start justify-between gap-3">
                                            <dt>{{ __('Ещё отложить') }}</dt>
                                            <dd class="shrink-0 whitespace-nowrap tabular-nums">−{{ money($stillSavings) }}</dd>
                                        </div>
                                    @endif
                                    <div class="flex items-start justify-between gap-3 border-t border-stone-200 pt-1.5 font-semibold {{ $forecast < 0 ? 'text-rose-700' : 'text-emerald-700' }}">
                                        <dt>{{ __('Итого') }}</dt>
                                        <dd class="shrink-0 whitespace-nowrap tabular-nums" data-forecast-total>{{ money($forecast) }}</dd>
                                    </div>
                                </dl>
                            </div>
                        </details>
                    @endunless
                </div>
            </div>
            @if ($periodEnded)
                <p class="mt-2 text-base text-stone-700">{{ __('Столько денег было в кошельках в конце месяца.') }}</p>
            @endif
            <div class="mt-4">
                <p class="text-base font-medium text-stone-700">{{ __('Структура бюджета') }}</p>
                @if ($structureSlices === [])
                    <div class="mt-3 rounded-2xl bg-stone-50 px-3 py-4 text-base text-stone-600">
                        <p>{{ __('Пока нет запланированных расходов.') }}</p>
                        @if ($monthOpen)
                            <button type="button" wire:click="togglePlan" class="mt-3 inline-flex rounded-2xl bg-sky-800 px-4 py-2.5 text-base font-medium text-white">{{ __('Добавить первую строку плана') }}</button>
                        @endif
                    </div>
                @else
                    <p class="mt-1 text-sm text-stone-500">{{ __('% от расходов') }}</p>
                    <ul class="structure-bars mt-3 grid grid-cols-2 gap-x-3 gap-y-2 text-sm">
                        @foreach ($structureSlices as $slice)
                            <li class="min-w-0">
                                <a href="#plan-expense-{{ $slice['id'] }}" class="fm-structure-jump" data-structure-jump="{{ $slice['id'] }}">
                                    <span class="fm-structure-jump-row">
                                        <span class="fm-structure-jump-name">{{ $slice['name'] }}</span>
                                        <span class="fm-structure-jump-percent">{{ $slice['percent'] }} %</span>
                                    </span>
                                    <span class="fm-structure-jump-track" aria-hidden="true">
                                        <span class="fm-structure-jump-fill" style="width: {{ $slice['share'] }}%; background: {{ $slice['color'] }}"></span>
                                    </span>
                                    <span class="sr-only">{{ __('% от расходов') }}</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
            @unless (nav_tab_bar_enabled())
                <a href="{{ route('shopping') }}" class="fm-dashboard-shopping mt-4 flex w-full items-center justify-center rounded-2xl bg-orange-50 px-4 py-4 text-lg font-semibold text-orange-900 ring-1 ring-orange-100">{{ __('Список покупок') }}</a>
            @endunless
            <a href="{{ route('statistics') }}" class="{{ nav_tab_bar_enabled() ? 'mt-4' : 'mt-3' }} flex w-full items-center justify-center rounded-2xl bg-sky-800 px-4 py-4 text-lg font-semibold text-white" style="box-shadow: 0 4px 0 #0c4a6e">{{ __('Статистика') }}</a>
        </article>
    </section>

    <div class="fm-budget-actions flex flex-col gap-2 md:flex-row md:flex-nowrap md:items-stretch md:gap-3">
        <button type="button" wire:click="copyToNextMonth" wire:confirm="{{ __('Скопировать бюджет в следующий месяц? Строки, которые уже были скопированы, не повторятся.') }}" class="inline-flex w-full shrink-0 items-center justify-center gap-1.5 rounded-full bg-sky-100 px-3 py-2 text-base font-medium text-sky-900 ring-1 ring-sky-100 md:w-auto">
            {{ __('Копировать бюджет') }}
        </button>
        @if ($accounts->count() > 1)
            <button type="button" wire:click="openTransfer" class="inline-flex w-full shrink-0 items-center justify-center rounded-full bg-amber-50 px-3 py-2 text-base font-medium text-amber-800 ring-1 ring-stone-900/10 md:w-auto {{ $showTransfer ? 'ring-2 ring-sky-800' : '' }}">
                {{ __('Перевод') }}
            </button>
        @endif
        <button type="button" wire:click="openQuick('income')" class="inline-flex w-full items-center justify-center rounded-2xl bg-emerald-600 px-4 py-3 text-lg font-semibold text-white md:w-auto {{ $quickKind === 'income' ? 'ring-2 ring-emerald-900 ring-offset-2' : '' }}">{{ __('Добавить приход') }}</button>
        <button type="button" wire:click="openQuick('expense')" class="inline-flex w-full items-center justify-center rounded-2xl bg-tide px-4 py-3 text-lg font-semibold text-white md:w-auto {{ $quickKind === 'expense' ? 'ring-2 ring-tide ring-offset-2' : '' }}">{{ __('Добавить расход') }}</button>
        @if ($monthOpen)
            <button type="button" wire:click="togglePlan" class="inline-flex w-full items-center justify-center rounded-2xl bg-sky-800 px-4 py-3 text-lg font-semibold text-white shadow-sm md:w-auto {{ $showPlan ? 'ring-2 ring-sky-900 ring-offset-2' : '' }}">{{ __('Добавить запись в бюджет') }}</button>
        @endif
    </div>
    @if ($showTransfer)
        <div class="fm-entry-backdrop" wire:click="closeTransfer" aria-hidden="true"></div>
        <div class="fm-entry-sheet" role="dialog" aria-modal="true" aria-label="{{ __('Перевод между счетами') }}" data-focus-fields>
            <div class="fm-sheet-handle" aria-hidden="true"></div>
            <form wire:submit="transferFunds" class="rounded-3xl bg-white p-4 shadow-sm ring-1 ring-stone-900/5 sm:ring-0 sm:shadow-none">
                <h2 class="text-lg font-semibold text-sky-900">{{ __('Перевод между счетами') }}</h2>
                <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <label class="block">
                        <span class="text-base text-stone-500">{{ __('Откуда') }}</span>
                        <select wire:model="transferFromId" class="mt-1 w-full rounded-xl border border-stone-200 bg-white px-3 py-2 text-base {{ $errors->has('transferFromId') ? 'field-invalid' : '' }}">
                            <option value="">{{ __('Счёт') }}</option>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}">{{ $account->name }}</option>
                            @endforeach
                        </select>
                        @error('transferFromId') <p class="mt-1 text-base leading-snug text-rose-700">{{ $message }}</p> @enderror
                    </label>
                    <label class="block">
                        <span class="text-base text-stone-500">{{ __('Куда') }}</span>
                        <select wire:model="transferToId" class="mt-1 w-full rounded-xl border border-stone-200 bg-white px-3 py-2 text-base {{ $errors->has('transferToId') ? 'field-invalid' : '' }}">
                            <option value="">{{ __('Счёт') }}</option>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}">{{ $account->name }}</option>
                            @endforeach
                        </select>
                        @error('transferToId') <p class="mt-1 text-base leading-snug text-rose-700">{{ $message }}</p> @enderror
                    </label>
                    <label class="block">
                        <span class="text-base text-stone-500">{{ __('Сумма, €') }}</span>
                        <input wire:model="transferAmount" data-money inputmode="decimal" placeholder="10,00" class="mt-1 w-full rounded-xl border border-stone-200 bg-white px-3 py-2 text-base {{ $errors->has('transferAmount') ? 'field-invalid' : '' }}">
                        @error('transferAmount') <p class="mt-1 text-base leading-snug text-rose-700">{{ $message }}</p> @enderror
                    </label>
                    <label class="block">
                        <span class="text-base text-stone-500">{{ __('Дата') }}</span>
                        <x-date-input wire:model="transferDate" class="mt-1 block w-full rounded-xl border border-stone-200 bg-white px-3 py-2 text-base {{ $errors->has('transferDate') ? 'field-invalid' : '' }}" />
                        @error('transferDate') <p class="mt-1 text-base leading-snug text-rose-700">{{ $message }}</p> @enderror
                    </label>
                </div>
                <div class="mt-3 flex flex-wrap gap-2">
                    <button type="submit" class="rounded-xl bg-sky-800 px-4 py-2 text-base font-medium text-white">{{ __('Перевести') }}</button>
                    <button type="button" wire:click="closeTransfer" class="rounded-xl bg-rose-600 px-4 py-2 text-base font-medium text-white">{{ __('Отмена') }}</button>
                </div>
            </form>
        </div>
    @endif
    @if ($quickKind)
        <div class="fm-entry-backdrop" wire:click="closeQuick" aria-hidden="true"></div>
        <div class="fm-entry-sheet" role="dialog" aria-modal="true" aria-label="{{ $quickKind === 'income' ? __('Новый приход') : __('Новый расход') }}" data-focus-fields>
            <div class="fm-sheet-handle" aria-hidden="true"></div>
            @include('livewire.budget.partials.quick-entry')
        </div>
    @endif
    @if (session('status'))
        <p class="rounded-2xl bg-emerald-50 px-4 py-3 text-base text-emerald-800">{{ session('status') }}</p>
    @endif

    <div id="budget-plan" class="budget-sheet" style="scroll-margin-top: 6.5rem">
        <table class="w-full border-collapse text-lg">
            <tbody>
                @include('livewire.budget.partials.budget-rows', ['groups' => $incomeGroups, 'kind' => 'income'])
                @include('livewire.budget.partials.budget-rows', ['groups' => $expenseGroups, 'kind' => 'expense'])
                @include('livewire.budget.partials.savings-plan')
            </tbody>
        </table>
    </div>

    @if ($showPlan)
        <form id="plan-entry" wire:submit="addPlanLine" class="rounded-3xl bg-white p-4 shadow-sm ring-1 ring-stone-900/5" style="scroll-margin-top: 1rem">
            <h2 class="font-medium">{{ __('Запись в :month', ['month' => ru_month($period->starts_on)]) }}</h2>
            <x-segmented class="mt-3" :label="__('Тип записи')" :columns="$savingsAccounts->isNotEmpty() ? 3 : 2">
                <x-segmented-option wire:click="$set('newPlanType', 'expense')" :active="$newPlanType === 'expense'">{{ __('Расход') }}</x-segmented-option>
                <x-segmented-option wire:click="$set('newPlanType', 'income')" :active="$newPlanType === 'income'">{{ __('Приход') }}</x-segmented-option>
                @if ($savingsAccounts->isNotEmpty())
                    <x-segmented-option wire:click="$set('newPlanType', 'savings')" :active="$newPlanType === 'savings'">{{ __('Отложить') }}</x-segmented-option>
                @endif
            </x-segmented>
            @if ($newPlanType === 'savings' && $savingsAccounts->isNotEmpty())
                <p class="mt-3 text-base text-stone-600">{{ __('Сумма резервируется в «останется», а кнопка «Отложить» переводит её без расхода.') }}</p>
                <p class="mt-1 text-base text-stone-600">{{ __('Счёт выберете при переводе.') }}</p>
            @endif
            <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                @if ($newPlanType !== 'savings' || $savingsAccounts->isEmpty())
                <div class="block min-w-0">
                    <span class="text-base text-stone-600">{{ __('Категория') }}</span>
                    @include('livewire.budget.partials.category-picker', [
                        'property' => 'newPlanCategoryId',
                        'value' => $newPlanCategoryId,
                        'categories' => $categories->where('type.value', $newPlanType),
                        'placeholder' => __('Выберите'),
                    ])
                </div>
                @endif
                <label class="block min-w-0">
                    <span class="text-base text-stone-600">{{ __('Примечание, можно пусто') }}</span>
                    <input wire:model="newPlanTitle" maxlength="80" class="mt-1 w-full min-w-0 rounded-2xl border border-stone-200 px-3 py-2.5 outline-none focus:border-tide {{ $errors->has('newPlanTitle') ? 'field-invalid' : '' }}" placeholder="{{ __('Например, страховка машины') }}">
                </label>
                <label class="block min-w-0">
                    <span class="text-base text-stone-600">{{ __('Сумма, €') }}</span>
                    <input wire:model="newPlanAmount" data-money inputmode="decimal" class="mt-1 w-full min-w-0 rounded-2xl border border-stone-200 px-3 py-2.5 outline-none focus:border-tide {{ $errors->has('newPlanAmount') ? 'field-invalid' : '' }}" placeholder="25,00">
                </label>
                <label class="block min-w-0">
                    <span class="text-base text-stone-600">{{ __('Дата платежа, можно пусто') }}</span>
                    <x-date-input wire:model="newPlanDate" class="mt-1 w-full min-w-0 rounded-2xl border border-stone-200 px-3 py-2.5 outline-none focus:border-tide {{ $errors->has('newPlanDate') ? 'field-invalid' : '' }}" />
                </label>
            </div>
            @error('newPlanType') <p class="mt-2 text-base text-rose-700">{{ $message }}</p> @enderror
            @error('newPlanCategoryId') <p class="mt-2 text-base text-rose-700">{{ $message }}</p> @enderror
            @error('newPlanAmount') <p class="mt-2 text-base text-rose-700">{{ $message }}</p> @enderror
            @error('newPlanDate') <p class="mt-2 text-base text-rose-700">{{ $message }}</p> @enderror
            @error('newPlanTitle') <p class="mt-2 text-base text-rose-700">{{ $message }}</p> @enderror
            @if ($newPlanType === 'savings' && $savingsAccounts->isNotEmpty())
                <label class="mt-3 flex items-center gap-2 text-base">
                    <input type="checkbox" wire:model="newPlanRepeat" class="h-4 w-4">
                    <span>{{ __('Каждый месяц') }}</span>
                </label>
            @endif
            <div class="mt-3 flex flex-wrap gap-2">
                <button type="submit" class="rounded-2xl bg-emerald-600 px-4 py-2.5 text-base font-medium text-white">{{ __('Добавить') }}</button>
                <button type="button" wire:click="togglePlan" class="rounded-2xl bg-rose-600 px-4 py-2.5 text-base font-medium text-white">{{ __('Отмена') }}</button>
            </div>
        </form>
    @endif

    <button
        type="button"
        onclick="window.scrollTo({ top: 0, behavior: 'smooth' })"
        class="fm-scroll-top inline-grid place-items-center rounded-full bg-sky-800 text-white shadow-sm"
        style="position: fixed; right: 1rem; bottom: 1rem; z-index: 40; width: 3rem; height: 3rem; touch-action: manipulation"
        title="{{ __('Наверх') }}"
        aria-label="{{ __('Наверх') }}"
    >
        <svg class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M6 15l6-6 6 6" />
        </svg>
    </button>
</div>
