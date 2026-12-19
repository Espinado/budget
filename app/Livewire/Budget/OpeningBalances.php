<?php

namespace App\Livewire\Budget;

use App\Livewire\Concerns\NormalizesMoneyInput;
use App\Models\Account;
use App\Models\Household;
use App\Services\Budget\PeriodCalendar;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Livewire\Component;

class OpeningBalances extends Component
{
    use NormalizesMoneyInput;

    /** @var array<int, string> */
    public array $accountAmounts = [];

    public int $anchorDay = 1;

    public function mount(): void
    {
        if (! session('show_opening_balances')) {
            $this->redirect(route('dashboard'));

            return;
        }

        $household = auth()->user()->currentHousehold();
        $this->anchorDay = max(1, min(31, (int) $household->anchor_day));

        foreach ($household->accounts()->orderBy('sort')->get() as $account) {
            $this->accountAmounts[$account->id] = '';
        }
    }

    public function save(): void
    {
        if (! session('show_opening_balances')) {
            $this->redirect(route('dashboard'));

            return;
        }

        $this->persistAnchorDay();

        $household = auth()->user()->currentHousehold();
        $updates = [];

        foreach ($this->accountAmounts as $id => $raw) {
            $account = Account::query()->where('household_id', $household->id)->find($id);

            if ($account === null) {
                continue;
            }

            $raw = trim((string) $raw);
            $cents = $raw === '' ? 0 : Money::toCents($raw);

            if ($cents === null || $cents < 0) {
                $this->addError('accountAmounts.'.$id, __('Укажите сумму в евро, ноль или больше.'));

                return;
            }

            $updates[] = [$account, $cents];
        }

        foreach ($updates as [$account, $cents]) {
            $account->update(['balance_cents' => $cents]);
        }

        session()->forget('show_opening_balances');
        session()->flash('status', __('Начальные остатки записаны.'));

        $this->redirect(route('dashboard'));
    }

    public function skip(): void
    {
        if (! session('show_opening_balances')) {
            $this->redirect(route('dashboard'));

            return;
        }

        $this->persistAnchorDay();

        session()->forget('show_opening_balances');

        $this->redirect(route('dashboard'));
    }

    public function render(PeriodCalendar $calendar)
    {
        $household = auth()->user()->currentHousehold();
        $anchor = max(1, min(31, (int) $this->anchorDay));
        [$start, $end] = $calendar->boundsFor(
            CarbonImmutable::now($household->timezone),
            $anchor,
        );

        return view('livewire.budget.opening-balances', [
            'accounts' => $household->accounts()->orderBy('sort')->get(),
            'firstPeriodStart' => $start,
            'firstPeriodEnd' => $end,
        ])->title(__('Начальные остатки — Family Money'));
    }

    private function persistAnchorDay(): void
    {
        $this->validate([
            'anchorDay' => ['required', 'integer', 'between:1,31'],
        ], [
            'anchorDay.between' => __('День от 1 до 31.'),
        ]);

        /** @var Household $household */
        $household = auth()->user()->currentHousehold();
        $household->update(['anchor_day' => (int) $this->anchorDay]);
    }
}
