@php
    $bookedCents = (int) collect($operationTransactions ?? [])->sum('amount_cents');
    $leftCents = max(0, (int) $line->amount_cents - $bookedCents);
    $amountPlaceholder = $leftCents > 0 ? \App\Support\Money::toInput($leftCents) : '';
    $operationIsExpense = ($kind ?? null) === 'expense';
    $operationTodayIso = $asOf ?? $operationDate;
    $operationToday = app_date($operationTodayIso);
    $operationDateIsToday = $operationDate === $operationToday || \App\Support\AppDate::iso($operationDate) === $operationTodayIso;
    $operationAccounts = $operationIsExpense ? $quickOperatingAccounts : $accounts;
    $operationChosenAccount = $accounts->firstWhere('id', (int) $operationAccountId);
    $operationShowDate = ! $operationIsExpense || $operationDateOpen || ! $operationDateIsToday || $errors->has('operationDate');
@endphp
<form wire:submit="addOperation" class="mt-3 border-t border-sky-100 pt-3" data-focus-fields>
    <p class="text-base text-stone-600">{{ __('План на месяц :amount. Каждую операцию записываем отдельно, не всю сумму сразу.', ['amount' => money($line->amount_cents)]) }}</p>
    @if ($operationIsExpense)
        <div class="mt-2 grid grid-cols-1 gap-3">
            <label class="block">
                <span class="text-base text-stone-500">{{ __('Сумма операции, €') }}</span>
                <input wire:model="operationAmount" data-money inputmode="decimal" placeholder="{{ $amountPlaceholder }}" class="mt-1 w-full rounded-xl border border-stone-200 px-2 py-2 text-lg outline-none focus:border-sky-500 {{ $errors->has('operationAmount') ? 'field-invalid' : '' }}">
            </label>
            <div class="block">
                @if ($operationShowDate)
                    <span class="text-base {{ $operationDateIsToday ? 'text-stone-500' : 'font-medium text-rose-800' }}">{{ __('Дата') }}</span>
                    <x-date-input wire:model.live="operationDate" class="mt-1 w-full rounded-xl border border-stone-200 px-2 py-2 text-base outline-none focus:border-sky-500 {{ $errors->has('operationDate') ? 'field-invalid' : '' }}" />
                @else
                    <button type="button" wire:click="revealOperationDate" class="text-left text-base text-stone-500">
                        {{ __('сегодня, :date', ['date' => $operationToday]) }}
                    </button>
                @endif
                @error('operationDate') <p class="mt-1 text-base text-rose-700">{{ $message }}</p> @enderror
            </div>
            <div class="block">
                <span class="text-base text-stone-500">{{ __('Счёт') }}</span>
                @if ($operationChosenAccount)
                    <p class="mt-1 text-base font-medium text-ink">{{ __('с :account', ['account' => $operationChosenAccount->name]) }}</p>
                @endif
                @if ($operationAccounts->count() !== 1 || ! $operationChosenAccount)
                    <select wire:model.live="operationAccountId" class="mt-1 w-full rounded-xl border border-stone-200 px-2 py-2 text-base outline-none focus:border-sky-500 {{ $errors->has('operationAccountId') ? 'field-invalid' : '' }}">
                        <option value="">{{ __('Выберите счёт') }}</option>
                        @foreach ($operationAccounts as $account)
                            <option value="{{ $account->id }}">{{ $account->name }}</option>
                        @endforeach
                    </select>
                @endif
                @error('operationAccountId') <p class="mt-1 text-base text-rose-700">{{ $message }}</p> @enderror
            </div>
            <label class="block">
                <span class="text-base text-stone-500">{{ __('Примечание') }}</span>
                <input wire:model="operationNote" list="note-suggestions-{{ $kind }}" autocomplete="off" maxlength="200" placeholder="{{ __('Например, поездка') }}" class="mt-1 w-full rounded-xl border border-stone-200 px-2 py-2 text-base outline-none focus:border-sky-500 {{ $errors->has('operationNote') ? 'field-invalid' : '' }}">
            </label>
            <label class="block">
                <span class="text-base text-stone-500">{{ __('Чек') }}</span>
                <input type="file" wire:model="operationReceipt" accept="image/*" capture="environment" class="mt-1 block w-full rounded-xl border border-stone-200 px-2 py-2 text-base {{ $errors->has('operationReceipt') ? 'field-invalid' : '' }}">
                @error('operationReceipt') <p class="mt-1 text-base text-rose-700">{{ $message }}</p> @enderror
                @if ($operationReceipt)
                    <img src="{{ $operationReceipt->temporaryUrl() }}" alt="{{ __('Предпросмотр чека') }}" class="mt-2 h-24 w-24 rounded-xl object-cover">
                @endif
            </label>
            <div class="flex flex-wrap gap-2">
                <button type="submit" class="rounded-full bg-emerald-600 px-3 py-2 text-base font-medium text-white">{{ __('Добавить') }}</button>
                <button type="button" wire:click="cancelOperation" class="rounded-full bg-rose-600 px-3 py-2 text-base font-medium text-white">{{ __('Отмена') }}</button>
            </div>
        </div>
    @else
        <div class="mt-2 grid grid-cols-1 gap-2 sm:flex sm:flex-wrap sm:items-end">
            <label class="block w-36">
                <span class="text-base text-stone-500">{{ __('Сумма операции, €') }}</span>
                <input wire:model="operationAmount" data-money inputmode="decimal" placeholder="{{ $amountPlaceholder }}" class="mt-1 w-full rounded-xl border border-stone-200 px-2 py-2 text-lg outline-none focus:border-sky-500 {{ $errors->has('operationAmount') ? 'field-invalid' : '' }}">
            </label>
            <label class="block">
                <span class="text-base text-stone-500">{{ __('Дата') }}</span>
                <x-date-input wire:model="operationDate" class="mt-1 w-full min-w-0 rounded-xl border border-stone-200 px-2 py-2 text-base outline-none focus:border-sky-500 sm:w-auto {{ $errors->has('operationDate') ? 'field-invalid' : '' }}" />
            </label>
            <label class="block min-w-36">
                <span class="text-base text-stone-500">{{ __('Счёт') }}</span>
                <select wire:model="operationAccountId" class="mt-1 w-full rounded-xl border border-stone-200 px-2 py-2 text-base outline-none focus:border-sky-500 {{ $errors->has('operationAccountId') ? 'field-invalid' : '' }}">
                    <option value="">{{ __('Выберите счёт') }}</option>
                    @foreach ($accounts as $account)
                        <option value="{{ $account->id }}">{{ $account->name }}</option>
                    @endforeach
                </select>
                @error('operationAccountId') <p class="mt-1 text-base text-rose-700">{{ $message }}</p> @enderror
            </label>
            <label class="block min-w-40 flex-1">
                <span class="text-base text-stone-500">{{ __('Примечание') }}</span>
                <input wire:model="operationNote" list="note-suggestions-{{ $kind }}" autocomplete="off" maxlength="200" placeholder="{{ __('Например, поездка') }}" class="mt-1 w-full rounded-xl border border-stone-200 px-2 py-2 text-base outline-none focus:border-sky-500 {{ $errors->has('operationNote') ? 'field-invalid' : '' }}">
            </label>
            <label class="block min-w-40">
                <span class="text-base text-stone-500">{{ __('Чек') }}</span>
                <input type="file" wire:model="operationReceipt" accept="image/*" capture="environment" class="mt-1 block w-full rounded-xl border border-stone-200 px-2 py-2 text-base {{ $errors->has('operationReceipt') ? 'field-invalid' : '' }}">
                @error('operationReceipt') <p class="mt-1 text-base text-rose-700">{{ $message }}</p> @enderror
                @if ($operationReceipt)
                    <img src="{{ $operationReceipt->temporaryUrl() }}" alt="{{ __('Предпросмотр чека') }}" class="mt-2 h-24 w-24 rounded-xl object-cover">
                @endif
            </label>
            <button type="submit" class="rounded-full bg-emerald-600 px-3 py-2 text-base font-medium text-white">{{ __('Добавить') }}</button>
            <button type="button" wire:click="cancelOperation" class="rounded-full bg-rose-600 px-3 py-2 text-base font-medium text-white">{{ __('Отмена') }}</button>
        </div>
    @endif
    @error('operationAmount') <p class="mt-1 text-base text-rose-700">{{ $message }}</p> @enderror
    @if (! $operationIsExpense)
        @error('operationDate') <p class="mt-1 text-base text-rose-700">{{ $message }}</p> @enderror
    @endif
</form>
