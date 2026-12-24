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
@if ($earlyMine && ! $scheduleNotice)
    <p class="mt-1 text-base text-stone-600">{{ $earlyNotice }}</p>
@endif
