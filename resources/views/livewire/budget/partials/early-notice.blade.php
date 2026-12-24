@php
    $earlyDebt = $line->installment?->debt;
    $earlyNotice = $earlyDebt ? app(\App\Support\EarlyPayoff::class)->notice($earlyDebt) : null;
    $earlyMine = false;

    if ($earlyNotice !== null) {
        $lastId = (int) (collect($earlyDebt->prepay_log ?? [])->last()['transaction_id'] ?? 0);
        $earlyMine = $lastId > 0 && $deals->contains(fn ($deal) => (int) $deal->id === $lastId);
    }

    $scheduleNotice = app(\App\Support\EarlyPayoff::class)->isScheduleNotice($earlyNotice);
@endphp
@if ($earlyMine)
    <p class="mt-1 {{ $scheduleNotice ? '' : 'text-base text-stone-600' }}">
        <span class="inline-flex items-center gap-1">
            @unless ($scheduleNotice)
                {{ $earlyNotice }}
            @endunless
            <details class="forecast-tip">
                <summary aria-label="{{ __('Пояснение: пересчёт после оплаты') }}">i</summary>
                <div class="forecast-bubble" role="tooltip">
                    <dl>{{ $earlyNotice }} {{ __('Эта оплата из плана. Действует режим долга: «Сократить срок», пока на карточке долга не выбран другой. Режим меняется в форме «Досрочно».') }}</dl>
                </div>
            </details>
        </span>
    </p>
@endif
