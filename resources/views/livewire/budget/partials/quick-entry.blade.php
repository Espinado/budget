@php
    $quickCategories = $categories->filter(fn ($category) => $category->type->value === $quickKind);
    $quickIsExpense = $quickKind === 'expense';
    $quickToday = app_date($asOf);
    $quickDateIsToday = $quickDate === $quickToday || \App\Support\AppDate::iso($quickDate) === $asOf;
    $quickChosenAccount = $accounts->firstWhere('id', (int) $quickAccountId);
    $quickChosenCategory = $quickCategories->firstWhere('id', (int) $quickCategoryId);
    $quickShowDate = ! $quickIsExpense || $quickDateOpen || ! $quickDateIsToday || $errors->has('quickDate');
    $quickShowDetails = ! $quickIsExpense || $quickDetailsOpen || $errors->has('quickNote') || $errors->has('quickReceipt');
    $quickShowTree = ! $quickIsExpense || $quickCategoryTreeOpen || $quickRecentCategories->isEmpty();
@endphp

@if ($quickIsExpense && $quickSavedLabel)
    <div class="rounded-3xl bg-white p-4 shadow-sm ring-1 ring-stone-900/5">
        <h2 class="text-lg font-semibold text-rose-800">{{ __('Новый расход') }}</h2>
        <p class="mt-3 text-base text-emerald-800">{{ $quickSavedLabel }}</p>
        <div class="mt-3 flex flex-wrap gap-2">
            <button type="button" wire:click="startAnotherQuickExpense" class="rounded-full bg-emerald-600 px-4 py-2 text-base font-medium text-white">{{ __('Ещё расход') }}</button>
            <button type="button" wire:click="closeQuick" class="rounded-full bg-rose-600 px-4 py-2 text-base font-medium text-white">{{ __('Закрыть') }}</button>
        </div>
    </div>
@else
<form wire:submit="saveQuick" class="rounded-3xl bg-white p-4 shadow-sm ring-1 ring-stone-900/5">
    <h2 class="text-lg font-semibold {{ $quickKind === 'income' ? 'text-emerald-800' : 'text-rose-800' }}">
        {{ $quickKind === 'income' ? 'Новый приход' : 'Новый расход' }}
    </h2>

    @if ($quickIsExpense && $quickRepeat)
        @php
            $repeatBits = [money((int) $quickRepeat->amount_cents), $quickRepeat->category->name];
            if (filled($quickRepeat->note)) {
                $repeatBits[] = $quickRepeat->note;
            }
            $repeatBits[] = $quickRepeat->account->name;
        @endphp
        <button type="button" wire:click="repeatLastExpense" class="mt-3 w-full rounded-2xl bg-rose-50 px-3 py-3 text-left text-base text-rose-900 ring-1 ring-rose-100">
            {{ __('Как в прошлый раз: :summary', ['summary' => implode(', ', $repeatBits)]) }}
        </button>
    @endif

    <div class="mt-3 grid grid-cols-1 gap-3 {{ $quickIsExpense ? '' : 'sm:grid-cols-2' }}">
        <label class="block">
            <span class="text-base text-stone-500">{{ __('Сумма, €') }}</span>
            <input @if ($quickIsExpense) wire:model.live="quickAmount" @else wire:model="quickAmount" @endif data-money inputmode="decimal" placeholder="10,00" class="mt-1 w-full rounded-xl border border-stone-200 px-3 py-2 text-lg outline-none focus:border-sky-500 {{ $errors->has('quickAmount') ? 'field-invalid' : '' }}">
            @error('quickAmount') <p class="mt-1 text-base text-rose-700">{{ $message }}</p> @enderror
        </label>

        @if ($quickIsExpense)
            <div class="block">
                @if ($quickShowDate)
                    <span class="text-base {{ $quickDateIsToday ? 'text-stone-500' : 'font-medium text-rose-800' }}">{{ __('Дата') }}</span>
                    <x-date-input wire:model.live="quickDate" class="mt-1 w-full rounded-xl border border-stone-200 px-3 py-2 text-base outline-none focus:border-sky-500 {{ $errors->has('quickDate') ? 'field-invalid' : '' }}" />
                @else
                    <button type="button" wire:click="revealQuickDate" class="text-left text-base text-stone-500">
                        {{ __('сегодня, :date', ['date' => $quickToday]) }}
                    </button>
                @endif
                @error('quickDate') <p class="mt-1 text-base text-rose-700">{{ $message }}</p> @enderror
            </div>

            <div class="block min-w-0">
                <span class="text-base text-stone-500">{{ __('Категория') }}</span>
                @if ($quickChosenCategory)
                    <p class="mt-1 text-base font-medium text-ink">{{ $quickChosenCategory->name }}</p>
                @endif
                @if ($quickRecentCategories->isNotEmpty())
                    <div class="mt-2 flex flex-wrap gap-2">
                        @foreach ($quickRecentCategories as $category)
                            <button
                                type="button"
                                wire:key="quick-recent-{{ $category->id }}"
                                wire:click="chooseQuickCategory({{ $category->id }})"
                                class="rounded-full px-3 py-2 text-base {{ (int) $quickCategoryId === (int) $category->id ? 'bg-sky-800 text-white' : 'bg-sky-50 text-sky-900 ring-1 ring-sky-100' }}"
                            >{{ $category->name }}</button>
                        @endforeach
                        <button type="button" wire:click="toggleQuickCategoryTree" class="rounded-full px-3 py-2 text-base text-sky-900 underline">{{ __('Другая') }}</button>
                    </div>
                @endif
                @if ($quickShowTree)
                    <div class="mt-2">
                        @include('livewire.budget.partials.category-picker', [
                            'property' => 'quickCategoryId',
                            'value' => $quickCategoryId,
                            'categories' => $quickCategories,
                            'placeholder' => __('Выберите категорию'),
                        ])
                    </div>
                @endif
                @error('quickCategoryId') <p class="mt-1 text-base text-rose-700">{{ $message }}</p> @enderror
            </div>
        @else
            <label class="block">
                <span class="text-base text-stone-500">{{ __('Дата') }}</span>
                <x-date-input wire:model.live="quickDate" class="mt-1 w-full rounded-xl border border-stone-200 px-3 py-2 text-base outline-none focus:border-sky-500 {{ $errors->has('quickDate') ? 'field-invalid' : '' }}" />
                @error('quickDate') <p class="mt-1 text-base text-rose-700">{{ $message }}</p> @enderror
            </label>
            <div class="block min-w-0 sm:col-span-2">
                <span class="text-base text-stone-500">{{ __('Категория') }}</span>
                @include('livewire.budget.partials.category-picker', [
                    'property' => 'quickCategoryId',
                    'value' => $quickCategoryId,
                    'categories' => $quickCategories,
                    'placeholder' => 'Выберите категорию',
                ])
                @error('quickCategoryId') <p class="mt-1 text-base text-rose-700">{{ $message }}</p> @enderror
            </div>
        @endif

        @if ($quickLines->count() > 1)
            <label class="block sm:col-span-2">
                <span class="text-base text-stone-500">{{ $quickIsExpense ? __('К какой строке') : __('Пункт плана') }}</span>
                <select wire:model="quickLineId" class="mt-1 w-full rounded-xl border border-stone-200 px-3 py-2 text-base outline-none focus:border-sky-500 {{ $errors->has('quickLineId') ? 'field-invalid' : '' }}">
                    <option value="">{{ __('Выберите пункт') }}</option>
                    @foreach ($quickLines as $line)
                        <option value="{{ $line->id }}">{{ $line->title }}{{ $line->expected_on ? ' · '.($line->installment ? ru_pay_date($line->expected_on) : ru_date($line->expected_on)) : '' }}</option>
                    @endforeach
                </select>
                @error('quickLineId') <p class="mt-1 text-base text-rose-700">{{ $message }}</p> @enderror
            </label>
        @endif

        @if ($quickIsExpense)
            <div class="block">
                <span class="text-base text-stone-500">{{ __('Счёт') }}</span>
                @if ($quickChosenAccount)
                    <p class="mt-1 text-base font-medium text-ink">{{ __('с :account', ['account' => $quickChosenAccount->name]) }}</p>
                @endif
                @if ($quickOperatingAccounts->count() !== 1 || ! $quickChosenAccount)
                    <select wire:model.live="quickAccountId" class="mt-1 w-full rounded-xl border border-stone-200 px-3 py-2 text-base outline-none focus:border-sky-500 {{ $errors->has('quickAccountId') ? 'field-invalid' : '' }}">
                        <option value="">{{ __('Выберите счёт') }}</option>
                        @foreach ($quickOperatingAccounts as $account)
                            <option value="{{ $account->id }}">{{ $account->name }}</option>
                        @endforeach
                    </select>
                @endif
                @error('quickAccountId') <p class="mt-1 text-base text-rose-700">{{ $message }}</p> @enderror
            </div>
            <button type="button" wire:click="toggleQuickDetails" class="justify-self-start text-base text-sky-900 underline">{{ __('Подробнее') }}</button>
        @else
            <label class="block">
                <span class="text-base text-stone-500">{{ __('Счёт') }}</span>
                <select wire:model="quickAccountId" class="mt-1 w-full rounded-xl border border-stone-200 px-3 py-2 text-base outline-none focus:border-sky-500 {{ $errors->has('quickAccountId') ? 'field-invalid' : '' }}">
                    <option value="">{{ __('Выберите счёт') }}</option>
                    @foreach ($accounts as $account)
                        <option value="{{ $account->id }}">{{ $account->name }}</option>
                    @endforeach
                </select>
                @error('quickAccountId') <p class="mt-1 text-base text-rose-700">{{ $message }}</p> @enderror
            </label>
        @endif

        @if ($quickShowDetails)
            <label class="block">
                <span class="text-base text-stone-500">{{ __('Примечание') }}</span>
                <input wire:model="quickNote" list="note-suggestions-{{ $quickKind }}" autocomplete="off" maxlength="200" placeholder="{{ __('Например, магазин') }}" class="mt-1 w-full rounded-xl border border-stone-200 px-3 py-2 text-base outline-none focus:border-sky-500 {{ $errors->has('quickNote') ? 'field-invalid' : '' }}">
                @error('quickNote') <p class="mt-1 text-base text-rose-700">{{ $message }}</p> @enderror
            </label>
            <label class="block sm:col-span-2">
                <span class="text-base text-stone-500">{{ __('Чек') }}</span>
                <input type="file" wire:model="quickReceipt" accept="image/*" capture="environment" class="mt-1 block w-full rounded-xl border border-stone-200 px-2 py-2 text-base {{ $errors->has('quickReceipt') ? 'field-invalid' : '' }}">
                @error('quickReceipt') <p class="mt-1 text-base text-rose-700">{{ $message }}</p> @enderror
                @if ($quickReceipt)
                    <img src="{{ $quickReceipt->temporaryUrl() }}" alt="{{ __('Предпросмотр чека') }}" class="mt-2 h-28 w-28 rounded-xl object-cover">
                @endif
            </label>
        @endif
    </div>
    <div class="mt-3 flex flex-wrap gap-2">
        <x-save-button
            target="saveQuick"
            class="rounded-full bg-emerald-600 px-4 py-2 text-base font-medium text-white disabled:bg-stone-300 disabled:text-stone-600"
            :disabled="$quickIsExpense && trim($quickAmount) === ''"
        >{{ __('Записать') }}</x-save-button>
        <button type="button" wire:click="closeQuick" class="rounded-full bg-rose-600 px-4 py-2 text-base font-medium text-white">{{ __('Отмена') }}</button>
    </div>
</form>
@endif
