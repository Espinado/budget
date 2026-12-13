<section class="rounded-3xl bg-white p-4 shadow-sm ring-1 ring-stone-900/5 sm:p-5" data-calc-root>
    <h2 class="text-lg font-medium text-ink">{{ __('Кредитный калькулятор') }}</h2>
    <p class="mt-1 text-base text-stone-600">{{ __('Информационный расчёт, ничего не сохраняется') }}</p>
    <p class="mt-2 text-base text-stone-600">{{ __('Те же условия, что у нового долга банка или лизинга. График считается тем же способом, что при записи долга.') }}</p>

    <div class="mt-4 space-y-3">
        <x-segmented :label="__('Договор')">
            <x-segmented-option wire:click="$set('calcOrigin', 'new')" :active="$calcOrigin === 'new'">{{ __('Новый договор') }}</x-segmented-option>
            <x-segmented-option wire:click="$set('calcOrigin', 'running')" :active="$calcOrigin === 'running'">{{ __('Существующий договор') }}</x-segmented-option>
        </x-segmented>
        <x-segmented :label="__('Вид')">
            <x-segmented-option wire:click="$set('calcProduct', 'loan')" :active="$calcProduct === 'loan'">{{ __('Кредит') }}</x-segmented-option>
            <x-segmented-option wire:click="$set('calcProduct', 'leasing')" :active="$calcProduct === 'leasing'">{{ __('Лизинг') }}</x-segmented-option>
        </x-segmented>

        <label class="block">
            <span class="text-base text-stone-600">{{ $calcOrigin === 'running' ? __('Сколько осталось основной суммы') : __('Сумма') }}</span>
            <input wire:model.live="calcAmount" data-calc="principal" data-money inputmode="decimal" autocomplete="off" placeholder="0,00" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide">
        </label>

        @if ($calcOrigin === 'new')
            <label class="block">
                <span class="text-base text-stone-600">{{ __('Срок, месяцев') }}</span>
                <input wire:model.live="calcMonths" data-calc="months" inputmode="numeric" autocomplete="off" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide">
            </label>
        @endif

        <label class="block">
            <span class="text-base text-stone-600">{{ $calcOrigin === 'running' ? __('Дата следующего платежа') : __('Дата первого платежа') }}</span>
            <x-date-input wire:model.live="calcDate" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide" />
        </label>

        @if ($calcOrigin === 'running')
            <label class="block">
                <span class="text-base text-stone-600">{{ __('Дата окончания из банка') }}</span>
                <x-date-input wire:model.live="calcEnd" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide" />
            </label>
        @endif

        <x-segmented :label="__('Ставка')" :columns="3">
            <x-segmented-option wire:click="$set('calcInterest', 'none')" :active="$calcInterest === 'none'">{{ __('Без процентов') }}</x-segmented-option>
            <x-segmented-option wire:click="$set('calcInterest', 'fixed')" :active="$calcInterest === 'fixed'">{{ __('Фиксированная') }}</x-segmented-option>
            <x-segmented-option wire:click="$set('calcInterest', 'mixed')" :active="$calcInterest === 'mixed'">{{ __('С EURIBOR') }}</x-segmented-option>
        </x-segmented>

        @if ($calcInterest !== 'none')
            <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                <label class="block">
                    <span class="text-base text-stone-600">{{ $calcInterest === 'mixed' ? __('Надбавка банка, % годовых') : __('Ставка, % годовых') }}</span>
                    <input wire:model.live="calcFixed" data-calc="fixed" inputmode="decimal" autocomplete="off" placeholder="2,38" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide">
                </label>
                @if ($calcInterest === 'mixed')
                    <label class="block">
                        <span class="text-base text-stone-600">{{ $calcOrigin === 'running' ? __('EURIBOR из выписки, %') : __('EURIBOR из предложения, %') }}</span>
                        <input wire:model.live="calcEuribor" data-calc="euribor" inputmode="decimal" autocomplete="off" placeholder="2,477" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide">
                    </label>
                @endif
            </div>
        @endif

        @if ($calcInterest === 'mixed')
            <x-segmented :label="__('Срок EURIBOR')" :columns="3">
                <x-segmented-option wire:click="$set('calcTenor', '3')" :active="$calcTenor === '3'">{{ __('3 месяца') }}</x-segmented-option>
                <x-segmented-option wire:click="$set('calcTenor', '6')" :active="$calcTenor === '6'">{{ __('6 месяцев') }}</x-segmented-option>
                <x-segmented-option wire:click="$set('calcTenor', '12')" :active="$calcTenor === '12'">{{ __('12 месяцев') }}</x-segmented-option>
            </x-segmented>
            <label class="block">
                <span class="text-base text-stone-600">{{ __('Дата следующей смены ставки') }}</span>
                <x-date-input wire:model.live="calcReset" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide" />
            </label>
        @endif

        @if ($calcProduct === 'leasing')
            <label class="block">
                <span class="text-base text-stone-600">{{ __('Сколько останется выкупить в конце') }}</span>
                <input wire:model.live="calcResidual" data-money inputmode="decimal" autocomplete="off" placeholder="{{ __('необязательно') }}" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide">
            </label>
        @endif

        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
            <label class="block">
                <span class="text-base text-stone-600">{{ __('Ежемесячная плата') }}</span>
                <input wire:model.live="calcMonthlyFee" data-money inputmode="decimal" autocomplete="off" placeholder="{{ __('необязательно') }}" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide">
            </label>
            <label class="block">
                <span class="text-base text-stone-600">{{ __('Плата за выдачу') }}</span>
                <input wire:model.live="calcIssuanceFee" data-money inputmode="decimal" autocomplete="off" placeholder="{{ __('необязательно') }}" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide">
            </label>
        </div>
    </div>

    <dl class="mt-4 space-y-1.5 text-lg" aria-live="polite">
        <div class="flex items-start justify-between gap-3">
            <dt class="text-stone-700">{{ __('Месячный платёж') }}</dt>
            <dd class="shrink-0 font-semibold tabular-nums text-ink" data-calc-payment="{{ $calculator['ready'] ? (int) $calculator['payment_cents'] : '' }}">
                {{ $calculator['ready'] ? money((int) $calculator['payment_cents']) : '—' }}
            </dd>
        </div>
        @if ($calculator['ready'] && $calculator['payment_differs'])
            <div class="flex items-start justify-between gap-3">
                <dt class="text-stone-700">{{ __('Последний платёж') }}</dt>
                <dd class="shrink-0 font-semibold tabular-nums text-ink">{{ money((int) $calculator['last_payment_cents']) }}</dd>
            </div>
        @endif
        <div class="flex items-start justify-between gap-3">
            <dt class="text-stone-700">{{ __('Всего к выплате') }}</dt>
            <dd class="shrink-0 font-semibold tabular-nums text-ink">{{ $calculator['ready'] ? money((int) $calculator['total_cents']) : '—' }}</dd>
        </div>
        <div class="flex items-start justify-between gap-3">
            <dt class="text-stone-700">{{ __('Переплата') }}</dt>
            <dd class="shrink-0 font-semibold tabular-nums text-ink">{{ $calculator['ready'] ? money((int) $calculator['overpayment_cents']) : '—' }}</dd>
        </div>
    </dl>

    @if ($calculator['note'] !== '')
        <p class="mt-2 text-base text-stone-600">{{ $calculator['note'] }}</p>
    @endif

    @if ($calculator['ready'])
        <details class="mt-4 rounded-2xl bg-stone-50 p-3 ring-1 ring-stone-900/5">
            <summary class="cursor-pointer text-base font-medium text-ink">{{ __('График') }}</summary>
            <div class="fm-debt-schedule mt-3">
                <ul class="fm-debt-schedule-cards space-y-2 md:hidden" style="max-height: 18rem; overflow: auto; overscroll-behavior: contain">
                    @foreach ($calculator['rows'] as $row)
                        <li wire:key="calc-card-{{ $row['sequence'] }}" class="rounded-2xl border border-stone-200 bg-white px-3 py-3">
                            <div class="grid grid-cols-[minmax(0,1fr)_auto] items-baseline gap-x-3">
                                <span class="min-w-0 text-base font-medium text-ink">
                                    {{ $row['due_on'] ? ru_pay_date($row['due_on']) : __('дата не указана') }}
                                </span>
                                <span class="text-right text-base font-semibold tabular-nums whitespace-nowrap text-ink">{{ money((int) $row['total_cents']) }}</span>
                            </div>
                            <dl class="fm-debt-schedule-card-rows mt-2 grid grid-cols-[minmax(0,1fr)_auto] gap-x-3 gap-y-1 text-base text-stone-600">
                                <dt class="min-w-0">{{ __('Основная сумма') }}</dt>
                                <dd class="text-right tabular-nums whitespace-nowrap">{{ money((int) $row['principal_cents']) }}</dd>
                                <dt class="min-w-0">{{ __('Проценты') }}</dt>
                                <dd class="text-right tabular-nums whitespace-nowrap">{{ money((int) $row['interest_cents']) }}</dd>
                                @if (((int) $row['fee_cents'] + (int) $row['other_cents']) > 0)
                                    <dt class="min-w-0">{{ __('Плата') }}</dt>
                                    <dd class="text-right tabular-nums whitespace-nowrap">{{ money((int) $row['fee_cents'] + (int) $row['other_cents']) }}</dd>
                                @endif
                            </dl>
                        </li>
                    @endforeach
                </ul>
                <div class="fm-debt-schedule-table hidden md:block" style="overflow: auto; max-height: 18rem">
                    <table class="w-full border-collapse text-base" style="min-width: 36rem">
                        <thead>
                            <tr class="border-b border-stone-200 text-left text-stone-600" style="position: sticky; top: 0; background: var(--card); z-index: 1">
                                <th class="px-2 py-2 font-medium">{{ __('Дата') }}</th>
                                <th class="px-2 py-2 text-right font-medium">{{ __('Основная сумма до платежа') }}</th>
                                <th class="px-2 py-2 text-right font-medium">{{ __('Основная сумма') }}</th>
                                <th class="px-2 py-2 text-right font-medium">{{ __('Проценты') }}</th>
                                <th class="px-2 py-2 text-right font-medium">{{ __('Плата') }}</th>
                                <th class="px-2 py-2 text-right font-medium">{{ __('Платёж') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($calculator['rows'] as $row)
                                <tr wire:key="calc-row-{{ $row['sequence'] }}" class="border-b border-stone-200">
                                    <td class="px-2 py-2 whitespace-nowrap">{{ $row['due_on'] ? ru_pay_date($row['due_on']) : __('дата не указана') }}</td>
                                    <td class="px-2 py-2 text-right tabular-nums whitespace-nowrap">{{ money((int) $row['principal_before_cents']) }}</td>
                                    <td class="px-2 py-2 text-right tabular-nums whitespace-nowrap">{{ money((int) $row['principal_cents']) }}</td>
                                    <td class="px-2 py-2 text-right tabular-nums whitespace-nowrap">{{ money((int) $row['interest_cents']) }}</td>
                                    <td class="px-2 py-2 text-right tabular-nums whitespace-nowrap">{{ money((int) $row['fee_cents'] + (int) $row['other_cents']) }}</td>
                                    <td class="px-2 py-2 text-right font-medium tabular-nums whitespace-nowrap">{{ money((int) $row['total_cents']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </details>
        <button type="button" wire:click="createDebtFromCalculator" class="mt-4 w-full rounded-2xl bg-sky-800 px-4 py-3 text-base font-medium text-white sm:w-auto">{{ __('Создать долг с этими условиями') }}</button>
        <p class="mt-2 text-base text-stone-600">{{ __('Кнопка открывает форму нового долга с этими полями. Банк, договор и счёт там ещё нужно указать. Долг не записывается.') }}</p>
    @endif
</section>
