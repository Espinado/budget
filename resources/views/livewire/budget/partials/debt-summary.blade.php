@php
    $heading = $heading ?? null;
@endphp
<div class="space-y-2">
    @if ($heading)
        <h3 class="px-1 text-base font-semibold text-stone-800">{{ $heading }}</h3>
    @endif
    @if ($rows->isEmpty())
        <div class="rounded-2xl bg-stone-50 px-3 py-4 text-base text-stone-600">
            <p>{{ __('Пока пусто') }}</p>
            <button type="button" wire:click="openNew" class="mt-3 inline-flex rounded-2xl bg-sky-800 px-4 py-2.5 text-base font-medium text-white">{{ __('Добавить первый долг') }}</button>
        </div>
    @else
        <ul class="space-y-2">
            @foreach ($rows as $debt)
                @php
                    $next = $debt->installments->first(fn ($row) => ! $row->isPaid() && (int) $row->total_cents > 0);
                    $progress = $debt->scheduleProgress();
                    $width = $progress['total'] > 0 ? (int) round($progress['paid'] * 100 / $progress['total']) : 0;
                @endphp
                <li>
                    <a href="{{ route('debts.show', $debt) }}" class="block rounded-2xl bg-stone-50 px-3 py-4 hover:bg-stone-100">
                        <span class="block break-words text-lg font-medium">{{ $debt->counterparty }}</span>
                        <span class="mt-2 flex flex-wrap items-start gap-x-3 gap-y-2">
                            <span class="shrink-0">
                                <span class="block text-sm text-stone-500">{{ __('Ближайший платёж') }}</span>
                                <span class="mt-0.5 block whitespace-nowrap text-base tabular-nums text-stone-700">
                                    @if ($next)
                                        {{ $next->due_on ? ru_pay_date($next->due_on) : __('дата не указана') }} · {{ money($next->outstandingCents()) }}
                                    @else
                                        {{ __('выплачен') }}
                                    @endif
                                </span>
                            </span>
                            <span class="ml-auto w-min text-right sm:w-auto">
                                <span class="block whitespace-nowrap text-lg font-semibold tabular-nums">{{ money($debt->shownBalanceCents()) }}</span>
                                <span class="mt-0.5 block max-w-full text-sm font-normal leading-snug text-stone-500">{{ $debt->balanceCaption() }}</span>
                            </span>
                        </span>
                        @if ($progress['total'] > 0)
                            <span class="mt-2 block text-sm text-stone-500">{{ __('Оплачено') }} {{ $progress['paid'] }} {{ __('из') }} {{ $progress['total'] }}</span>
                            <span class="mt-1 block h-1.5 overflow-hidden rounded-full bg-stone-200" aria-hidden="true">
                                <span class="block h-full rounded-full bg-sky-800" style="width: {{ $width }}%"></span>
                            </span>
                        @endif
                    </a>
                </li>
            @endforeach
        </ul>
    @endif
</div>
