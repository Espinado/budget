<?php

namespace App\Livewire\Budget;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Livewire\Concerns\NormalizesMoneyInput;
use App\Livewire\Concerns\PresentsDayFirstDates;
use App\Models\Account;
use App\Models\Debt;
use App\Models\DebtInstallment;
use App\Models\Household;
use App\Models\PlanLine;
use App\Models\Transaction;
use App\Rules\AppDay;
use App\Services\Budget\DebtBook;
use App\Services\Budget\FamilyActivity;
use App\Services\Budget\PeriodGenerator;
use App\Services\Budget\Solvency;
use App\Support\AppDate;
use App\Support\DailyInterest;
use App\Support\EarlyPayoff;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

class DebtShow extends Component
{
    use NormalizesMoneyInput;
    use PresentsDayFirstDates;
    use WithFileUploads;

    public int $debtId;

    public bool $paying = false;

    public ?int $payAccountId = null;

    public string $payMode = '';

    public string $operationAmount = '';

    public string $operationDate = '';

    public string $operationNote = '';

    public ?int $operationAccountId = null;

    public $operationReceipt = null;

    public string $paymentNonce = '';

    public string $earlyEffect = 'term';

    private bool $refreshEarlyAmount = false;

    public string $rateFixed = '';

    public string $rateEuribor = '';

    public string $conditionOn = '';

    public string $feeMonthly = '';

    public string $feeIssuance = '';

    public string $termMonths = '';

    public bool $editingConditions = false;

    public bool $editingBalance = false;

    public string $balanceTotal = '';

    public bool $editingPaymentDay = false;

    public string $paymentDay = '';

    public function mount(Debt $debt): void
    {
        abort_unless((int) $debt->household_id === (int) $this->household()->id, 404);
        $this->debtId = $debt->id;
        $this->fillRates($debt);
        $this->fillFees($debt);
    }

    public function togglePaymentDay(): void
    {
        $debt = $this->debt();

        if (! $this->canChangePaymentDay($debt)) {
            return;
        }

        if ($this->editingPaymentDay) {
            $this->closePaymentDay();

            return;
        }

        $this->fillPaymentDay($debt);
        $this->resetErrorBag('paymentDay');
        $this->editingPaymentDay = true;
    }

    public function cancelPaymentDay(): void
    {
        $this->closePaymentDay();
    }

    public function savePaymentDay(DebtBook $book): void
    {
        $debt = $this->debt();

        if (! $this->canChangePaymentDay($debt)) {
            return;
        }

        if (! preg_match('/^\d+$/', trim($this->paymentDay))) {
            throw ValidationException::withMessages([
                'paymentDay' => __('Укажите день от 1 до 31.'),
            ]);
        }

        $day = (int) $this->paymentDay;

        if ($day < 1 || $day > 31) {
            throw ValidationException::withMessages([
                'paymentDay' => __('Укажите день от 1 до 31.'),
            ]);
        }

        $result = $book->changePaymentDay($debt, $day);
        $debt->refresh()->load('installments');

        if ($result === 'paid') {
            session()->flash('status', __('Этот долг уже выплачен.'));
        } elseif ($result === 'same') {
            session()->flash('status', __('День платежа сохранён.'));
        } else {
            $next = $debt->installments->first(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0);
            FamilyActivity::tell($debt->household, auth()->user()->name.__(': день платежа ').$debt->counterparty.__(' теперь ').$day);
            session()->flash(
                'status',
                $next?->due_on === null
                    ? __('День платежа сохранён. Неоплаченные платежи перенесены.')
                    : __('День платежа сохранён. Ближайший платёж ').ru_pay_date($next->due_on).'.',
            );
        }

        $this->closePaymentDay();
    }

    public function toggleConditions(): void
    {
        if ($this->editingConditions) {
            $this->closeConditions();

            return;
        }

        $debt = $this->debt();
        $this->fillRates($debt);
        $this->fillFees($debt);
        $this->fillTerm($debt);
        $this->fillConditionDate($debt);
        $this->resetErrorBag();
        $this->editingConditions = true;
    }

    public function cancelConditions(): void
    {
        $this->closeConditions();
    }

    public function saveConditions(DebtBook $book): void
    {
        $debt = $this->debt();
        $effectiveOn = $this->conditionDate();
        $fees = $this->feeChange($debt);
        $rates = $this->rateChange($debt);
        $term = $this->termChange($debt, $effectiveOn);

        $status = [];

        if ($this->canEditFees($debt)) {
            $feeResult = $book->changeFees($debt, $fees['monthly'], $fees['issuance'], $effectiveOn);
            $debt->refresh();

            if ($feeResult !== 'same') {
                if ($fees['changed']) {
                    FamilyActivity::tell($debt->household, auth()->user()->name.__(': платы ').$debt->counterparty.__(' обновлены с ').ru_pay_date($effectiveOn));
                }

                $status[] = $feeResult === 'held' || $feeResult === 'last'
                    ? __('Платы сохранены. Платежи раньше этой даты не меняются.')
                    : __('Платы сохранены. Новая плата начинается в эту дату.');
            }
        }

        if ($term['changed']) {
            $result = $book->changeTerm($debt->fresh(), $term['months'], $effectiveOn, $rates['fixed'] + $rates['euribor'], $rates['fixed'], $rates['euribor']);
            $debt->refresh();

            if (in_array($result, ['held', 'paid'], true)) {
                $rateResult = $book->changeRate($debt->fresh(), $rates['fixed'] + $rates['euribor'], $rates['fixed'], $rates['euribor'], $effectiveOn);
                $debt->refresh();
                $rateStatus = $this->rateStatus($debt, $rateResult, $effectiveOn);

                if ($rateStatus !== null && $rateResult !== 'same') {
                    $status[] = $rateStatus;
                }
            } else {
                $termStatus = $this->termStatus($debt, $result, $effectiveOn, $term['months']);

                if ($termStatus !== null && $result !== 'same') {
                    $status[] = $termStatus;
                }
            }
        } else {
            $result = $book->changeRate($debt->fresh(), $rates['fixed'] + $rates['euribor'], $rates['fixed'], $rates['euribor'], $effectiveOn);
            $debt->refresh();
            $rateStatus = $this->rateStatus($debt, $result, $effectiveOn);

            if ($rateStatus !== null && $result !== 'same') {
                $status[] = $rateStatus;
            }
        }

        if ($status !== []) {
            session()->flash('status', implode(' ', $status));
        }

        $this->closeConditions();
    }

    public function toggleBalance(): void
    {
        $debt = $this->debt();

        if (! $debt->usesDailyInterest()) {
            return;
        }

        if ($this->editingBalance) {
            $this->editingBalance = false;
            $this->balanceTotal = '';
            $this->resetErrorBag('balanceTotal');

            return;
        }

        $this->balanceTotal = Money::toInput(app(DailyInterest::class)->position($debt)['total']);
        $this->resetErrorBag('balanceTotal');
        $this->editingBalance = true;
    }

    public function saveBalance(DebtBook $book): void
    {
        $debt = $this->debt();

        if (! $debt->usesDailyInterest()) {
            return;
        }

        $cents = Money::toCents($this->balanceTotal);

        if ($cents === null || $cents < 0) {
            throw ValidationException::withMessages([
                'balanceTotal' => __('Сумма в евро, до двух знаков после запятой.'),
            ]);
        }

        $today = CarbonImmutable::now($debt->household->timezone ?: 'Europe/Riga')->startOfDay();
        $book->adjustDailyTotal($debt, $cents, $today);
        $debt->refresh();
        FamilyActivity::tell($debt->household, auth()->user()->name.__(': остаток ').$debt->counterparty.__(' теперь ').money($cents));
        session()->flash('status', __('Остаток обновлён: ').money($cents).'.');
        $this->editingBalance = false;
        $this->balanceTotal = '';
    }

    public function saveRate(DebtBook $book): void
    {
        $debt = $this->debt();
        $rates = $this->rateChange($debt);

        if (! $rates['changed']) {
            $this->fillRates($debt);

            return;
        }

        $effectiveOn = $this->conditionDate();
        $result = $book->changeRate($debt, $rates['fixed'] + $rates['euribor'], $rates['fixed'], $rates['euribor'], $effectiveOn);
        $debt->refresh();
        $this->fillRates($debt);
        $status = $this->rateStatus($debt, $result, $effectiveOn);

        if ($status !== null) {
            session()->flash('status', $status);
        }
    }

    public function saveFees(DebtBook $book): void
    {
        $debt = $this->debt();
        $fees = $this->feeChange($debt);

        if (! $fees['changed']) {
            $this->fillFees($debt);

            return;
        }

        $feeResult = $book->changeFees($debt, $fees['monthly'], $fees['issuance'], $this->conditionDate());
        $debt->refresh();
        $this->fillFees($debt);
        FamilyActivity::tell($debt->household, auth()->user()->name.__(': платы ').$debt->counterparty.__(' обновлены'));
        session()->flash('status', $feeResult === 'held' || $feeResult === 'last'
            ? __('Платы сохранены. Платежи раньше этой даты не меняются.')
            : __('Платы сохранены. Новая плата начинается в эту дату.'));
    }

    public function startPay(): void
    {
        $this->payableLine();
        $this->resetPaymentForms();
        $this->paying = false;
        $this->payMode = 'choose';
        $this->payAccountId = null;
        $this->paymentNonce = (string) Str::uuid();
    }

    public function chooseInstallment(): void
    {
        $line = $this->payableLine();
        $this->resetPaymentForms();
        $this->paying = true;
        $this->payMode = 'installment';
        $this->payAccountId = $line->account_id;
        $this->operationAccountId = $line->account_id;
        $this->operationDate = $this->today()->toDateString();
        $this->paymentNonce = (string) Str::uuid();
        $this->operationAmount = Money::toInput($this->outstandingCents());
        $this->earlyEffect = app(EarlyPayoff::class)->effectFor($this->debt());
    }

    public function chooseVoluntary(): void
    {
        $this->openEarly();
        $this->operationAmount = '';
    }

    public function choosePayoff(): void
    {
        $debt = $this->debt()->load(['installments.planLine.transactions', 'household']);
        $quote = app(EarlyPayoff::class)->quote($debt);
        $this->resetPaymentForms();
        $this->paying = false;
        $this->payMode = 'payoff';
        $this->paymentNonce = (string) Str::uuid();
        $this->operationDate = $this->today()->toDateString();
        $this->operationAmount = Money::toInput($quote['total_cents']);
        $this->earlyEffect = app(EarlyPayoff::class)->effectFor($debt);

        $next = $debt->installments->first(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0);
        $this->operationAccountId = $next?->planLine?->account_id;
        $this->payAccountId = $this->operationAccountId;
    }

    public function cancelPay(): void
    {
        $this->paying = false;
        $this->payMode = '';
        $this->payAccountId = null;
        $this->reset('operationAmount', 'operationDate', 'operationAccountId', 'operationNote', 'operationReceipt', 'paymentNonce');
        $this->resetErrorBag();
    }

    public function confirmPay(PeriodGenerator $periods): void
    {
        $this->operationAmount = Money::normalize($this->operationAmount);
        $outstanding = $this->outstandingCents();
        $cents = Money::toCents($this->operationAmount);

        if ($cents === null || $cents <= 0) {
            throw ValidationException::withMessages([
                'operationAmount' => __('Сумма должна быть больше нуля.'),
            ]);
        }

        $date = $this->operationDate !== ''
            ? $this->typedDay($this->operationDate, 'operationDate')
            : $this->today();
        $quote = app(EarlyPayoff::class)->quote(
            $this->debt()->load(['installments.planLine.transactions', 'household']),
            $date,
        );

        if ($cents > $quote['total_cents']) {
            throw ValidationException::withMessages([
                'operationAmount' => __('Сумма больше, чем нужно, чтобы закрыть кредит. Закрытие стоит ').money($quote['total_cents']).'.',
            ]);
        }

        $line = $this->payableLine();
        $effect = $this->earlyEffect;
        app(EarlyPayoff::class)->rememberEffect($this->debt(), $effect);

        if ($cents === $outstanding && ! $line->transactions()->exists() && $outstanding === (int) $line->amount_cents) {
            $this->payLine($periods);

            return;
        }

        $this->payMode = 'parts';
        $this->operationAccountId = $this->payAccountId;
        $this->addOperation($periods);

        if ($this->payMode === '') {
            $this->paying = false;
            $this->payAccountId = null;
        }

        if ($cents > $outstanding) {
            $payment = Transaction::query()
                ->where('plan_line_id', $line->id)
                ->orderByDesc('id')
                ->first();

            if ($payment !== null) {
                app(DebtBook::class)->applyEarlyRemainder(
                    $this->debt()->fresh(['installments.planLine.transactions', 'household']),
                    $payment,
                    $effect,
                );
            }
        }
    }

    public function confirmPayoff(PeriodGenerator $periods): void
    {
        $this->payMode = 'payoff';
        $date = $this->typedDay($this->operationDate !== '' ? $this->operationDate : $this->today()->format('d.m.Y'), 'operationDate');
        $quote = app(EarlyPayoff::class)->quote(
            $this->debt()->load(['installments.planLine.transactions', 'household']),
            $date,
        );
        $this->operationAmount = Money::toInput($quote['total_cents']);
        $this->operationAccountId = $this->operationAccountId ?: $this->payAccountId;
        $this->addOperation($periods);
    }

    public function payLine(PeriodGenerator $periods): void
    {
        $this->resetErrorBag();
        $line = $this->payableLine()->load(['category.parent', 'period']);

        if ($line->category->type !== CashflowType::Expense || ! Solvency::payableCreditLine($line)) {
            throw ValidationException::withMessages([
                'pay' => __('Оплатить целиком можно строку кредитной категории.'),
            ]);
        }

        if ($line->transactions()->exists()) {
            $this->paying = false;
            $this->payAccountId = null;

            return;
        }

        $cents = (int) $line->amount_cents;

        if ($cents <= 0) {
            throw ValidationException::withMessages([
                'pay' => __('У строки нет суммы.'),
            ]);
        }

        $date = $this->operationDate !== ''
            ? $this->typedDay($this->operationDate, 'pay')
            : $this->today();
        $this->refuseFactOutsideCurrent($date, 'pay', $periods);

        if (! $this->paying) {
            $this->chooseInstallment();

            return;
        }

        $account = Account::query()
            ->where('household_id', $this->household()->id)
            ->find($this->payAccountId);

        if (! $account instanceof Account || $account->role !== AccountRole::Operating) {
            throw ValidationException::withMessages([
                'pay' => __('Выберите расчётный счёт'),
            ]);
        }

        try {
            DB::transaction(function () use ($periods, $line, $cents, $date, $account): void {
                PlanLine::query()->whereKey($line->id)->lockForUpdate()->firstOrFail();

                if ($line->transactions()->exists()) {
                    return;
                }

                $periods->record(
                    $this->household(),
                    $line->category,
                    CashflowType::Expense,
                    $cents,
                    $date,
                    null,
                    $line,
                    auth()->id(),
                    $account,
                );
            });
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'pay' => $exception->getMessage(),
            ]);
        }

        $this->paying = false;
        $this->payAccountId = null;
        session()->flash('status', __('Оплачено полностью: ').money($cents).'.');
    }

    public function openParts(): void
    {
        $this->openAmount('parts');
    }

    public function openEarly(): void
    {
        $debt = $this->debt()->load(['installments.planLine.transactions', 'household']);
        $quote = app(EarlyPayoff::class)->quote($debt);
        $this->paying = false;
        $this->payAccountId = null;
        $this->payMode = 'early';
        $this->paymentNonce = (string) Str::uuid();
        $this->operationDate = $this->today()->toDateString();
        $this->operationAmount = Money::toInput($quote['total_cents']);
        $this->earlyEffect = app(EarlyPayoff::class)->effectFor($debt);
        $this->reset('operationNote', 'operationReceipt');
        $this->resetErrorBag();

        $next = $debt->installments->first(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0);
        $this->operationAccountId = $next?->planLine?->account_id;
    }

    public function cancelOperation(): void
    {
        $this->payMode = '';
        $this->reset('operationAmount', 'operationNote', 'operationReceipt', 'operationDate', 'operationAccountId');
        $this->resetErrorBag();
    }

    public function addOperation(PeriodGenerator $periods): void
    {
        $this->operationAmount = Money::normalize($this->operationAmount);

        $this->validate([
            'operationAmount' => ['required', 'regex:/^\d+([.,]\d{1,2})?$/'],
            'operationDate' => ['required', new AppDay],
            'operationNote' => ['nullable', 'string', 'max:200'],
            'operationAccountId' => ['required', 'integer', 'min:1'],
            'operationReceipt' => ['nullable', 'image', 'max:8192'],
        ], [
            'operationAmount.required' => __('Укажите сумму этой операции.'),
            'operationAmount.regex' => __('Сумма в евро, до двух знаков после запятой.'),
            'operationDate.required' => __('Укажите дату.'),
            'operationAccountId.required' => __('Выберите счёт.'),
            'operationAccountId.min' => __('Выберите счёт.'),
            'operationReceipt.image' => __('Чек должен быть фотографией.'),
            'operationReceipt.max' => __('Фото чека больше 8 МБ.'),
        ]);

        $cents = Money::toCents($this->operationAmount);

        if ($cents === null || $cents <= 0) {
            throw ValidationException::withMessages([
                'operationAmount' => __('Сумма должна быть больше нуля.'),
            ]);
        }

        $date = $this->typedDay($this->operationDate, 'operationDate');
        $this->refuseFactOutsideCurrent($date, 'operationDate', $periods);

        if (in_array($this->payMode, ['early', 'voluntary', 'payoff', 'installment', 'parts'], true)) {
            app(EarlyPayoff::class)->rememberEffect($this->debt(), $this->earlyEffect);
        }
        $line = $this->payableLine()->load('category');
        $account = $this->requireAccount($this->operationAccountId);
        $quote = app(EarlyPayoff::class)->quote($this->debt()->load(['installments.planLine.transactions', 'household']), $date);

        if ($cents > $quote['total_cents']) {
            throw ValidationException::withMessages([
                'operationAmount' => __('Сумма больше, чем нужно, чтобы закрыть кредит. Закрытие стоит ').money($quote['total_cents']).'.',
            ]);
        }

        if (Solvency::payableCreditLine($line) && $account->role !== AccountRole::Operating) {
            throw ValidationException::withMessages([
                'operationAccountId' => __('Выберите расчётный счёт.'),
            ]);
        }

        $nonce = $this->paymentNonce;
        $early = in_array($this->payMode, ['early', 'voluntary', 'payoff'], true);
        $effect = $this->earlyEffect;
        $transaction = null;
        $debtId = (int) $this->debt()->id;

        try {
            DB::transaction(function () use ($periods, $line, $cents, $date, $account, $nonce, $early, $debtId, &$transaction): void {
                if ($early) {
                    Debt::query()->whereKey($debtId)->lockForUpdate()->firstOrFail();
                } else {
                    PlanLine::query()->whereKey($line->id)->lockForUpdate()->firstOrFail();
                }

                if ($nonce === '' || ! Cache::add('debt-pay:'.$nonce, true, 120)) {
                    return;
                }

                $transaction = $periods->record(
                    $this->household(),
                    $line->category,
                    $line->category->type,
                    $cents,
                    $date,
                    $this->operationNote !== '' ? $this->operationNote : null,
                    $early ? null : $line,
                    auth()->id(),
                    $account,
                );
            });
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'operationAmount' => $exception->getMessage(),
            ]);
        }

        if ($transaction === null) {
            $this->payMode = '';
            $this->paymentNonce = '';

            return;
        }

        $this->storeReceipt($transaction, $this->operationReceipt);

        if ($early) {
            $book = app(DebtBook::class);
            $book->settleEarlyPayment(
                $this->debt()->fresh(['installments.planLine.transactions', 'household']),
                $transaction,
            );
            $book->applyEarlyRemainder(
                $this->debt()->fresh(['installments.planLine.transactions', 'household']),
                $transaction,
                $effect,
            );
        }

        $this->payMode = '';
        $this->paymentNonce = '';
        $this->reset('operationAmount', 'operationNote', 'operationReceipt');
        $notice = app(EarlyPayoff::class)->notice($this->debt()->fresh(['installments.planLine.transactions', 'household']));
        session()->flash('status', $notice !== null && ! app(EarlyPayoff::class)->isScheduleNotice($notice)
            ? $notice
            : (__('Записано: ').money($cents).'.'));
    }

    #[On('family-pulse')]
    public function refreshFromFamily(): void {}

    public function render()
    {
        $this->presentDayFirstDates();
        $debt = $this->debt()->load('installments.planLine.transactions');
        app(DebtBook::class)->reconcileSchedulePayments($debt);
        $debt->refresh()->load(['installments.planLine.transactions', 'installments.paidTransaction', 'household']);
        $next = $debt->installments->first(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0);
        $daily = $debt->usesDailyInterest() ? app(DailyInterest::class) : null;

        $line = $next?->planLine;
        $progress = $debt->scheduleProgress();
        $earlyAsOf = AppDate::parse($this->operationDate) ?? $this->today();
        $early = in_array($this->payMode, ['early', 'voluntary', 'payoff', 'installment'], true)
            ? app(EarlyPayoff::class)->quote($debt, $earlyAsOf)
            : null;
        $earlyPreview = null;
        $earlyChoice = null;
        $forecast = $daily?->forecast($debt) ?? [];
        $forecastPreview = false;
        $schedulePreview = null;

        if ($early !== null) {
            $typed = Money::toCents(Money::normalize($this->operationAmount));
            $earlyPreview = $typed === null || $typed <= 0 ? null : app(EarlyPayoff::class)->preview(
                $debt,
                $typed,
                $earlyAsOf,
                $this->earlyEffect,
                $this->payMode === 'installment',
            );
        }

        if ($earlyPreview !== null) {
            $forecastPreview = true;
            $forecast = $earlyPreview['forecast'] ?? [];
            $schedulePreview = $debt->usesDailyInterest() ? null : $forecast;

            if (! $earlyPreview['closes']) {
                $earlyChoice = app(EarlyPayoff::class)->choiceLine($debt, $earlyPreview, $earlyAsOf);
            }
        }

        return view('livewire.budget.debt-show', [
            'debt' => $debt,
            'next' => $next,
            'progress' => $progress,
            'canChangeRate' => $this->canChangeRate($debt),
            'canEditFees' => $this->canEditFees($debt),
            'canChangeTerm' => $this->canChangeTerm($debt),
            'canChangePaymentDay' => $this->canChangePaymentDay($debt),
            'currentTerm' => $this->editingConditions ? $bookTerm = app(DebtBook::class)->remainingTerm($debt, $this->parsedConditionDate()) : 0,
            'dailyPosition' => $daily?->position($debt),
            'forecast' => $forecast,
            'forecastPreview' => $forecastPreview,
            'schedulePreview' => $schedulePreview,
            'payLine' => $line,
            'payReady' => $line !== null,
            'payAhead' => $line !== null && $this->lineIsFuture($line),
            'payPast' => $line !== null && $this->lineIsPast($line),
            'payOpen' => $line !== null && ! $line->transactions()->exists(),
            'payOutstanding' => $next?->outstandingCents() ?? 0,
            'payNeedsDate' => $this->payFormNeedsDate($line, $next),
            'accounts' => $this->household()->accounts()->orderBy('sort')->orderBy('id')->get(),
            'operationTransactions' => $line?->transactions ?? collect(),
            'kind' => 'expense',
            'early' => $early,
            'earlyPreview' => $earlyPreview,
            'earlyChoice' => $earlyChoice,
            'earlyNotice' => app(EarlyPayoff::class)->notice($debt),
        ])->title($debt->counterparty.' — Family Money');
    }

    /**
     * @return list<string>
     */
    protected function dayFirstDateFields(): array
    {
        return ['operationDate', 'conditionOn'];
    }

    public function updatingOperationDate(): void
    {
        if ($this->payMode !== 'early') {
            return;
        }

        $asOf = AppDate::parse($this->operationDate) ?? $this->today();
        $quote = app(EarlyPayoff::class)->quote($this->debt()->load(['installments.planLine.transactions', 'household']), $asOf);
        $typed = Money::toCents(Money::normalize($this->operationAmount));
        $this->refreshEarlyAmount = $typed === $quote['total_cents'];
    }

    public function updatedOperationDate(): void
    {
        if (! $this->refreshEarlyAmount) {
            return;
        }

        $this->refreshEarlyAmount = false;
        $asOf = AppDate::parse($this->operationDate) ?? $this->today();
        $quote = app(EarlyPayoff::class)->quote($this->debt()->load(['installments.planLine.transactions', 'household']), $asOf);
        $this->operationAmount = Money::toInput($quote['total_cents']);
    }

    public function updatedEarlyEffect(string $effect): void
    {
        $this->earlyEffect = $effect === EarlyPayoff::EFFECT_TERM ? EarlyPayoff::EFFECT_TERM : EarlyPayoff::EFFECT_PAYMENT;
        app(EarlyPayoff::class)->rememberEffect($this->debt(), $this->earlyEffect);
    }

    public function updatedConditionOn(): void
    {
        if (! $this->editingConditions) {
            return;
        }

        $this->fillTerm($this->debt());
    }

    public function rateHint(): ?string
    {
        if (trim($this->rateFixed) === '') {
            return null;
        }

        $debt = $this->debt();

        if ($debt->usesDailyInterest()) {
            $fixed = Debt::milliFromInput($this->rateFixed);
            $euribor = trim($this->rateEuribor) === '' ? 0 : Debt::milliFromInput($this->rateEuribor);

            if ($fixed === null || $euribor === null || ($fixed === (int) $debt->fixed_rate_bps && $euribor === (int) $debt->euribor_rate_bps)) {
                return null;
            }

            $from = $this->parsedConditionDate();

            return $from === null
                ? __('Дальше проценты капают по этой ставке. Сумма платежа в плане не меняется.')
                : __('с').' '.ru_pay_date($from).' '.__('проценты капают по этой ставке. Сумма платежа в плане не меняется.');
        }

        $fixed = Debt::milliFromInput($this->rateFixed);
        $euribor = trim($this->rateEuribor) === '' ? 0 : Debt::milliFromInput($this->rateEuribor);

        if ($fixed === null || $euribor === null) {
            return null;
        }

        if ($fixed + $euribor === (int) $debt->annual_rate_bps) {
            return null;
        }

        if ($this->termDiffers($debt)) {
            return null;
        }

        $first = app(DebtBook::class)->pricedTail($debt, $fixed + $euribor, $this->parsedConditionDate())[0] ?? null;

        if ($first === null) {
            return null;
        }

        $payment = money($first['total_cents']);

        $ending = __(' Дата окончания остаётся.');

        return $first['due_on']
            ? __('Платёж ').ru_pay_date($first['due_on']).' '.__('станет').' '.$payment.'.'.$ending
            : __('Ближайший платёж станет ').$payment.'.'.$ending;
    }

    public function termHint(): ?string
    {
        $debt = $this->debt()->load('installments.planLine.transactions');

        if (! $this->canChangeTerm($debt)) {
            return null;
        }

        $from = $this->parsedConditionDate();
        $current = app(DebtBook::class)->remainingTerm($debt, $from);
        $months = $this->typedTerm();
        $fixed = Debt::milliFromInput($this->rateFixed);
        $euribor = trim($this->rateEuribor) === '' ? 0 : Debt::milliFromInput($this->rateEuribor);
        $rate = $fixed === null || $euribor === null
            ? (int) $debt->annual_rate_bps
            : $fixed + $euribor;
        $fee = Money::toCents(trim($this->feeMonthly) === '' ? '0' : $this->feeMonthly);
        $preview = $months === null
            ? null
            : app(DebtBook::class)->previewTerm($debt, $months, $from, $rate, $fee);

        $lead = __('Сейчас осталось ').$current.' '.$this->paymentWord($current).' '.__('с этой даты.');

        if ($months === null || $months === $current) {
            $open = $debt->installments
                ->filter(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0 && ($from === null || $row->due_on === null || $row->due_on->toDateString() >= $from->toDateString()))
                ->sortBy('sequence')
                ->values();
            $next = $open->first();
            $last = $open->last();

            if ($next === null || $last?->due_on === null) {
                return $lead;
            }

            return $lead.' '.__('Платёж').' '.money((int) $next->total_cents).'. '.__('Последний платёж').' '.ru_pay_date($last->due_on).'.';
        }

        if ($preview === null || $preview['last_on'] === null || $preview['payment_cents'] <= 0) {
            return $lead;
        }

        return $lead.' '.__('Новый платёж').' '.money($preview['payment_cents']).'. '.__('Последний платёж').' '.ru_pay_date($preview['last_on']).'.';
    }

    private function closeConditions(): void
    {
        $debt = $this->debt();
        $this->fillRates($debt);
        $this->fillFees($debt);
        $this->termMonths = '';
        $this->conditionOn = '';
        $this->resetErrorBag();
        $this->editingConditions = false;
    }

    /**
     * @return array{changed: bool, monthly: int, issuance: int}
     */
    private function feeChange(Debt $debt): array
    {
        if (! $this->canEditFees($debt)) {
            return [
                'changed' => false,
                'monthly' => (int) $debt->monthly_fee_cents,
                'issuance' => (int) $debt->issuance_fee_cents,
            ];
        }

        $monthly = $this->optionalCents($this->feeMonthly, 'feeMonthly');
        $issuance = $this->optionalCents($this->feeIssuance, 'feeIssuance');

        return [
            'changed' => $monthly !== (int) $debt->monthly_fee_cents || $issuance !== (int) $debt->issuance_fee_cents,
            'monthly' => $monthly,
            'issuance' => $issuance,
        ];
    }

    /**
     * @return array{changed: bool, fixed: int, euribor: int}
     */
    private function rateChange(Debt $debt): array
    {
        if (! $this->canChangeRate($debt)) {
            return [
                'changed' => false,
                'fixed' => (int) $debt->fixed_rate_bps,
                'euribor' => (int) $debt->euribor_rate_bps,
            ];
        }

        $fixed = Debt::milliFromInput($this->rateFixed);
        $euribor = trim($this->rateEuribor) === '' ? 0 : Debt::milliFromInput($this->rateEuribor);

        if ($fixed === null) {
            throw ValidationException::withMessages([
                'rateFixed' => __('Укажите ставку, например 6,50.'),
            ]);
        }

        if ($euribor === null) {
            throw ValidationException::withMessages([
                'rateEuribor' => __('EURIBOR выглядит неверно.'),
            ]);
        }

        return [
            'changed' => $fixed !== (int) $debt->fixed_rate_bps || $euribor !== (int) $debt->euribor_rate_bps,
            'fixed' => $fixed,
            'euribor' => $euribor,
        ];
    }

    private function rateStatus(Debt $debt, string $result, ?CarbonImmutable $effectiveOn = null): ?string
    {
        if ($result === 'paid') {
            return __('Этот долг уже выплачен.');
        }

        if ($result === 'same') {
            return __('Ставка сохранена.');
        }

        $from = $effectiveOn === null ? '' : ' '.__('с').' '.ru_pay_date($effectiveOn);

        if ($result === 'rebuilt') {
            return __('График пересчитан с ближайшего платежа. Дата окончания та же.');
        }

        if ($result === 'daily') {
            FamilyActivity::tell($debt->household, auth()->user()->name.__(': ставка ').$debt->counterparty.__(' теперь ').$debt->rateLabel().$from);

            return $effectiveOn === null
                ? __('Ставка сохранена. Дальше проценты капают по новой ставке.')
                : __('Ставка сохранена. Проценты капают по новой ставке с ').ru_pay_date($effectiveOn).'.';
        }

        if ($result === 'held') {
            FamilyActivity::tell($debt->household, auth()->user()->name.__(': ставка ').$debt->counterparty.__(' теперь ').$debt->rateLabel().$from);

            return __('Ставка сохранена. Платежи раньше этой даты не меняются.');
        }

        FamilyActivity::tell($debt->household, auth()->user()->name.__(': ставка ').$debt->counterparty.__(' теперь ').$debt->rateLabel().$from);

        if ($result === 'last') {
            return __('Ставка сохранена. Это последний платёж, его сумма не меняется.');
        }

        if ($effectiveOn === null) {
            return __('Ставка сохранена. Ближайший платёж пересчитан по новой ставке, дата окончания та же.');
        }

        return __('Ставка сохранена. Проценты по новой ставке с ').ru_pay_date($effectiveOn).__('. Платёж этого периода считает дни до даты по старой ставке. Дата окончания та же.');
    }

    private function conditionDate(): CarbonImmutable
    {
        if (trim($this->conditionOn) === '') {
            $this->fillConditionDate($this->debt());
        }

        $date = $this->parsedConditionDate();

        if ($date === null) {
            throw ValidationException::withMessages([
                'conditionOn' => __('Укажите дату смены условий.'),
            ]);
        }

        return $date;
    }

    private function parsedConditionDate(): ?CarbonImmutable
    {
        return AppDate::parse($this->conditionOn);
    }

    private function canEditFees(Debt $debt): bool
    {
        $debt->loadMissing('installments.planLine.transactions');

        return $debt->installments->contains(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0);
    }

    /**
     * @return array{changed: bool, months: int}
     */
    private function termChange(Debt $debt, CarbonImmutable $effectiveOn): array
    {
        if (! $this->canChangeTerm($debt)) {
            return ['changed' => false, 'months' => 0];
        }

        $current = app(DebtBook::class)->remainingTerm($debt->loadMissing('installments.planLine.transactions'), $effectiveOn);

        if ($current === 0) {
            return ['changed' => false, 'months' => 0];
        }

        $months = $this->typedTerm();

        if ($months === null) {
            throw ValidationException::withMessages([
                'termMonths' => __('Укажите срок от 1 до 600 месяцев.'),
            ]);
        }

        return [
            'changed' => $months !== $current,
            'months' => $months,
        ];
    }

    private function termDiffers(Debt $debt): bool
    {
        $months = $this->typedTerm();

        if ($months === null || ! $this->canChangeTerm($debt)) {
            return false;
        }

        return $months !== app(DebtBook::class)->remainingTerm($debt, $this->parsedConditionDate());
    }

    private function paymentWord(int $count): string
    {
        $mod10 = $count % 10;
        $mod100 = $count % 100;

        if ($mod10 === 1 && $mod100 !== 11) {
            return __('платёж');
        }

        if ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14)) {
            return __('платежа');
        }

        return __('платежей');
    }

    private function typedTerm(): ?int
    {
        if (! preg_match('/^\d+$/', trim($this->termMonths))) {
            return null;
        }

        $months = (int) $this->termMonths;

        return $months >= 1 && $months <= 600 ? $months : null;
    }

    private function termStatus(Debt $debt, string $result, CarbonImmutable $effectiveOn, int $months): ?string
    {
        if ($result === 'paid') {
            return __('Этот долг уже выплачен.');
        }

        if ($result === 'held') {
            return __('Срок сохранён. Платежи раньше этой даты и уже начатые оплаты не меняются.');
        }

        $preview = app(DebtBook::class)->previewTerm($debt, $months, $effectiveOn, (int) $debt->annual_rate_bps);
        FamilyActivity::tell($debt->household, auth()->user()->name.__(': срок ').$debt->counterparty.__(' теперь ').$months.__(' платежей с ').ru_pay_date($effectiveOn));

        if ($preview === null || $preview['last_on'] === null) {
            return __('Срок сохранён. Платежи раньше этой даты не меняются.');
        }

        return __('Срок сохранён. Платежи раньше этой даты не меняются. Новый платёж ').money($preview['payment_cents']).'. '.__('Последний платёж').' '.ru_pay_date($preview['last_on']).'.';
    }

    private function canChangeTerm(Debt $debt): bool
    {
        $debt->loadMissing('installments.planLine.transactions');

        return $debt->installments->contains(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0);
    }

    private function canChangePaymentDay(Debt $debt): bool
    {
        $debt->loadMissing('installments.planLine.transactions');

        return $debt->installments->contains(
            fn (DebtInstallment $row): bool => ! $row->isPaid()
                && (int) $row->total_cents > 0
                && $row->due_on !== null
                && ! $row->hasRecordedPayment(),
        );
    }

    private function fillPaymentDay(Debt $debt): void
    {
        $debt->loadMissing('installments.planLine.transactions');
        $next = $debt->installments->first(
            fn (DebtInstallment $row): bool => ! $row->isPaid()
                && (int) $row->total_cents > 0
                && $row->due_on !== null,
        );
        $this->paymentDay = $next?->due_on === null ? '' : (string) (int) $next->due_on->day;
    }

    private function closePaymentDay(): void
    {
        $this->paymentDay = '';
        $this->resetErrorBag('paymentDay');
        $this->editingPaymentDay = false;
    }

    private function fillTerm(Debt $debt): void
    {
        $from = $this->parsedConditionDate() ?? $this->today();
        $this->termMonths = (string) max(1, app(DebtBook::class)->remainingTerm($debt->loadMissing('installments.planLine.transactions'), $from));
    }

    private function canChangeRate(Debt $debt): bool
    {
        $debt->loadMissing('installments.planLine.transactions');

        return $debt->installments->filter(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0)->count() > 1;
    }

    private function fillRates(Debt $debt): void
    {
        $this->rateFixed = Debt::formatMilli((int) $debt->fixed_rate_bps);
        $this->rateEuribor = Debt::formatMilli((int) $debt->euribor_rate_bps);
    }

    private function fillConditionDate(Debt $debt): void
    {
        $this->conditionOn = $this->today()->toDateString();
    }

    private function fillFees(Debt $debt): void
    {
        $this->feeMonthly = $this->moneyInput((int) $debt->monthly_fee_cents);
        $this->feeIssuance = $this->moneyInput((int) $debt->issuance_fee_cents);
    }

    private function moneyInput(int $cents): string
    {
        if ($cents <= 0) {
            return '';
        }

        return number_format($cents / 100, 2, ',', '');
    }

    private function optionalCents(string $raw, string $field): int
    {
        if (trim($raw) === '') {
            return 0;
        }

        $cents = Money::toCents($raw);

        if ($cents === null || $cents < 0) {
            throw ValidationException::withMessages([
                $field => __('Сумма в евро, до двух знаков после запятой.'),
            ]);
        }

        return $cents;
    }

    private function openAmount(string $mode): void
    {
        $this->payMode = $mode;
        $line = $this->payableLine();
        $this->paying = false;
        $this->payAccountId = null;
        $this->payMode = $mode;
        $this->paymentNonce = (string) Str::uuid();
        $this->operationDate = $this->today()->toDateString();
        $this->operationAccountId = $line->account_id;
        $this->reset('operationAmount', 'operationNote', 'operationReceipt');
        $this->resetErrorBag();
    }

    private function resetPaymentForms(): void
    {
        $this->payMode = '';
        $this->reset('operationAmount', 'operationNote', 'operationReceipt');
        $this->resetErrorBag();
    }

    private function outstandingCents(): int
    {
        $debt = $this->debt()->load('installments.planLine.transactions');
        $next = $debt->installments->first(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0);

        return $next?->outstandingCents() ?? 0;
    }

    private function payFormNeedsDate(?PlanLine $line, ?DebtInstallment $next): bool
    {
        if (! $this->paying || $line === null || $next === null) {
            return false;
        }

        if ($line->transactions()->exists()) {
            return true;
        }

        $typed = Money::toCents(Money::normalize($this->operationAmount));

        return $typed !== null && $typed < $next->outstandingCents();
    }

    private function payableLine(): PlanLine
    {
        $debt = $this->debt()->load('installments.planLine.transactions');
        $next = $debt->installments->first(fn (DebtInstallment $row): bool => ! $row->isPaid() && (int) $row->total_cents > 0);
        $line = $next?->planLine;

        if ($line === null) {
            throw ValidationException::withMessages([
                'pay' => __('Нет неоплаченного платежа.'),
            ]);
        }

        return $line;
    }

    private function lineIsCurrent(PlanLine $line): bool
    {
        $line->loadMissing('period');
        $today = $this->today();
        $current = app(PeriodGenerator::class)->periodFor($this->household(), $today);

        return (int) $line->period_id === (int) $current->id;
    }

    private function lineIsPast(PlanLine $line): bool
    {
        $line->loadMissing('period');
        $current = app(PeriodGenerator::class)->periodFor($this->household(), $this->today());

        return $line->period->ends_on->toDateString() < $current->starts_on->toDateString();
    }

    private function lineIsFuture(PlanLine $line): bool
    {
        return ! $this->lineIsCurrent($line) && ! $this->lineIsPast($line);
    }

    private function paymentDate(PlanLine $line, PeriodGenerator $periods): CarbonImmutable
    {
        $today = $this->today();

        if ($line->expected_on === null) {
            return $today;
        }

        $expected = CarbonImmutable::parse($line->expected_on)->startOfDay();
        $current = $periods->periodFor($this->household(), $today);
        $day = $expected->toDateString();

        if ($day < $current->starts_on->toDateString() || $day > $current->ends_on->toDateString()) {
            return $today;
        }

        return $expected;
    }

    private function refuseFactOutsideCurrent(CarbonImmutable $date, string $key, PeriodGenerator $periods): void
    {
        $current = $periods->periodFor($this->household(), $this->today());
        $day = $date->toDateString();

        if ($day < $current->starts_on->toDateString() || $day > $current->ends_on->toDateString()) {
            throw ValidationException::withMessages([
                $key => __('Операцию можно записать только в текущем месяце.'),
            ]);
        }
    }

    private function requireAccount(mixed $accountId): Account
    {
        $account = Account::query()
            ->where('household_id', $this->household()->id)
            ->find($accountId);

        if (! $account instanceof Account) {
            throw ValidationException::withMessages([
                'operationAccountId' => __('Выберите счёт.'),
            ]);
        }

        return $account;
    }

    private function storeReceipt(Transaction $transaction, mixed $receipt): void
    {
        if (! $receipt instanceof TemporaryUploadedFile) {
            return;
        }

        $transaction->update([
            'receipt_path' => $receipt->store('receipts', 'public'),
        ]);
    }

    private function typedDay(string $raw, string $key): CarbonImmutable
    {
        $date = AppDate::parse($raw);

        if ($date === null) {
            throw ValidationException::withMessages([
                $key => __('Укажите дату.'),
            ]);
        }

        return $date;
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now($this->household()->timezone ?: 'Europe/Riga')->startOfDay();
    }

    private function debt(): Debt
    {
        return Debt::query()
            ->where('household_id', $this->household()->id)
            ->findOrFail($this->debtId);
    }

    private function household(): Household
    {
        return auth()->user()->currentHousehold();
    }
}
