<section class="rounded-3xl bg-white p-4 shadow-sm ring-1 ring-stone-900/5 sm:p-5" data-calc-root data-calc-financed="{{ $calculator['ready'] ? (int) $calculator['financed_cents'] : '' }}">
    <h2 class="text-lg font-medium text-ink">{{ __('Кредитный калькулятор') }}</h2>
    <p class="mt-1 text-base text-stone-600">{{ __('Информационный расчёт, ничего не сохраняется') }}</p>
    <p class="mt-2 text-base text-stone-600">{{ __('Оценка предложения купить в кредит или лизинг. График считается тем же способом, что при записи нового долга. Первый платёж условно через месяц.') }}</p>

    <div class="mt-4 space-y-3">
        <x-segmented :label="__('Вид')">
            <x-segmented-option wire:click="$set('calcProduct', 'loan')" :active="$calcProduct === 'loan'">{{ __('Кредит') }}</x-segmented-option>
            <x-segmented-option wire:click="$set('calcProduct', 'leasing')" :active="$calcProduct === 'leasing'">{{ __('Лизинг') }}</x-segmented-option>
        </x-segmented>

        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
            <label class="block">
                <span class="text-base text-stone-600">{{ __('Цена') }}</span>
                <input wire:model.live="calcAmount" data-calc="price" data-money inputmode="decimal" autocomplete="off" placeholder="0,00" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide">
            </label>
            <label class="block">
                <span class="text-base text-stone-600">{{ __('Первоначальный взнос') }}</span>
                <input wire:model.live="calcDown" data-calc="down" data-money inputmode="decimal" autocomplete="off" placeholder="{{ __('необязательно') }}" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide">
            </label>
        </div>

        @if ($calculator['ready'])
            <p class="text-base text-stone-600">{{ __('Финансируемая сумма') }}: {{ money((int) $calculator['financed_cents']) }}</p>
        @endif

        <label class="block">
            <span class="text-base text-stone-600">{{ __('Срок, месяцев') }}</span>
            <input wire:model.live="calcMonths" data-calc="months" inputmode="numeric" autocomplete="off" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide">
        </label>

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
                        <span class="text-base text-stone-600">{{ __('EURIBOR из предложения, %') }}</span>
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
                <span class="text-base text-stone-600">{{ __('Разовая комиссия') }}</span>
                <input wire:model.live="calcIssuanceFee" data-money inputmode="decimal" autocomplete="off" placeholder="{{ __('необязательно') }}" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide">
            </label>
        </div>

        <label class="flex items-start gap-2 text-base text-stone-700">
            <input type="checkbox" wire:model.live="calcFeeInLoan" class="mt-1 h-5 w-5 accent-tide">
            <span>{{ __('Комиссия входит в сумму кредита') }}</span>
        </label>
    </div>

    <dl class="mt-4 space-y-1.5 text-lg" aria-live="polite">
        <div class="flex items-start justify-between gap-3">
            <dt class="text-stone-700">{{ __('Месячный платёж') }}</dt>
            <dd class="shrink-0 font-semibold tabular-nums text-ink" data-calc-payment="{{ $calculator['ready'] ? (int) $calculator['burden_cents'] : '' }}">
                {{ $calculator['ready'] ? money((int) $calculator['burden_cents']) : '—' }}
            </dd>
        </div>
        @if ($calculator['ready'] && (int) $calculator['payment_cents'] !== (int) $calculator['burden_cents'])
            <div class="flex items-start justify-between gap-3">
                <dt class="text-stone-700">{{ __('Первый платёж') }}</dt>
                <dd class="shrink-0 font-semibold tabular-nums text-ink">{{ money((int) $calculator['payment_cents']) }}</dd>
            </div>
        @endif
        @if ($calculator['ready'] && (int) $calculator['last_payment_cents'] !== (int) $calculator['burden_cents'])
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

    @if ($calculator['ready'] && $calculator['charge_rate_milli'] !== null)
        <p class="mt-2 text-base text-stone-600">{{ __('Годовая ставка с комиссиями (GPL): :rate%', ['rate' => \App\Models\Debt::formatMilli((int) $calculator['charge_rate_milli'])]) }}</p>
    @endif

    @if ($calculator['ready'] && $calculator['room_cents'] !== null)
        @php
            $leftAfterPayment = (int) $calculator['room_cents'] - (int) $calculator['burden_cents'];
        @endphp
        <p class="mt-3 text-base text-stone-700">
            @if ($calculator['fits'] === true)
                {{ __('Платёж укладывается в запас после кредитов: да.') }}
                {{ __('После этого платежа в запасе после кредитов останется :left в месяц.', ['left' => money(max(0, $leftAfterPayment))]) }}
            @elseif ($calculator['fits'] === false)
                {{ __('Платёж укладывается в запас после кредитов: нет.') }}
                {{ __('После этого платежа в запасе после кредитов не останется свободных денег в месяц.') }}
            @endif
        </p>
    @endif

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
                                <span class="min-w-0 text-base font-medium text-ink">{{ __('Платёж') }} {{ $row['sequence'] }}</span>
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
                                <th class="px-2 py-2 font-medium">{{ __('Платёж') }}</th>
                                <th class="px-2 py-2 text-right font-medium">{{ __('Основная сумма до платежа') }}</th>
                                <th class="px-2 py-2 text-right font-medium">{{ __('Основная сумма') }}</th>
                                <th class="px-2 py-2 text-right font-medium">{{ __('Проценты') }}</th>
                                <th class="px-2 py-2 text-right font-medium">{{ __('Плата') }}</th>
                                <th class="px-2 py-2 text-right font-medium">{{ __('Сумма') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($calculator['rows'] as $row)
                                <tr wire:key="calc-row-{{ $row['sequence'] }}" class="border-b border-stone-200">
                                    <td class="px-2 py-2 whitespace-nowrap">{{ $row['sequence'] }}</td>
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
        <p class="mt-2 text-base text-stone-600">{{ __('Кнопка открывает форму нового долга. В сумму попадает финансируемая сумма. Если комиссия входит в сумму кредита, она уже внутри этой суммы, и поле платы за выдачу остаётся пустым. Банк, договор и дату там ещё нужно указать. Долг не записывается.') }}</p>
    @endif
</section>
