@if ($savingsLines->isNotEmpty())
    @php
        $plannedSum = (int) $savingsLines->sum('amount_cents');
        $coveredSum = (int) $savingsLines->sum(fn ($line) => $line->coveredCents());
    @endphp
    <tr class="budget-section budget-section-savings" id="plan-savings">
        <td colspan="6" class="budget-section-title px-4 py-3">
            <span class="budget-section-head flex items-baseline justify-between gap-3">
                <span>{{ __('Отложить') }}</span>
                <span class="budget-section-figures">{{ __('План') }} {{ money($plannedSum) }} · {{ __('Отложено') }} {{ money($coveredSum) }}</span>
            </span>
        </td>
    </tr>
    @foreach ($savingsLines as $line)
        @php
            $covered = $line->coveredCents();
            $left = $line->outstandingCents();
            $percent = $line->amount_cents > 0 ? (int) round($covered * 100 / $line->amount_cents) : null;
            $meter = $percent === null ? 0 : (int) min(100, max(0, $percent));
            $done = $left === 0 && (int) $line->amount_cents > 0;
            $formOpen = (int) ($savingLineId ?? 0) === (int) $line->id;
            $operatingAccounts = collect($accounts ?? [])->filter(fn ($account) => $account->role === \App\Enums\AccountRole::Operating)->values();
            $savingsAccounts = collect($accounts ?? [])->filter(fn ($account) => $account->role === \App\Enums\AccountRole::Savings)->values();
            $chosenFrom = $operatingAccounts->first(fn ($account) => (int) $account->id === (int) ($saveFromId ?? 0));
            $chosenTo = $savingsAccounts->first(fn ($account) => (int) $account->id === (int) ($saveToId ?? 0));
            $transferAsk = $chosenFrom && $chosenTo
                ? __('Перевести :amount с «:from» на «:to»?', ['amount' => money((int) \App\Support\Money::toCents((string) ($saveAmount ?? '')) ?: $left), 'from' => $chosenFrom->name, 'to' => $chosenTo->name])
                : null;
        @endphp
        <tr wire:key="savings-line-{{ $line->id }}" class="budget-parent">
            <td colspan="6" class="px-3 py-3">
                <div class="flex w-full items-start justify-between gap-2">
                    <div class="min-w-0 flex-1">
                        <button type="button" @if ($monthOpen) wire:click="editLine({{ $line->id }})" @endif class="inline-flex min-w-0 items-center gap-2 text-left text-lg font-medium">
                            <x-mark :for="$line->title" kind="expense" icon="piggy" class="h-9 w-9" />
                            <span class="min-w-0">
                                <span class="flex flex-wrap items-center gap-2">
                                    <span class="text-lg font-medium">{{ $line->title }}</span>
                                    <span class="rounded-full bg-sky-100 px-2 py-0.5 text-sm font-medium text-sky-900">{{ __('Отложить') }}</span>
                                </span>
                                @if ($line->expected_on)
                                    <span class="mt-0.5 block text-base font-normal text-stone-400">{{ ru_date($line->expected_on) }}</span>
                                @endif
                            </span>
                        </button>
                    </div>
                    @if ($monthOpen && (int) $line->fulfilled_cents === 0)
                        @include('livewire.budget.partials.plan-delete')
                    @endif
                </div>
                @include('livewire.budget.partials.budget-progress', [
                    'planned' => $line->amount_cents,
                    'actual' => $covered,
                    'meter' => $meter,
                    'done' => $done,
                    'percent' => $percent,
                    'click' => $monthOpen ? 'editLine('.$line->id.')' : null,
                    'label' => __('Изменить план ').$line->title,
                    'kind' => 'savings',
                    'spendableDays' => null,
                ])
                @if ($monthOpen && $left > 0 && ! $formOpen)
                    <div class="mt-2">
                        <button type="button" wire:click="openSavingsTransfer({{ $line->id }})" class="budget-record">{{ __('Отложить') }}</button>
                    </div>
                @endif
                @if ($formOpen)
                    <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                        @if ($savingsAccounts->isEmpty())
                            <p class="text-base text-rose-700 sm:col-span-2">{{ __('Сначала добавьте накопительный счёт.') }}</p>
                        @else
                            <label class="block min-w-0">
                                <span class="text-base text-stone-500">{{ __('Откуда') }}</span>
                                <select wire:model.live="saveFromId" class="mt-1 w-full rounded-xl border border-stone-200 px-3 py-2 text-base">
                                    <option value="">{{ __('Выберите расчётный счёт') }}</option>
                                    @foreach ($operatingAccounts as $account)
                                        <option value="{{ $account->id }}">{{ $account->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="block min-w-0">
                                <span class="text-base text-stone-500">{{ __('Куда') }}</span>
                                <select wire:model.live="saveToId" class="mt-1 w-full rounded-xl border border-stone-200 px-3 py-2 text-base">
                                    <option value="">{{ __('Выберите накопительный счёт.') }}</option>
                                    @foreach ($savingsAccounts as $account)
                                        <option value="{{ $account->id }}">{{ $account->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="block min-w-0">
                                <span class="text-base text-stone-500">{{ __('Сумма, €') }}</span>
                                <input wire:model="saveAmount" data-money inputmode="decimal" class="mt-1 w-full rounded-xl border border-stone-200 px-3 py-2 text-base">
                            </label>
                            <label class="block min-w-0">
                                <span class="text-base text-stone-500">{{ __('Дата') }}</span>
                                <x-date-input wire:model="saveDate" class="mt-1 block w-full rounded-xl border border-stone-200 px-3 py-2 text-base" />
                            </label>
                        @endif
                    </div>
                    @error('saveFromId') <p class="mt-2 text-base text-rose-700">{{ $message }}</p> @enderror
                    @error('saveToId') <p class="mt-2 text-base text-rose-700">{{ $message }}</p> @enderror
                    @error('saveAmount') <p class="mt-2 text-base text-rose-700">{{ $message }}</p> @enderror
                    @error('saveDate') <p class="mt-2 text-base text-rose-700">{{ $message }}</p> @enderror
                    <div class="mt-3 flex flex-wrap items-center gap-2">
                        @unless ($savingsAccounts->isEmpty())
                            <button type="button" wire:click="transferSavings" @if ($transferAsk) wire:confirm="{{ $transferAsk }}" @endif class="budget-record">{{ __('Перевести') }}</button>
                        @endunless
                        <button type="button" wire:click="cancelSavingsTransfer" class="text-base text-stone-500">{{ __('Отмена') }}</button>
                    </div>
                @endif
            </td>
        </tr>
        @if ($editingLineId === $line->id)
            <tr class="bg-sky-50/70">
                <td colspan="6" class="px-3 py-2">
                    @include('livewire.budget.partials.line-editor', ['kind' => 'expense', 'deals' => collect()])
                </td>
            </tr>
        @endif
    @endforeach
@endif
