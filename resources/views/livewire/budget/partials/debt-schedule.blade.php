@php
    $scheduleRows = [];
    $schedulePreview = $schedulePreview ?? null;

    if ($schedulePreview !== null) {
        foreach ($schedulePreview as $index => $row) {
            $scheduleRows[] = [
                'upcoming' => $index === 0 || ! empty($row['upcoming']),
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
    } elseif ($dailyPosition) {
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
                <div class="grid grid-cols-[minmax(0,1fr)_auto] items-baseline gap-x-3">
                    <span class="min-w-0 text-base font-medium text-ink">
                        {{ $row['due_on'] ? ru_pay_date($row['due_on']) : __('дата не указана') }}
                    </span>
                    <span class="text-right text-base font-semibold tabular-nums whitespace-nowrap text-ink">
                        {{ money($row['payment_cents']) }}
                    </span>
                </div>
                <dl class="fm-debt-schedule-card-rows mt-2 grid grid-cols-[minmax(0,1fr)_auto] gap-x-3 gap-y-1 text-base text-stone-600">
                    <dt class="min-w-0">{{ __('Основная сумма') }}</dt>
                    <dd class="text-right tabular-nums whitespace-nowrap">{{ money($row['principal_cents']) }}</dd>
                    <dt class="min-w-0">{{ __('Проценты') }}</dt>
                    <dd class="text-right tabular-nums whitespace-nowrap">{{ money($row['interest_cents']) }}</dd>
                    @if ($row['fee_cents'] > 0)
                        <dt class="min-w-0">{{ __('Плата') }}</dt>
                        <dd class="text-right tabular-nums whitespace-nowrap">{{ money($row['fee_cents']) }}</dd>
                    @endif
                </dl>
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
