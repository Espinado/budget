<?php

namespace App\Livewire\Budget;

use App\Enums\AccountRole;
use App\Enums\DebtDirection;
use App\Enums\DebtKind;
use App\Livewire\Budget\Concerns\RecordsDebt;
use App\Livewire\Concerns\NormalizesMoneyInput;
use App\Livewire\Concerns\PresentsDayFirstDates;
use App\Models\Debt;
use App\Models\Household;
use App\Services\Budget\DebtBook;
use App\Services\Budget\Solvency;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Livewire\Attributes\On;
use Livewire\Component;

class Debts extends Component
{
    use NormalizesMoneyInput;
    use PresentsDayFirstDates;
    use RecordsDebt;

    public string $calcProduct = 'loan';

    public string $calcAmount = '';

    public string $calcDown = '';

    public string $calcMonths = '12';

    public string $calcInterest = 'none';

    public string $calcFixed = '';

    public string $calcEuribor = '';

    public string $calcTenor = '3';

    public string $calcResidual = '';

    public string $calcMonthlyFee = '';

    public string $calcIssuanceFee = '';

    public bool $calcFeeInLoan = false;

    #[On('family-pulse')]
    public function refreshFromFamily(): void {}

    public function createDebtFromCalculator(): void
    {
        $quote = $this->calculatorQuote();

        if (! $quote['ready']) {
            return;
        }

        $this->showNew = true;
        $this->newKind = 'bank';
        $this->newDirection = 'borrow';
        $this->newMode = 'parts';
        $this->newOrigin = 'new';
        $this->newProduct = $this->calcProduct === 'leasing' ? 'leasing' : 'loan';
        $this->newAmount = Money::toInput((int) $quote['financed_cents']);
        $this->newMonths = $this->calcMonths;
        $this->newDate = '';
        $this->newEnd = '';
        $this->newInterest = in_array($this->calcInterest, ['none', 'fixed', 'mixed'], true) ? $this->calcInterest : 'none';
        $this->newFixed = $this->calcFixed;
        $this->newEuribor = $this->calcEuribor;
        $this->newTenor = in_array($this->calcTenor, ['3', '6', '12'], true) ? $this->calcTenor : '3';
        $this->newReset = '';
        $this->newResidual = $this->newProduct === 'leasing' ? $this->calcResidual : '';
        $this->newMonthlyFee = $this->calcMonthlyFee;
        $this->newIssuanceFee = $this->calcFeeInLoan ? '' : $this->calcIssuanceFee;
        $this->newCounterparty = '';
        $this->newContract = '';
        $this->newReference = '';
        $this->newAccountId = null;
        $this->resetErrorBag();
    }

    /**
     * @return list<string>
     */
    protected function dayFirstDateFields(): array
    {
        return ['newDate', 'newEnd', 'newReset'];
    }

    /**
     * @return array{ready: bool, note: string, rate_note: string, financed_cents: ?int, down_cents: int, payment_cents: ?int, burden_cents: ?int, last_payment_cents: ?int, total_cents: ?int, overpayment_cents: ?int, charge_rate_milli: ?int, payment_differs: bool, room_cents: ?int, fits: ?bool, rows: list<array{sequence: int, due_on: ?string, principal_before_cents: int, principal_cents: int, interest_cents: int, other_cents: int, fee_cents: int, total_cents: int}>}
     */
    public function calculatorQuote(): array
    {
        $blank = [
            'ready' => false,
            'note' => '',
            'rate_note' => '',
            'financed_cents' => null,
            'down_cents' => 0,
            'payment_cents' => null,
            'burden_cents' => null,
            'last_payment_cents' => null,
            'total_cents' => null,
            'overpayment_cents' => null,
            'charge_rate_milli' => null,
            'payment_differs' => false,
            'room_cents' => null,
            'fits' => null,
            'rows' => [],
        ];

        $price = Money::toCents($this->calcAmount);

        if ($price === null || $price <= 0) {
            return $blank;
        }

        $down = trim($this->calcDown) === '' ? 0 : Money::toCents($this->calcDown);

        if ($down === null || $down < 0) {
            $blank['note'] = __('Сумма в евро, до двух знаков после запятой.');

            return $blank;
        }

        if ($down >= $price) {
            $blank['note'] = __('Первоначальный взнос должен быть меньше цены.');

            return $blank;
        }

        $fixed = $this->calcInterest === 'none' ? 0 : Debt::milliFromInput($this->calcFixed);
        $euribor = $this->calcInterest === 'mixed' ? Debt::milliFromInput($this->calcEuribor) : 0;

        if ($this->calcInterest !== 'none' && $fixed === null) {
            $blank['note'] = __('Укажите ставку, например 2,38.');

            return $blank;
        }

        if ($this->calcInterest === 'mixed' && $euribor === null) {
            $blank['note'] = __('Укажите EURIBOR, например 2,477.');

            return $blank;
        }

        $months = (int) $this->calcMonths;

        if ($months < 1 || $months > 600 || ! preg_match('/^\d+$/', trim($this->calcMonths))) {
            $blank['note'] = __('Укажите срок от 1 до 600 месяцев.');

            return $blank;
        }

        $monthlyFee = $this->optionalCents($this->calcMonthlyFee, 'calcMonthlyFee', false);
        $issuanceFee = $this->optionalCents($this->calcIssuanceFee, 'calcIssuanceFee', false);
        $residual = $this->calcProduct === 'leasing'
            ? $this->optionalCents($this->calcResidual, 'calcResidual', false)
            : 0;

        if ($monthlyFee === null || $issuanceFee === null || $residual === null) {
            $blank['note'] = __('Сумма в евро, до двух знаков после запятой.');

            return $blank;
        }

        $received = $price - $down;
        $principal = $this->calcFeeInLoan ? $received + $issuanceFee : $received;
        $scheduleIssuanceFee = $this->calcFeeInLoan ? 0 : $issuanceFee;

        if ($residual >= $principal) {
            $blank['note'] = __('Выкуп должен быть меньше финансируемой суммы.');

            return $blank;
        }

        $annual = (int) $fixed + (int) $euribor;
        $from = CarbonImmutable::now('Europe/Riga')->startOfDay();
        $due = $from->addMonthNoOverflow();
        $quote = app(DebtBook::class)->quote(
            $principal,
            'parts',
            $months,
            $due,
            $annual,
            $from,
            $monthlyFee,
            $scheduleIssuanceFee,
            $residual,
            $received,
        );

        if ($quote === null) {
            return $blank;
        }

        $first = $quote['rows'][0];
        $burden = (int) $first['total_cents'] - (int) $first['other_cents'];
        $solvency = app(Solvency::class)->assess($this->household(), $burden);
        $rateNote = $this->calcInterest === 'mixed'
            ? __('Ставка').' '.Debt::formatMilli((int) $fixed).'% + EURIBOR '.Debt::formatMilli((int) $euribor).'% = '.Debt::formatMilli($annual).'% '.__('годовых.')
            : __('Ставка').' '.Debt::formatMilli($annual).'% '.__('годовых.');

        return [
            'ready' => true,
            'note' => $rateNote,
            'rate_note' => $rateNote,
            'financed_cents' => $principal,
            'down_cents' => $down,
            'payment_cents' => $quote['payment_cents'],
            'burden_cents' => $burden,
            'last_payment_cents' => $quote['last_payment_cents'],
            'total_cents' => $quote['total_cents'] + $down,
            'overpayment_cents' => $quote['overpayment_cents'],
            'charge_rate_milli' => $quote['charge_rate_milli'],
            'payment_differs' => $quote['last_payment_cents'] !== $quote['payment_cents'] || $burden !== $quote['payment_cents'],
            'room_cents' => $solvency['room_cents'],
            'fits' => $solvency['fits'],
            'rows' => $quote['rows'],
        ];
    }

    public function render()
    {
        $this->presentDayFirstDates();
        $debts = Debt::query()
            ->where('household_id', $this->household()->id)
            ->with('installments.planLine.transactions')
            ->orderBy('counterparty')
            ->orderBy('id')
            ->get();

        $debts->each(function (Debt $debt): void {
            app(DebtBook::class)->reconcileSchedulePayments($debt);
            $debt->refresh()->load('installments.planLine.transactions');
        });

        $personal = $debts->filter(fn (Debt $debt): bool => $debt->kind === DebtKind::Personal)->values();
        $bank = $debts->filter(fn (Debt $debt): bool => $debt->kind === DebtKind::Bank)->values();

        return view('livewire.budget.debts', [
            'personalOwed' => $personal->filter(fn (Debt $debt): bool => $debt->direction === DebtDirection::Borrow)->values(),
            'personalOwing' => $personal->filter(fn (Debt $debt): bool => $debt->direction === DebtDirection::Lend)->values(),
            'bankOwed' => $bank->filter(fn (Debt $debt): bool => $debt->direction === DebtDirection::Borrow)->values(),
            'bankOwing' => $bank->filter(fn (Debt $debt): bool => $debt->direction === DebtDirection::Lend)->values(),
            'operatingAccounts' => $this->household()->accounts()
                ->where('role', AccountRole::Operating)
                ->orderBy('sort')
                ->orderBy('id')
                ->get(),
            'preview' => $this->showNew ? $this->preview() : null,
            'calculator' => $this->calculatorQuote(),
            'solvency' => app(Solvency::class)->assess($this->household()),
        ])->title(__('Долги — Family Money'));
    }

    private function household(): Household
    {
        return auth()->user()->currentHousehold();
    }
}
