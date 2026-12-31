<div class="space-y-6">
    <div>
        <x-back-link :href="route('debts')">{{ __('← К долгам') }}</x-back-link>
        <h1 class="mt-2 text-2xl font-semibold tracking-tight sm:text-3xl">{{ $debt->counterparty }}</h1>
        <p class="mt-2 text-base text-stone-600">{{ $debt->kind->value === 'bank' ? $debt->kind->label() : $debt->direction->label() }}@if ($debt->contract_number) · {{ $debt->contract_number }}@endif · {{ $debt->rateLabel() }}@if ($debt->rate_effective_on) · {{ __('с') }} {{ ru_pay_date($debt->rate_effective_on) }}@endif</p>
        @if (session('status'))
            <p class="mt-3 rounded-2xl bg-emerald-50 px-4 py-3 text-base text-emerald-800">{{ session('status') }}</p>
        @endif
        @if ($earlyNotice && (! session('status') || app(\App\Support\EarlyPayoff::class)->isScheduleNotice($earlyNotice)))
            @if ($earlyNotice === __('Кредит закрыт.'))
                <p class="mt-3 rounded-2xl bg-tide-soft px-4 py-3 text-base text-tide">
                    <span class="inline-flex items-center gap-1">
                        {{ $earlyNotice }}
                        <details class="forecast-tip">
                            <summary aria-label="{{ __('Пояснение: пересчёт после оплаты') }}">i</summary>
                            <div class="forecast-bubble" role="tooltip">
                                <dl>{{ __('Режим меняется в форме оплаты. Пока другой не выбран, действует «Сократить срок».') }}</dl>
                            </div>
                        </details>
                    </span>
                </p>
            @else
                <p class="mt-3">
                    <details class="forecast-tip">
                        <summary aria-label="{{ __('Пояснение: пересчёт после оплаты') }}">i</summary>
                        <div class="forecast-bubble" role="tooltip">
                            <dl>{{ $earlyNotice }} {{ __('Режим меняется в форме оплаты. Пока другой не выбран, действует «Сократить срок».') }}</dl>
                        </div>
                    </details>
                </p>
            @endif
        @endif
    </div>

    <section class="rounded-3xl bg-white p-4 shadow-sm ring-1 ring-stone-900/5 sm:p-5">
        @php
            $parts = $debt->kind->value === 'bank' ? $debt->remainingPaymentParts() : null;
            $balanceTip = $debt->kind->value === 'bank'
                ? $debt->balanceCaption().'. '.__('Закрыть кредит сегодня — отдельный расчёт.')
                : __('Остаток личного долга — основная сумма, которую ещё нужно вернуть.');
            $interestTip = ($parts['accrued_today'] ?? false)
                ? __('Это проценты, которые уже начислены на сегодня.')
                : __('Проценты внутри оставшихся платежей, если платить в срок.');
            $paymentPrincipal = (int) ($parts['principal_cents'] ?? 0);
            $todayPrincipal = $debt->principalShownCents();
            $sumPrincipal = ($parts['accrued_today'] ?? false) ? $todayPrincipal : $paymentPrincipal;
            $sumParts = [$sumPrincipal, (int) ($parts['interest_cents'] ?? 0)];
            if (($parts['fee_cents'] ?? 0) > 0) {
                $sumParts[] = (int) $parts['fee_cents'];
            }
            if (($parts['other_cents'] ?? 0) > 0) {
                $sumParts[] = (int) $parts['other_cents'];
            }
            $sumCents = array_sum($sumParts) - (int) ($parts['paid_cents'] ?? 0);
            $sumLine = null;
            if ($parts && $sumCents === $debt->shownBalanceCents()) {
                $sumLine = implode(' + ', array_map(fn (int $cents): string => money($cents), $sumParts));
            if ((int) ($parts['paid_cents'] ?? 0) > 0) {
                $sumLine .= ' − '.money((int) $parts['paid_cents']);
            }
            $sumLine .= ' = '.money($debt->shownBalanceCents());
            $balanceTip = $debt->balanceCaption().'. '.$sumLine.'.';
            if (! $parts['accrued_today']) {
                $interestTip = $sumLine.' '.__('(расчёт)');
            }
        }
        @endphp
        <dl class="fm-debt-summary grid grid-cols-[minmax(0,1fr)_auto] items-baseline gap-x-3 gap-y-2 text-lg">
            <dt class="min-w-0 text-stone-600" title="{{ $balanceTip }}">
                <span class="inline-flex items-center gap-1">
                    {{ __('Остаток') }}
                    <details class="forecast-tip">
                        <summary aria-label="{{ __('Пояснение: остаток') }}">i</summary>
                        <div class="forecast-bubble" role="tooltip">
                            <dl>{{ $balanceTip }}</dl>
                        </div>
                    </details>
                </span>
            </dt>
            <dd class="text-right font-semibold tabular-nums whitespace-nowrap">{{ money($debt->shownBalanceCents()) }}</dd>
            @if ($parts)
                @if ($parts['accrued_today'])
                    <dt class="min-w-0 text-stone-600">{{ __('Основная сумма') }}</dt>
                    <dd class="text-right tabular-nums whitespace-nowrap">{{ money($todayPrincipal) }}</dd>
                @else
                    <dt class="min-w-0 text-stone-600" title="{{ __('Основная сумма в оставшихся платежах. Последний платёж может не закрывать долг целиком.') }}">
                        <span class="inline-flex items-center gap-1">
                            {{ __('Основная сумма в платежах') }}
                            <details class="forecast-tip">
                                <summary aria-label="{{ __('Пояснение: основная сумма в оставшихся платежах') }}">i</summary>
                                <div class="forecast-bubble" role="tooltip">
                                    <dl>{{ __('Основная сумма в оставшихся платежах. Последний платёж может не закрывать долг целиком.') }}</dl>
                                </div>
                            </details>
                        </span>
                    </dt>
                    <dd class="text-right tabular-nums whitespace-nowrap">{{ money($paymentPrincipal) }}</dd>
                @endif
                <dt class="min-w-0 text-stone-600" title="{{ $interestTip }}">
                    <span class="inline-flex items-center gap-1">
                        {{ $parts['accrued_today'] ? __('Проценты, уже начисленные') : __('Проценты по оставшимся платежам') }}
                        <details class="forecast-tip">
                            <summary aria-label="{{ __('Пояснение: проценты') }}">i</summary>
                            <div class="forecast-bubble" role="tooltip">
                                <dl>{{ $interestTip }}</dl>
                            </div>
                        </details>
                    </span>
                </dt>
                <dd class="text-right tabular-nums whitespace-nowrap">{{ money($parts['interest_cents']) }}</dd>
                @if ($parts['fee_cents'] > 0)
                    <dt class="min-w-0 text-stone-600">{{ __('Плата за обслуживание') }}</dt>
                    <dd class="text-right tabular-nums whitespace-nowrap">{{ money($parts['fee_cents']) }}</dd>
                @endif
                @if ($parts['other_cents'] > 0)
                    <dt class="min-w-0 text-stone-600">{{ __('Плата за выдачу') }}</dt>
                    <dd class="text-right tabular-nums whitespace-nowrap">{{ money($parts['other_cents']) }}</dd>
                @endif
                @if ($parts['paid_cents'] > 0)
                    <dt class="min-w-0 text-stone-600">{{ __('Уже оплачено') }}</dt>
                    <dd class="text-right tabular-nums whitespace-nowrap">− {{ money($parts['paid_cents']) }}</dd>
                @endif
            @endif
        </dl>
        @if ($debt->balanceCaption() !== __('сумма оставшихся платежей'))
            <p class="mt-2 text-sm text-stone-500">{{ $debt->balanceCaption() }}</p>
        @endif
        <dl class="fm-debt-summary mt-2 grid grid-cols-[minmax(0,1fr)_auto] items-baseline gap-x-3 gap-y-2 text-lg">
            <dt class="min-w-0 text-stone-600">{{ __('Ближайший платёж') }}</dt>
            <dd class="text-right tabular-nums">
                @if ($next)
                    <span class="block whitespace-nowrap">{{ money($next->outstandingCents()) }}</span>
                    <span class="mt-0.5 block text-sm font-normal text-stone-500">
                        {{ $next->due_on ? ru_pay_date($next->due_on) : __('дата не указана') }}
                    </span>
                    @if ($next->paidCents() > 0)
                        <span class="mt-0.5 block text-sm font-normal text-stone-500">{{ __('Оплачено') }} {{ money($next->paidCents()) }} {{ __('из') }} {{ money($next->total_cents) }}</span>
                    @endif
                @else
                    {{ __('выплачен') }}
                @endif
            </dd>
            <dt class="min-w-0 text-stone-600">{{ __('Платежи') }}</dt>
            <dd class="text-right tabular-nums whitespace-nowrap">{{ __('Оплачено') }} {{ $progress['paid'] }} {{ __('из') }} {{ $progress['total'] }}</dd>
            @if ($debt->reference)
                <dt class="min-w-0 text-stone-600">{{ __('Референс платежа') }}</dt>
                <dd class="text-right whitespace-nowrap">{{ $debt->reference }}</dd>
            @endif
        </dl>
        @if ($progress['total'] > 0)
            <div class="mt-3 h-2 overflow-hidden rounded-full bg-stone-100" aria-hidden="true">
                <span class="block h-full rounded-full bg-sky-800" style="width: {{ (int) round($progress['paid'] * 100 / $progress['total']) }}%"></span>
            </div>
        @endif
        @if ($next)
            <div class="mt-4 space-y-2">
                <button type="button" wire:click="startPay" data-focus-open @disabled(! $payReady) class="w-full rounded-2xl bg-emerald-600 px-4 py-3 text-base font-medium text-white disabled:bg-stone-300">{{ __('Оплатить') }}</button>
                @error('pay') <p class="text-base text-rose-700">{{ $message }}</p> @enderror
                @if ($payMode === 'choose')
                    <div class="flex flex-col gap-2" data-focus-fields>
                        <button type="button" wire:click="chooseVoluntary" class="rounded-2xl bg-sky-800 px-4 py-3 text-left text-base font-medium text-white">{{ __('Добровольный платёж') }}</button>
                        <p class="text-base text-stone-600">{{ __('Платёж вне графика на текущую дату. Он уменьшает долг и не оплачивает плановую строку.') }}</p>
                        <button type="button" wire:click="choosePayoff" class="rounded-2xl bg-sky-800 px-4 py-3 text-left text-base font-medium text-white">{{ __('Закрыть кредит полностью') }}</button>
                        <button type="button" wire:click="chooseInstallment" class="rounded-2xl bg-sky-800 px-4 py-3 text-left text-base font-medium text-white">{{ __('Оплатить ежемесячный платёж') }}</button>
                        <button type="button" wire:click="cancelPay" class="rounded-2xl bg-rose-600 px-4 py-3 text-base font-medium text-white">{{ __('Отмена') }}</button>
                    </div>
                @endif
                @if ($paying && $payLine)
                    @php
                        $checkingAccounts = $accounts->filter(fn ($account) => $account->role === \App\Enums\AccountRole::Operating)->values();
                        $chosenAccount = $checkingAccounts->first(fn ($account) => (int) $account->id === (int) ($payAccountId ?? 0));
                        $typedPay = \App\Support\Money::toCents(\App\Support\Money::normalize($operationAmount));
                        $fullPay = $payOpen && $typedPay !== null && $typedPay === (int) $payOutstanding;
                        $payAsk = $chosenAccount
                            ? __('Оплатить «:title» полностью, :amount со счёта :account?', ['title' => $payLine->title, 'amount' => money((int) $payLine->amount_cents), 'account' => $chosenAccount->name])
                            : __('Оплатить «:title» полностью, :amount?', ['title' => $payLine->title, 'amount' => money((int) $payLine->amount_cents)]);
                    @endphp
                    <form wire:submit="confirmPay" data-focus-fields class="flex flex-col gap-2">
                        <label class="block">
                            <span class="text-base text-stone-600">{{ __('Сумма операции, €') }}</span>
                            <input wire:model.live="operationAmount" data-money inputmode="decimal" autocomplete="off" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide {{ $errors->has('operationAmount') ? 'field-invalid' : '' }}">
                        </label>
                        <label class="block">
                            <span class="text-base text-stone-600">{{ __('Дата') }}</span>
                            <x-date-input wire:model="operationDate" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 text-base outline-none focus:border-tide" />
                        </label>
                        @if ($payNeedsDate)
                            <label class="block">
                                <span class="text-base text-stone-600">{{ __('Примечание') }}</span>
                                <input wire:model="operationNote" autocomplete="off" maxlength="200" placeholder="{{ __('Например, поездка') }}" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 text-base outline-none focus:border-tide {{ $errors->has('operationNote') ? 'field-invalid' : '' }}">
                            </label>
                            <label class="block">
                                <span class="text-base text-stone-600">{{ __('Чек') }}</span>
                                <input type="file" wire:model="operationReceipt" accept="image/*" capture="environment" class="mt-1 block w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 text-base {{ $errors->has('operationReceipt') ? 'field-invalid' : '' }}">
                                @error('operationReceipt') <p class="mt-1 text-base text-rose-700">{{ $message }}</p> @enderror
                                @if ($operationReceipt)
                                    <img src="{{ $operationReceipt->temporaryUrl() }}" alt="{{ __('Предпросмотр чека') }}" class="mt-2 h-24 w-24 rounded-xl object-cover">
                                @endif
                            </label>
                        @endif
                        <label class="block">
                            <span class="text-base text-stone-600">{{ __('Счёт') }}</span>
                            <select wire:model.live="payAccountId" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 text-base outline-none focus:border-tide">
                                <option value="">{{ __('Выберите счёт') }}</option>
                                @foreach ($checkingAccounts as $account)
                                    <option value="{{ $account->id }}">{{ $account->name }}</option>
                                @endforeach
                            </select>
                        </label>
                        @error('operationAmount') <p class="text-base text-rose-700">{{ $message }}</p> @enderror
                        @error('operationDate') <p class="text-base text-rose-700">{{ $message }}</p> @enderror
                        @error('operationAccountId') <p class="text-base text-rose-700">{{ $message }}</p> @enderror
                        <div class="grid grid-cols-2 gap-2">
                            <button type="button" wire:click="$set('earlyEffect', 'term')" class="rounded-2xl px-3 py-3 text-base font-medium {{ $earlyEffect === 'term' ? 'bg-sky-800 text-white' : 'bg-white text-stone-700 ring-1 ring-stone-200' }}">{{ __('Сократить срок') }}</button>
                            <button type="button" wire:click="$set('earlyEffect', 'payment')" class="rounded-2xl px-3 py-3 text-base font-medium {{ $earlyEffect === 'payment' ? 'bg-sky-800 text-white' : 'bg-white text-stone-700 ring-1 ring-stone-200' }}">{{ __('Уменьшить платёж') }}</button>
                        </div>
                        <div class="flex flex-col gap-2 sm:flex-row">
                            <button type="submit" @if ($fullPay && $chosenAccount) wire:confirm="{{ $payAsk }}" @endif class="rounded-2xl bg-emerald-600 px-4 py-3 text-base font-medium text-white">{{ __('Оплатить') }}</button>
                            <button type="button" wire:click="cancelPay" class="rounded-2xl bg-rose-600 px-4 py-3 text-base font-medium text-white">{{ __('Отмена') }}</button>
                        </div>
                    </form>
                @endif
                @if (in_array($payMode, ['early', 'voluntary'], true) && $early)
                    <div class="rounded-2xl bg-stone-50 p-3" data-focus-fields>
                        <p class="text-base font-medium">{{ __('Добровольный платёж') }}</p>
                        <p class="mt-2 text-base text-stone-600">{{ __('Платёж вне графика на текущую дату. Он уменьшает долг и не оплачивает плановую строку.') }}</p>
                        <label class="mt-3 block">
                            <span class="text-base text-stone-600">{{ __('Сумма добровольного платежа, €') }}</span>
                            <input wire:model.live="operationAmount" data-money inputmode="decimal" autocomplete="off" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide">
                        </label>
                        <p class="mt-2 text-base text-stone-600">{{ money($early['principal_cents']) }} + {{ money($early['interest_cents']) }}@if ($early['fee_cents'] > 0) + {{ money($early['fee_cents']) }}@endif = {{ money($early['total_cents']) }}</p>
                        <dl class="mt-2 grid grid-cols-[minmax(0,1fr)_auto] gap-x-3 gap-y-1 text-base">
                            <dt class="text-stone-600">{{ __('Остаток основной суммы') }}</dt>
                            <dd class="text-right tabular-nums">{{ money($early['principal_cents']) }}</dd>
                            <dt class="text-stone-600">{{ __('Проценты') }}</dt>
                            <dd class="text-right tabular-nums">{{ money($early['interest_cents']) }}</dd>
                            @if ($early['fee_cents'] > 0)
                                <dt class="text-stone-600">{{ __('Плата текущей строки') }}</dt>
                                <dd class="text-right tabular-nums">{{ money($early['fee_cents']) }}</dd>
                            @endif
                            <dt class="text-stone-600">{{ __('Оставшиеся платежи по графику') }}</dt>
                            <dd class="text-right tabular-nums">{{ money($early['schedule_left_cents']) }}</dd>
                            <dt class="font-medium">{{ __('Итого') }}</dt>
                            <dd class="text-right font-semibold tabular-nums">{{ money($early['total_cents']) }}</dd>
                        </dl>
                        @if ($early['from'] > $early['as_of'])
                            <p class="mt-2 text-base text-stone-600">{{ __('Проценты до') }} {{ ru_pay_date($early['from']) }} {{ __('уже входят в последний платёж.') }}</p>
                        @elseif ($early['daily'])
                            <p class="mt-2 text-base text-stone-600">{{ money($early['principal_cents']) }} × {{ $early['rate_label'] }} × {{ $early['days'] }} {{ __('дн.') }}</p>
                        @else
                            <p class="mt-2 text-base text-stone-600">{{ money($early['principal_cents']) }} × {{ $early['rate_label'] }} × {{ $early['days'] }} / {{ $early['day_basis'] }}</p>
                        @endif
                        @if ($early['capped'])
                            <p class="mt-2 text-base text-stone-600">{{ __('Итого не больше оставшихся платежей:') }} {{ money($early['schedule_left_cents']) }}.</p>
                        @endif
                        <p class="mt-2 text-base text-stone-600">{{ __('Итоговую сумму подтверждает счёт банка.') }}</p>
                        @if ($earlyPreview)
                            <p class="mt-2 text-base text-stone-600">{{ __('После платежа остаток основной суммы станет') }} {{ money($earlyPreview['principal_cents']) }}@if ($earlyPreview['closes']). {{ __('Кредит закроется.') }}@elseif (! $earlyPreview['applies'] && ! $earlyPreview['waits']), {{ __('срок сократится на') }} {{ $earlyPreview['months_shorter'] }} {{ __('мес.') }}@endif</p>
                            @if (! $earlyPreview['closes'])
                                <div class="mt-3 grid grid-cols-2 gap-2">
                                    <button type="button" wire:click="$set('earlyEffect', 'term')" class="rounded-2xl px-3 py-3 text-base font-medium {{ $earlyEffect === 'term' ? 'bg-sky-800 text-white' : 'bg-white text-stone-700 ring-1 ring-stone-200' }}">{{ __('Сократить срок') }}</button>
                                    <button type="button" wire:click="$set('earlyEffect', 'payment')" class="rounded-2xl px-3 py-3 text-base font-medium {{ $earlyEffect === 'payment' ? 'bg-sky-800 text-white' : 'bg-white text-stone-700 ring-1 ring-stone-200' }}">{{ __('Уменьшить платёж') }}</button>
                                </div>
                                @if ($earlyChoice)
                                    <p class="mt-2 text-base text-stone-600">{{ $earlyChoice }}</p>
                                @endif
                            @endif
                        @endif
                        @if ($payLine)
                            <form wire:submit="addOperation" class="mt-3 space-y-2">
                                <label class="block">
                                    <span class="text-base text-stone-600">{{ __('Дата') }}</span>
                                    <x-date-input wire:model.live="operationDate" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 text-base outline-none focus:border-tide" />
                                </label>
                                <label class="block">
                                    <span class="text-base text-stone-600">{{ __('Счёт') }}</span>
                                    <select wire:model="operationAccountId" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 text-base outline-none focus:border-tide">
                                        <option value="">{{ __('Выберите счёт') }}</option>
                                        @foreach ($accounts as $account)
                                            <option value="{{ $account->id }}">{{ $account->name }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                @error('operationAmount') <p class="text-base text-rose-700">{{ $message }}</p> @enderror
                                @error('operationDate') <p class="text-base text-rose-700">{{ $message }}</p> @enderror
                                @error('operationAccountId') <p class="text-base text-rose-700">{{ $message }}</p> @enderror
                                <button type="submit" class="w-full rounded-2xl bg-emerald-600 px-4 py-3 text-base font-medium text-white sm:w-auto">{{ __('Добавить') }}</button>
                                <button type="button" wire:click="cancelOperation" class="w-full rounded-2xl bg-rose-600 px-4 py-3 text-base font-medium text-white sm:w-auto">{{ __('Отмена') }}</button>
                            </form>
                        @else
                            <p class="mt-2 text-base text-stone-600">{{ __('Нет неоплаченного платежа.') }}</p>
                            <button type="button" wire:click="cancelOperation" class="mt-2 rounded-2xl bg-rose-600 px-4 py-3 text-base font-medium text-white">{{ __('Отмена') }}</button>
                        @endif
                    </div>
                @endif
                @if ($payMode === 'payoff' && $early)
                    <div class="rounded-2xl bg-stone-50 p-3" data-focus-fields>
                        <p class="text-base font-medium">{{ __('Закрыть кредит полностью') }}</p>
                        <p class="mt-2 text-base text-stone-600">{{ money($early['principal_cents']) }} + {{ money($early['interest_cents']) }}@if ($early['fee_cents'] > 0) + {{ money($early['fee_cents']) }}@endif = {{ money($early['total_cents']) }}</p>
                        <p class="mt-2 text-base text-stone-600">{{ __('Итоговую сумму подтверждает счёт банка.') }}</p>
                        <form wire:submit="confirmPayoff" class="mt-3 space-y-2">
                            <label class="block">
                                <span class="text-base text-stone-600">{{ __('Дата') }}</span>
                                <x-date-input wire:model.live="operationDate" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 text-base outline-none focus:border-tide" />
                            </label>
                            <label class="block">
                                <span class="text-base text-stone-600">{{ __('Счёт') }}</span>
                                <select wire:model="operationAccountId" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 text-base outline-none focus:border-tide">
                                    <option value="">{{ __('Выберите счёт') }}</option>
                                    @foreach ($accounts as $account)
                                        <option value="{{ $account->id }}">{{ $account->name }}</option>
                                    @endforeach
                                </select>
                            </label>
                            @error('operationAmount') <p class="text-base text-rose-700">{{ $message }}</p> @enderror
                            @error('operationDate') <p class="text-base text-rose-700">{{ $message }}</p> @enderror
                            @error('operationAccountId') <p class="text-base text-rose-700">{{ $message }}</p> @enderror
                            <button type="submit" class="w-full rounded-2xl bg-emerald-600 px-4 py-3 text-base font-medium text-white sm:w-auto">{{ __('Закрыть кредит полностью') }}</button>
                            <button type="button" wire:click="cancelOperation" class="w-full rounded-2xl bg-rose-600 px-4 py-3 text-base font-medium text-white sm:w-auto">{{ __('Отмена') }}</button>
                        </form>
                    </div>
                @endif
            </div>
        @endif
        @if ($dailyPosition)
            <div class="mt-4">
                <button type="button" wire:click="toggleBalance" class="w-full rounded-2xl bg-sky-800 px-4 py-3 text-base font-medium text-white sm:w-auto">{{ __('Подправить остаток') }}</button>
                @if ($editingBalance)
                    <form wire:submit="saveBalance" class="mt-4 space-y-2">
                        <p class="text-base text-stone-600">{{ __('Остаток из приложения кредитора.') }}</p>
                        <label class="block">
                            <span class="text-base text-stone-600">{{ __('Основная сумма и проценты') }}</span>
                            <input wire:model="balanceTotal" data-money inputmode="decimal" autocomplete="off" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide {{ $errors->has('balanceTotal') ? 'field-invalid' : '' }}">
                        </label>
                        @error('balanceTotal') <p class="text-base text-rose-700">{{ $message }}</p> @enderror
                        <button type="submit" class="w-full rounded-2xl bg-emerald-600 px-4 py-3 text-base font-medium text-white sm:w-auto">{{ __('Сохранить') }}</button>
                    </form>
                @endif
            </div>
        @endif
    </section>

    <section class="rounded-3xl bg-white p-4 shadow-sm ring-1 ring-stone-900/5 sm:p-5">
        <h2 class="text-lg font-medium">{{ $dailyPosition ? __('Прогноз') : __('По месяцам') }}</h2>
        @if ($forecastPreview)
            <p class="mt-2 text-base text-stone-600">{{ __('С учётом досрочного взноса') }}</p>
        @elseif ($dailyPosition)
            <p class="mt-2 text-base text-stone-600">{{ __('Доля процентов зависит от дня оплаты.') }}</p>
        @endif
        @include('livewire.budget.partials.debt-schedule')
        @if ($canChangePaymentDay)
            <div class="mt-4">
                <button type="button" wire:click="togglePaymentDay" data-focus-open aria-expanded="{{ $editingPaymentDay ? 'true' : 'false' }}" class="w-full rounded-2xl bg-sky-800 px-4 py-3 text-base font-medium text-white sm:w-auto">{{ __('Изменить дату платежа') }}</button>
                @if ($editingPaymentDay)
                    <form wire:submit="savePaymentDay" data-focus-fields class="mt-4 space-y-2">
                        <p class="text-base text-stone-600">{{ __('Неоплаченные платежи переносятся на этот день. Оплаченные не меняются.') }}</p>
                        <label class="block">
                            <span class="text-base text-stone-600">{{ __('День платежа') }}</span>
                            <input wire:model="paymentDay" inputmode="numeric" autocomplete="off" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide {{ $errors->has('paymentDay') ? 'field-invalid' : '' }}">
                        </label>
                        @error('paymentDay') <p class="text-base text-rose-700">{{ $message }}</p> @enderror
                        <div class="flex flex-col gap-2 sm:flex-row">
                            <x-save-button target="savePaymentDay" class="w-full rounded-2xl bg-emerald-600 px-4 py-3 text-base font-medium text-white sm:w-auto">{{ __('Сохранить') }}</x-save-button>
                            <button type="button" wire:click="cancelPaymentDay" class="w-full rounded-2xl bg-rose-600 px-4 py-3 text-base font-medium text-white sm:w-auto">{{ __('Отмена') }}</button>
                        </div>
                    </form>
                @endif
            </div>
        @endif
        @if ($canEditFees || $canChangeRate || $canChangeTerm)
            <div class="mt-4">
                <button type="button" wire:click="toggleConditions" data-focus-open aria-expanded="{{ $editingConditions ? 'true' : 'false' }}" class="w-full rounded-2xl bg-sky-800 px-4 py-3 text-base font-medium text-white sm:w-auto">{{ __('Изменить условия') }}</button>
                @if ($editingConditions)
                    <form wire:submit="saveConditions" data-focus-fields class="mt-4 grid grid-cols-1 gap-2 sm:grid-cols-2">
                        @if ($canEditFees)
                            <p class="text-base text-stone-600 sm:col-span-2">{{ $debt->usesDailyInterest()
                                ? __('С этой даты действуют новая ставка, плата и срок.')
                                : __('Платежи раньше этой даты не меняются. Новые условия начинаются в эту дату.') }}</p>
                            <label class="block sm:col-span-2">
                                <span class="text-base text-stone-600">{{ __('Дата смены условий') }}</span>
                                <x-date-input wire:model.live="conditionOn" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide {{ $errors->has('conditionOn') ? 'field-invalid' : '' }}" />
                            </label>
                            @error('conditionOn') <p class="text-base text-rose-700 sm:col-span-2">{{ $message }}</p> @enderror
                            <label class="block">
                                <span class="text-base text-stone-600">{{ __('Ежемесячная плата') }}</span>
                                <input wire:model="feeMonthly" data-money inputmode="decimal" autocomplete="off" placeholder="{{ __('необязательно') }}" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide {{ $errors->has('feeMonthly') ? 'field-invalid' : '' }}">
                            </label>
                            <label class="block">
                                <span class="text-base text-stone-600">{{ __('Плата за выдачу') }}</span>
                                <input wire:model="feeIssuance" data-money inputmode="decimal" autocomplete="off" placeholder="{{ __('необязательно') }}" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide {{ $errors->has('feeIssuance') ? 'field-invalid' : '' }}">
                            </label>
                        @endif
                        @if ($canChangeRate)
                            <p class="text-base text-stone-600 sm:col-span-2">{{ __('EURIBOR вписывается вручную.') }}</p>
                            <label class="block">
                                <span class="text-base text-stone-600">{{ (int) $debt->euribor_rate_bps > 0 ? __('Надбавка банка, % годовых') : __('Ставка, % годовых') }}</span>
                                <input wire:model.live="rateFixed" value="{{ $rateFixed }}" inputmode="decimal" autocomplete="off" placeholder="0" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide {{ $errors->has('rateFixed') ? 'field-invalid' : '' }}">
                            </label>
                            <label class="block">
                                <span class="text-base text-stone-600">{{ __('EURIBOR, % годовых') }}</span>
                                <input wire:model.live="rateEuribor" value="{{ $rateEuribor }}" inputmode="decimal" autocomplete="off" placeholder="{{ __('необязательно') }}" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide {{ $errors->has('rateEuribor') ? 'field-invalid' : '' }}">
                            </label>
                            @if ($hint = $this->rateHint())
                                <p class="text-base text-stone-600 sm:col-span-2">{{ $hint }}</p>
                            @endif
                        @endif
                        @if ($canChangeTerm)
                            <label class="block sm:col-span-2">
                                <span class="text-base text-stone-600">{{ __('Оставшийся срок, месяцев') }}</span>
                                <input wire:model.live="termMonths" inputmode="numeric" autocomplete="off" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide {{ $errors->has('termMonths') ? 'field-invalid' : '' }}">
                            </label>
                            @if ($hint = $this->termHint())
                                <p class="text-base text-stone-600 sm:col-span-2">{{ $hint }}</p>
                            @endif
                            @error('termMonths') <p class="text-base text-rose-700 sm:col-span-2">{{ $message }}</p> @enderror
                        @endif
                        @if ($errors->has('feeMonthly') || $errors->has('feeIssuance') || $errors->has('rateFixed') || $errors->has('rateEuribor') || $errors->has('termMonths'))
                            <p class="text-base text-rose-700 sm:col-span-2">{{ $errors->first('feeMonthly') ?: $errors->first('feeIssuance') ?: $errors->first('rateFixed') ?: $errors->first('rateEuribor') ?: $errors->first('termMonths') }}</p>
                        @endif
                        <x-save-button target="saveConditions" class="w-full rounded-2xl bg-emerald-600 px-4 py-3 text-base font-medium text-white sm:w-auto">{{ __('Сохранить') }}</x-save-button>
                        <button type="button" wire:click="cancelConditions" class="w-full rounded-2xl bg-rose-600 px-4 py-3 text-base font-medium text-white sm:w-auto">{{ __('Отмена') }}</button>
                    </form>
                @endif
            </div>
        @endif
    </section>
</div>
