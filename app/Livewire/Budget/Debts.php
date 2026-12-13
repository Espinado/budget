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

    public string $calcOrigin = 'new';

    public string $calcProduct = 'loan';

    public string $calcAmount = '';

    public string $calcMonths = '12';

    public string $calcDate = '';

    public string $calcEnd = '';

    public string $calcInterest = 'none';

    public string $calcFixed = '';

    public string $calcEuribor = '';

    public string $calcTenor = '3';

    public string $calcReset = '';

    public string $calcResidual = '';

    public string $calcMonthlyFee = '';

    public string $calcIssuanceFee = '';

    #[On('family-pulse')]
    public function refreshFromFamily(): void {}

    public function createDebtFromCalculator(): void
    {
        if (! $this->calculatorQuote()['ready']) {
            return;
        }

        $this->showNew = true;
        $this->newKind = 'bank';
        $this->newDirection = 'borrow';
        $this->newMode = 'parts';
        $this->newOrigin = $this->calcOrigin === 'running' ? 'running' : 'new';
        $this->newProduct = $this->calcProduct === 'leasing' ? 'leasing' : 'loan';
        $this->newAmount = $this->calcAmount;
        $this->newMonths = $this->calcMonths;
        $this->newDate = $this->calcDate;
        $this->newEnd = $this->calcEnd;
        $this->newInterest = in_array($this->calcInterest, ['none', 'fixed', 'mixed'], true) ? $this->calcInterest : 'none';
        $this->newFixed = $this->calcFixed;
        $this->newEuribor = $this->calcEuribor;
        $this->newTenor = in_array($this->calcTenor, ['3', '6', '12'], true) ? $this->calcTenor : '3';
        $this->newReset = $this->calcReset;
        $this->newResidual = $this->newProduct === 'leasing' ? $this->calcResidual : '';
        $this->newMonthlyFee = $this->calcMonthlyFee;
        $this->newIssuanceFee = $this->calcIssuanceFee;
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
        return ['newDate', 'newEnd', 'newReset', 'calcDate', 'calcEnd', 'calcReset'];
    }

    /**
     * @return array{ready: bool, note: string, rate_note: string, payment_cents: ?int, last_payment_cents: ?int, total_cents: ?int, overpayment_cents: ?int, payment_differs: bool, rows: list<array{sequence: int, due_on: ?string, principal_before_cents: int, principal_cents: int, interest_cents: int, other_cents: int, fee_cents: int, total_cents: int}>}
     */
    public function calculatorQuote(): array
    {
        $blank = [
            'ready' => false,
            'note' => '',
            'rate_note' => '',
            'payment_cents' => null,
            'last_payment_cents' => null,
            'total_cents' => null,
            'overpayment_cents' => null,
            'payment_differs' => false,
            'rows' => [],
        ];

        $principal = Money::toCents($this->calcAmount);

        if ($principal === null || $principal <= 0) {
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

        $due = $this->parseDate($this->calcDate);

        if (trim($this->calcDate) !== '' && $due === null) {
            $blank['note'] = __('Дата выглядит неверно.');

            return $blank;
        }

        if ($due !== null && $due->lt($this->currentStart())) {
            $blank['note'] = __('Дата в прошлом месяце недоступна.');

            return $blank;
        }

        $running = $this->calcOrigin === 'running';
        $months = $running ? $this->paymentCount($due, $this->parseDate($this->calcEnd)) : (int) $this->calcMonths;

        if ($running && $months === null) {
            $blank['note'] = __('Укажите дату следующего платежа и дату окончания из банка.');

            return $blank;
        }

        if (! $running && ($months < 1 || $months > 600 || ! preg_match('/^\d+$/', trim($this->calcMonths)))) {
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

        if ($residual >= $principal) {
            $blank['note'] = __('Выкуп должен быть меньше суммы долга.');

            return $blank;
        }

        $annual = (int) $fixed + (int) $euribor;
        $quote = app(DebtBook::class)->quote(
            $principal,
            'parts',
            $months,
            $due,
            $annual,
            CarbonImmutable::now('Europe/Riga')->startOfDay(),
            $monthlyFee,
            $issuanceFee,
            $residual,
        );

        if ($quote === null) {
            return $blank;
        }

        $rateNote = $this->calcInterest === 'mixed'
            ? __('Ставка').' '.Debt::formatMilli((int) $fixed).'% + EURIBOR '.Debt::formatMilli((int) $euribor).'% = '.Debt::formatMilli($annual).'% '.__('годовых.')
            : __('Ставка').' '.Debt::formatMilli($annual).'% '.__('годовых.');

        return [
            'ready' => true,
            'note' => $rateNote,
            'rate_note' => $rateNote,
            'payment_cents' => $quote['payment_cents'],
            'last_payment_cents' => $quote['last_payment_cents'],
            'total_cents' => $quote['total_cents'],
            'overpayment_cents' => $quote['overpayment_cents'],
            'payment_differs' => $quote['last_payment_cents'] !== $quote['payment_cents'],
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
