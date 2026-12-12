@php
    $scheduleRows = [];

    if ($dailyPosition) {
        foreach ($forecast as $index => $row) {
            $scheduleRows[] = [
                'upcoming' => $index === 0,
                'due_on' => $row['due_on'] ?? null,
                'principal_before_cents' => (int) $row['principal_before_cents'],
                'principal_cents' => (int) $row['principal_cents'],
                'interest_cents' => (int) $row['interest_cents'],
                'fee_cents' => (int) $row['fee_cents'] + (int) ($row['other_cents'] ?? 0),
                'payment_cents' => (int) $row['total_cents'],
                'paid_cents' => 0,
                'total_cents' => (int) $row['total_cents'],
            ];
        }
    } else {
        foreach ($debt->installments as $installment) {
            if ($installment->isPaid() || (int) $installment->total_cents <= 0) {
                continue;
            }

            $scheduleRows[] = [
                'upcoming' => $next && $installment->id === $next->id,
                'due_on' => $installment->due_on?->toDateString(),
                'principal_before_cents' => (int) $installment->principal_before_cents,
                'principal_cents' => (int) $installment->principal_cents,
                'interest_cents' => (int) $installment->interest_cents,
                'fee_cents' => (int) $installment->fee_cents + (int) $installment->other_cents,
                'payment_cents' => $installment->outstandingCents(),
                'paid_cents' => $installment->paidCents(),
                'total_cents' => (int) $installment->total_cents,
            ];
        }
    }
@endphp

<div class="fm-debt-schedule mt-3">
    <ul class="fm-debt-schedule-cards space-y-2 md:hidden" style="max-height: 18rem; overflow: auto; overscroll-behavior: contain">
        @forelse ($scheduleRows as $row)
            <li class="rounded-2xl border border-stone-200 px-3 py-3 {{ $row['upcoming'] ? 'bg-sky-50 ring-1 ring-sky-100' : 'bg-white' }}">
                <div class="flex items-start justify-between gap-3">
                    <span class="min-w-0 text-base font-medium text-ink">
                        {{ $row['due_on'] ? ru_pay_date($row['due_on']) : __('дата не указана') }}
                    </span>
                    <span class="shrink-0 text-right text-base font-semibold tabular-nums text-ink">
                        {{ money($row['payment_cents']) }}
                    </span>
                </div>
                <p class="mt-1 text-base text-stone-600">
                    {{ __('Основная сумма') }}
                    <span class="tabular-nums">{{ money($row['principal_cents']) }}</span>
                    · {{ __('Проценты') }}
                    <span class="tabular-nums">{{ money($row['interest_cents']) }}</span>
                    @if ($row['fee_cents'] > 0)
                        · {{ __('Плата') }}
                        <span class="tabular-nums">{{ money($row['fee_cents']) }}</span>
                    @endif
                </p>
                @if ($row['paid_cents'] > 0)
                    <p class="mt-1 text-sm text-stone-500">
                        {{ __('Оплачено') }} {{ money($row['paid_cents']) }} {{ __('из') }} {{ money($row['total_cents']) }}
                    </p>
                @endif
            </li>
        @empty
            <li class="rounded-2xl border border-stone-200 px-3 py-3 text-base text-stone-500">{{ __('выплачен') }}</li>
        @endforelse
    </ul>

    <div class="fm-debt-schedule-table mt-0 hidden md:block" style="overflow: auto; max-height: 18rem">
        <table class="w-full border-collapse text-base" style="min-width: 36rem">
            <thead>
                <tr class="border-b border-stone-200 text-left text-stone-600" style="position: sticky; top: 0; background: #fff; z-index: 1">
                    <th class="px-2 py-2 font-medium">{{ __('Дата') }}</th>
                    <th class="px-2 py-2 text-right font-medium">{{ __('Остаток') }}</th>
                    <th class="px-2 py-2 text-right font-medium">{{ __('Основная сумма') }}</th>
                    <th class="px-2 py-2 text-right font-medium">{{ __('Проценты') }}</th>
                    <th class="px-2 py-2 text-right font-medium">{{ __('Плата') }}</th>
                    <th class="px-2 py-2 text-right font-medium">{{ __('Платёж') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($scheduleRows as $row)
                    <tr class="border-b border-stone-200 {{ $row['upcoming'] ? 'bg-sky-50' : '' }}">
                        <td class="px-2 py-2 whitespace-nowrap">{{ $row['due_on'] ? ru_pay_date($row['due_on']) : __('дата не указана') }}</td>
                        <td class="px-2 py-2 text-right tabular-nums whitespace-nowrap">{{ money($row['principal_before_cents']) }}</td>
                        <td class="px-2 py-2 text-right tabular-nums whitespace-nowrap">{{ money($row['principal_cents']) }}</td>
                        <td class="px-2 py-2 text-right tabular-nums whitespace-nowrap">{{ money($row['interest_cents']) }}</td>
                        <td class="px-2 py-2 text-right tabular-nums whitespace-nowrap">{{ money($row['fee_cents']) }}</td>
                        <td class="px-2 py-2 text-right font-medium tabular-nums whitespace-nowrap">
                            {{ money($row['payment_cents']) }}
                            @if ($row['paid_cents'] > 0)
                                <span class="block text-sm font-normal text-stone-500">{{ __('Оплачено') }} {{ money($row['paid_cents']) }} {{ __('из') }} {{ money($row['total_cents']) }}</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-2 py-3 text-base text-stone-500">{{ __('выплачен') }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
