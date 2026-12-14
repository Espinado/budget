<div class="space-y-6">
    <div>
        <x-back-link :href="route('debts')">{{ __('← К долгам') }}</x-back-link>
        <h1 class="mt-2 text-2xl font-semibold tracking-tight sm:text-3xl">{{ $debt->counterparty }}</h1>
        <p class="mt-2 text-base text-stone-600">{{ $debt->kind->value === 'bank' ? $debt->kind->label() : $debt->direction->label() }}@if ($debt->contract_number) · {{ $debt->contract_number }}@endif · {{ $debt->rateLabel() }}@if ($debt->rate_effective_on) · {{ __('с') }} {{ ru_pay_date($debt->rate_effective_on) }}@endif</p>
        @if (session('status'))
            <p class="mt-3 rounded-2xl bg-emerald-50 px-4 py-3 text-base text-emerald-800">{{ session('status') }}</p>
        @endif
        @if ($earlyNotice && ! session('status'))
            <p class="mt-3 rounded-2xl bg-tide-soft px-4 py-3 text-base text-tide">
                <span class="inline-flex items-center gap-1">
                    {{ $earlyNotice }}
                    <details class="forecast-tip">
                        <summary aria-label="{{ __('Пояснение: пересчёт после оплаты') }}">i</summary>
                        <div class="forecast-bubble" role="tooltip">
                            <dl>{{ $earlyNotice }} {{ __('Режим меняется на карточке долга в форме «Досрочно». Если оплату внесли из плана, действует этот режим или «Уменьшить платёж», пока другой не выбран.') }}</dl>
                        </div>
                    </details>
                </span>
            </p>
        @endif
    </div>

    <section class="rounded-3xl bg-white p-4 shadow-sm ring-1 ring-stone-900/5 sm:p-5">
        @php
            $parts = $debt->kind->value === 'bank' ? $debt->remainingPaymentParts() : null;
            $balanceTip = $debt->kind->value === 'bank'
                ? $debt->balanceCaption().'. '.__('Это сумма, которую нужно заплатить, если продолжать платить по графику. Основная сумма в оставшихся платежах, проценты и плата складываются в эту сумму. Закрыть кредит сегодня — отдельный расчёт.')
                : __('Остаток личного долга — основная сумма, которую ещё нужно вернуть.');
            $interestTip = ($parts['accrued_today'] ?? false)
                ? __('Это проценты, которые уже начислены на сегодня. Их ещё не сняли платежом.')
                : __('Это проценты внутри платежей, которые ещё предстоят, если платить в срок. Это не проценты, которые уже начислены на сегодня.');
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
            $balanceTip = $debt->balanceCaption().'. '.$sumLine.'. '.__('Эти суммы вместе дают остаток. Закрыть кредит сегодня — отдельный расчёт.');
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
                    <dt class="min-w-0 text-stone-600" title="{{ __('Столько основной суммы уходит в оставшиеся платежи. Сейчас основная сумма может быть чуть больше, если последний платёж не закрывает долг целиком.') }}">
                        <span class="inline-flex items-center gap-1">
                            {{ __('Основная сумма в платежах') }}
                            <details class="forecast-tip">
                                <summary aria-label="{{ __('Пояснение: основная сумма в оставшихся платежах') }}">i</summary>
                                <div class="forecast-bubble" role="tooltip">
                                    <dl>{{ __('Столько основной суммы уходит в оставшиеся платежи. Сейчас основная сумма может быть чуть больше, если последний платёж не закрывает долг целиком.') }}</dl>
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
                <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                    <button type="button" wire:click="startPay" @disabled(! $payReady || ! $payOpen) class="rounded-2xl bg-emerald-600 px-4 py-3 text-base font-medium text-white disabled:bg-stone-300">{{ __('Оплатить') }}</button>
                    <button type="button" wire:click="openParts" @disabled(! $payReady) class="rounded-2xl bg-sky-800 px-4 py-3 text-base font-medium text-white disabled:bg-stone-300">{{ __('Частями') }}</button>
                    <button type="button" wire:click="openEarly" class="rounded-2xl bg-sky-800 px-4 py-3 text-base font-medium text-white">{{ __('Досрочно') }}</button>
                </div>
                <p class="text-base text-stone-600">{{ __('«Оплатить» списывает весь ближайший платёж после выбора счёта. «Частями» записывает меньшую сумму: строка ждёт, пока сумма дойдёт до платежа. «Досрочно» записывает сумму сегодня. Сумма закрытия закрывает кредит целиком. Если сумма больше платежа, но меньше закрытия, можно уменьшить платёж или сократить срок. По умолчанию уменьшается платёж, срок остаётся.') }}</p>
                @if ($payPast)
                    <p class="text-base text-stone-600">{{ __('Ближайший платёж стоит в более раннем месяце. Оплата сегодня записывается в текущем месяце и закрывает эту строку.') }}</p>
                @elseif ($payAhead)
                    <p class="text-base text-stone-600">{{ __('Ближайший платёж стоит в следующем месяце. Оплата сегодня записывается в текущем месяце и закрывает эту строку.') }}</p>
                @elseif (! $payOpen)
                    <p class="text-base text-stone-600">{{ __('По этой строке уже есть оплата. Дальше сумму можно дописать частями или досрочно.') }}</p>
                @endif
                @error('pay') <p class="text-base text-rose-700">{{ $message }}</p> @enderror
                @if ($paying && $payLine)
                    @php
                        $checkingAccounts = $accounts->filter(fn ($account) => $account->role === \App\Enums\AccountRole::Operating)->values();
                        $chosenAccount = $checkingAccounts->first(fn ($account) => (int) $account->id === (int) ($payAccountId ?? 0));
                        $payAsk = 'Оплатить «'.$payLine->title.'» полностью, '.money((int) $payLine->amount_cents).($chosenAccount ? ' со счёта '.$chosenAccount->name : '').'?';
                    @endphp
                    <div class="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-end">
                        <label class="block min-w-0 flex-1">
                            <span class="text-base text-stone-600">{{ __('Счёт') }}</span>
                            <select wire:model.live="payAccountId" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 text-base outline-none focus:border-tide">
                                <option value="">{{ __('Выберите счёт') }}</option>
                                @foreach ($checkingAccounts as $account)
                                    <option value="{{ $account->id }}">{{ $account->name }}</option>
                                @endforeach
                            </select>
                        </label>
                        <button type="button" wire:click="payLine" @if ($chosenAccount) wire:confirm="{{ $payAsk }}" @endif class="rounded-2xl bg-emerald-600 px-4 py-3 text-base font-medium text-white">{{ __('Оплатить') }}</button>
                        <button type="button" wire:click="cancelPay" class="rounded-2xl bg-rose-600 px-4 py-3 text-base font-medium text-white">{{ __('Отмена') }}</button>
                    </div>
                @endif
                @if ($payMode === 'parts' && $payLine)
                    <p class="text-base text-stone-600">{{ __('Запишите часть ближайшего платежа. Строка закроется, когда сумма дойдёт до платежа.') }}</p>
                    @include('livewire.budget.partials.operation-entry', ['line' => $payLine])
                @endif
                @if ($payMode === 'early' && $early)
                    <div class="rounded-2xl bg-stone-50 p-3">
                        <p class="text-base font-medium">{{ __('Чтобы закрыть кредит сегодня') }}</p>
                        <p class="mt-1 text-base text-stone-600">{{ __('Расчёт на') }} {{ ru_pay_date($early['as_of']) }}</p>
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
                            <p class="mt-2 text-base text-stone-600">{{ __('Последний платёж записан датой') }} {{ ru_pay_date($early['from']) }}, {{ __('это позже сегодняшнего дня. Проценты до этой даты уже входят в тот платёж, поэтому дополнительных дней нет.') }}</p>
                        @elseif ($early['daily'])
                            <p class="mt-2 text-base text-stone-600">{{ __('Проценты начислены по дням с') }} {{ ru_pay_date($early['from']) }} {{ __('по сегодня,') }} {{ $early['days'] }} {{ __('дн.') }}, {{ __('ставка') }} {{ $early['rate_label'] }}. {{ __('Доля процентов и основной суммы на экране графика берётся из прогноза ежедневных процентов.') }}</p>
                        @else
                            <p class="mt-2 text-base text-stone-600">{{ __('Проценты с') }} {{ ru_pay_date($early['from']) }} {{ __('по сегодня:') }} {{ $early['days'] }} {{ __('дн.') }}, {{ __('ставка') }} {{ $early['rate_label'] }}, {{ __('база') }} {{ $early['day_basis'] }} {{ __('дней. График хранит проценты за месяц, база дней договора не записана, поэтому дни считаются по уже принятой в приложении формуле 360. Ориентировочно, точную сумму подтверждает банк.') }}</p>
                        @endif
                        <p class="mt-2 text-base text-stone-600">{{ __('Остаток наверху страницы — сумма оставшихся платежей, а не эта сумма закрытия. Основная сумма показана отдельно. У кредита с графиком плата входит в платёж и добавляется к закрытию только если дата этой строки уже наступила. Итого закрытия не больше суммы оставшихся платежей, если эта сумма не меньше основной.') }}</p>
                        @if ($early['capped'])
                            <p class="mt-2 text-base text-stone-600">{{ __('Сумма строк была больше оставшихся платежей, поэтому итого ограничено этой суммой.') }}</p>
                        @endif
                        <label class="mt-3 block">
                            <span class="text-base text-stone-600">{{ __('Сумма досрочной оплаты, €') }}</span>
                            <input wire:model.live="operationAmount" data-money inputmode="decimal" autocomplete="off" class="mt-1 w-full rounded-2xl border border-stone-200 bg-white px-3 py-3 outline-none focus:border-tide">
                        </label>
                        @if ($earlyPreview)
                            <p class="mt-2 text-base text-stone-600">{{ __('После платежа остаток основной суммы станет') }} {{ money($earlyPreview['principal_cents']) }}@if ($earlyPreview['waits']). {{ __('Строка подождёт, пока сумма дойдёт до платежа.') }}@elseif ($earlyPreview['closes']). {{ __('Кредит закроется.') }}@elseif (! $earlyPreview['applies']), {{ __('срок сократится на') }} {{ $earlyPreview['months_shorter'] }} {{ __('мес.') }}@endif</p>
                            @if ($earlyPreview['applies'] && ! $earlyPreview['closes'])
                                <div class="mt-3 grid grid-cols-2 gap-2">
                                    <button type="button" wire:click="$set('earlyEffect', 'payment')" class="rounded-2xl px-3 py-3 text-base font-medium {{ $earlyEffect === 'payment' ? 'bg-sky-800 text-white' : 'bg-white text-stone-700 ring-1 ring-stone-200' }}">{{ __('Уменьшить платёж') }}</button>
                                    <button type="button" wire:click="$set('earlyEffect', 'term')" class="rounded-2xl px-3 py-3 text-base font-medium {{ $earlyEffect === 'term' ? 'bg-sky-800 text-white' : 'bg-white text-stone-700 ring-1 ring-stone-200' }}">{{ __('Сократить срок') }}</button>
                                </div>
                                <p class="mt-2 text-base text-stone-600">{{ $earlyEffect === 'term' ? __('Платёж остаётся, срок короче.') : __('Срок тот же, платёж меньше.') }}</p>
                                <dl class="mt-2 grid grid-cols-[minmax(0,1fr)_auto] gap-x-3 gap-y-1 text-base">
                                    <dt class="text-stone-600">
                                        <span class="inline-flex items-center gap-1">
                                            {{ __('Новый платёж') }}
                                            <details class="forecast-tip">
                                                <summary aria-label="{{ __('Пояснение: новый платёж') }}">i</summary>
                                                <div class="forecast-bubble" role="tooltip">
                                                    <dl>{{ __('После этой оплаты остаток основной суммы') }} {{ money($earlyPreview['principal_cents']) }}, {{ __('останется') }} {{ $earlyPreview['months'] }} {{ __('платежей') }}. {{ $earlyEffect === 'term' ? __('Ближайшие платежи остаются') : __('Платёж пересчитан на этот срок:') }} {{ money($earlyPreview['payment_cents']) }}.</dl>
                                                </div>
                                            </details>
                                        </span>
                                    </dt>
                                    <dd class="text-right tabular-nums">{{ money($earlyPreview['payment_cents']) }}</dd>
                                    <dt class="text-stone-600">{{ __('Останется платежей') }}</dt>
                                    <dd class="text-right tabular-nums">{{ $earlyPreview['months'] }}</dd>
                                    @if ($earlyPreview['last_on'])
                                        <dt class="text-stone-600">{{ __('Последний платёж') }}</dt>
                                        <dd class="text-right tabular-nums">{{ ru_pay_date($earlyPreview['last_on']) }}</dd>
                                    @endif
                                    <dt class="text-stone-600">
                                        <span class="inline-flex items-center gap-1">
                                            {{ __('Проценты, если платить в срок') }}
                                            <details class="forecast-tip">
                                                <summary aria-label="{{ __('Пояснение: экономия процентов') }}">i</summary>
                                                <div class="forecast-bubble" role="tooltip">
                                                    <dl>{{ __('При этом выборе проценты') }} {{ money($earlyPreview['interest_cents']) }}. {{ __('При другом выборе') }} {{ money($earlyPreview['other_interest_cents']) }}. {{ __('Разница') }} {{ money($earlyPreview['interest_saved_cents']) }}.</dl>
                                                </div>
                                            </details>
                                        </span>
                                    </dt>
                                    <dd class="text-right tabular-nums">{{ money($earlyPreview['interest_cents']) }}</dd>
                                    <dt class="text-stone-600">{{ __('Экономия против другого выбора') }}</dt>
                                    <dd class="text-right tabular-nums">{{ money($earlyPreview['interest_saved_cents']) }}</dd>
                                    <dt class="text-stone-600">
                                        <span class="inline-flex items-center gap-1">
                                            {{ __('Остаток, если платить в срок') }}
                                            <details class="forecast-tip">
                                                <summary aria-label="{{ __('Пояснение: остаток после оплаты') }}">i</summary>
                                                <div class="forecast-bubble" role="tooltip">
                                                    <dl>{{ __('Сумма оставшихся платежей после этой оплаты:') }} {{ money($earlyPreview['balance_cents']) }}.</dl>
                                                </div>
                                            </details>
                                        </span>
                                    </dt>
                                    <dd class="text-right tabular-nums">{{ money($earlyPreview['balance_cents']) }}</dd>
                                </dl>
                            @endif
                        @endif
                        @if ($payLine)
                            <p class="mt-2 text-base text-stone-600">{{ __('Сумма закрытия закрывает кредит целиком. Если сумма больше платежа, можно уменьшить платёж или сократить срок.') }}</p>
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
            </div>
        @endif
        @if ($dailyPosition)
            <div class="mt-4">
                <button type="button" wire:click="toggleBalance" class="w-full rounded-2xl bg-sky-800 px-4 py-3 text-base font-medium text-white sm:w-auto">{{ __('Подправить остаток') }}</button>
                @if ($editingBalance)
                    <form wire:submit="saveBalance" class="mt-4 space-y-2">
                        <p class="text-base text-stone-600">{{ __('Остаток из приложения кредитора. Проценты обнуляются и снова капают со следующего дня.') }}</p>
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
        @if ($dailyPosition)
            <p class="mt-2 text-base text-stone-600">{{ __('Прогноз. Точная доля процентов и основной суммы зависит от дня оплаты.') }}</p>
        @endif
        @include('livewire.budget.partials.debt-schedule')
        @if ($canEditFees || $canChangeRate || $canChangeTerm)
            <div class="mt-4">
                <button type="button" wire:click="toggleConditions" data-focus-open aria-expanded="{{ $editingConditions ? 'true' : 'false' }}" class="w-full rounded-2xl bg-sky-800 px-4 py-3 text-base font-medium text-white sm:w-auto">{{ __('Изменить условия') }}</button>
                @if ($editingConditions)
                    <form wire:submit="saveConditions" data-focus-fields class="mt-4 grid grid-cols-1 gap-2 sm:grid-cols-2">
                        @if ($canEditFees)
                            <p class="text-base text-stone-600 sm:col-span-2">{{ $debt->usesDailyInterest()
                                ? __('Дни раньше указанной даты остаются по старой ставке. С этой даты проценты капают по новой ставке. Новая плата тоже начинается в эту дату. Одна ставка сумму платежа в плане не меняет. Новый срок пересчитывает плановый платёж, чтобы долг закрылся к новой дате. Пустое поле значит, что платы нет. Плата за выдачу относится только к первому платежу.')
                                : __('Платежи с датой раньше указанной остаются как есть. Новая ставка, новая плата и новый срок начинаются в указанную дату, а не в день платежа. Если дата внутри периода, проценты этого платежа считаются по дням: до даты по старой ставке, с этой даты по новой. Платёж этого периода получает новую плату. Срок — сколько платежей остаётся с этой даты. Новый платёж считается от остатка основной суммы на этот срок и на ставку этой даты. Пустое поле значит, что платы нет. Плата за выдачу относится только к первому платежу.') }}</p>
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
                            <p class="text-base text-stone-600 sm:col-span-2">{{ $debt->usesDailyInterest()
                                ? __('EURIBOR вписывается вручную. Новая ставка начинается в указанную дату.')
                                : __('EURIBOR вписывается вручную. Новая ставка начинается в указанную дату. Сумма платежа может стать больше или меньше.') }}</p>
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
                        <button type="submit" class="w-full rounded-2xl bg-emerald-600 px-4 py-3 text-base font-medium text-white sm:w-auto">{{ __('Сохранить') }}</button>
                        <button type="button" wire:click="cancelConditions" class="w-full rounded-2xl bg-rose-600 px-4 py-3 text-base font-medium text-white sm:w-auto">{{ __('Отмена') }}</button>
                    </form>
                @endif
            </div>
        @endif
    </section>
</div>
