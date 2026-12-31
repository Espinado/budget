<?php

namespace Tests\Feature;

use App\Enums\DebtDirection;
use App\Livewire\Budget\DebtShow;
use App\Models\Account;
use App\Models\Debt;
use App\Models\PlanLine;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budget\DebtBook;
use App\Services\Budget\PeriodGenerator;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class DebtPayButtonsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_debt_card_shows_one_pay_button_and_three_actions(): void
    {
        [$user, $debt] = $this->schedule();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->assertSee('Оплатить')
            ->assertDontSee('Досрочно')
            ->assertDontSee('Частями')
            ->assertSee('wire:click="startPay"', false)
            ->assertDontSee('wire:click="openEarly"', false)
            ->assertDontSee('wire:click="openParts"', false)
            ->assertSee('data-focus-open', false)
            ->call('startPay')
            ->assertSee('Добровольный платёж')
            ->assertSee('Закрыть кредит полностью')
            ->assertSee('Оплатить ежемесячный платёж')
            ->assertDontSee('Частями записывает меньшую сумму')
            ->assertDontSee('Ближайший платёж стоит в следующем месяце');
    }

    public function test_pay_opens_the_amount_field_and_records_a_smaller_part(): void
    {
        Storage::fake('public');
        [$user, $debt, $line, $account] = $this->schedule();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('chooseInstallment')
            ->assertSet('paying', true)
            ->assertSet('operationAmount', '30,00')
            ->assertSee('data-focus-fields', false)
            ->assertSee('Сумма операции, €')
            ->set('operationAmount', '10,00')
            ->assertSee('Дата')
            ->assertSee('Примечание')
            ->assertSee('Чек')
            ->set('operationDate', '15.11.2026')
            ->set('operationNote', 'Часть платежа')
            ->set('operationReceipt', UploadedFile::fake()->createWithContent('part.jpg', base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAb/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIQAxAAAAGf/9k=')))
            ->set('payAccountId', $account->id)
            ->call('confirmPay')
            ->assertHasNoErrors();

        $partial = Transaction::query()->where('plan_line_id', $line->id)->firstOrFail();
        $this->assertSame(1_000, (int) $partial->amount_cents);
        $this->assertSame('Часть платежа', $partial->note);
        $this->assertNotNull($partial->receipt_path);
        Storage::disk('public')->assertExists($partial->receipt_path);
        $this->assertNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));
        $this->assertSame(2_000, $debt->installments()->where('sequence', 1)->firstOrFail()->outstandingCents());

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt->fresh()])
            ->assertDontSee('wire:click="startPay" disabled', false)
            ->call('chooseInstallment')
            ->assertSet('operationAmount', '20,00')
            ->set('operationAmount', '20,00')
            ->set('operationDate', '15.11.2026')
            ->set('payAccountId', $account->id)
            ->call('confirmPay')
            ->assertHasNoErrors();

        $this->assertSame(2, Transaction::query()->where('plan_line_id', $line->id)->count());
        $this->assertNotNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));
    }

    public function test_pay_with_the_full_amount_still_records_the_nearest_payment(): void
    {
        [$user, $debt, $line, $account] = $this->schedule();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('chooseInstallment')
            ->set('payAccountId', $account->id)
            ->call('confirmPay')
            ->assertHasNoErrors();

        $this->assertSame(1, Transaction::query()->where('plan_line_id', $line->id)->count());
        $this->assertSame(3_000, (int) Transaction::query()->where('plan_line_id', $line->id)->value('amount_cents'));
        $this->assertNotNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));
    }

    public function test_an_installment_amount_above_the_nearest_payment_covers_the_row_and_reduces_the_loan(): void
    {
        [$user, $debt, $line, $account] = $this->schedule();
        $principalBefore = (int) $debt->fresh()->principal_cents;

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('chooseInstallment')
            ->set('earlyEffect', 'term')
            ->set('operationAmount', '40,00')
            ->set('payAccountId', $account->id)
            ->call('confirmPay')
            ->assertHasNoErrors();

        $this->assertSame(1, Transaction::query()->where('plan_line_id', $line->id)->count());
        $this->assertSame(4_000, (int) Transaction::query()->where('plan_line_id', $line->id)->value('amount_cents'));
        $this->assertNotNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));
        $this->assertLessThan($principalBefore, (int) $debt->fresh()->principal_cents);
    }

    public function test_the_old_parts_action_still_records_a_partial_payment(): void
    {
        [$user, $debt, $line, $account] = $this->schedule();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openParts')
            ->set('operationAmount', '10,00')
            ->set('operationDate', '15.11.2026')
            ->set('operationAccountId', $account->id)
            ->call('addOperation')
            ->assertHasNoErrors();

        $this->assertSame(1_000, (int) Transaction::query()->where('plan_line_id', $line->id)->value('amount_cents'));
        $this->assertNull($debt->installments()->where('sequence', 1)->value('paid_transaction_id'));
    }

    public function test_early_pay_still_defaults_to_today_and_the_closing_amount(): void
    {
        [$user, $debt] = $this->schedule();

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->call('openEarly')
            ->assertSet('payMode', 'early')
            ->assertSet('operationDate', '2026-11-15')
            ->assertSee('data-focus-fields', false)
            ->set('operationAmount', '80,00')
            ->assertSee('Уменьшить платёж')
            ->assertSee('Сократить срок');
    }

    public function test_the_latvian_card_uses_one_payment_button(): void
    {
        [$user, $debt] = $this->schedule();
        app()->setLocale('lv');

        Livewire::actingAs($user)
            ->test(DebtShow::class, ['debt' => $debt])
            ->assertSee('Samaksāt')
            ->assertDontSee('Pirms termiņa')
            ->assertDontSee('Pa daļām')
            ->call('startPay')
            ->assertSee('Brīvprātīgs maksājums')
            ->assertSee('Slēgt kredītu pilnībā')
            ->assertSee('Samaksāt mēneša maksājumu')
            ->assertSee('Samaksāts 0 no')
            ->assertDontSee('Оплачено');
    }

    /**
     * @return array{User, Debt, PlanLine, Account}
     */
    private function schedule(): array
    {
        if (User::query()->where('email', 'demo@budget.test')->doesntExist()) {
            $this->seed(DemoBudgetSeeder::class);
        }

        $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00', 'Europe/Riga'));
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();
        $credit = $household->categories()->where('name', 'Кредит')->firstOrFail();
        $account = $household->accounts()->where('name', 'Luminor Debet')->firstOrFail();
        $rows = [
            ['sequence' => 1, 'due_on' => '2026-11-15', 'principal_before_cents' => 9_000, 'principal_cents' => 3_000, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 3_000],
            ['sequence' => 2, 'due_on' => '2026-12-15', 'principal_before_cents' => 6_000, 'principal_cents' => 3_000, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 3_000],
            ['sequence' => 3, 'due_on' => '2027-01-15', 'principal_before_cents' => 3_000, 'principal_cents' => 3_000, 'interest_cents' => 0, 'other_cents' => 0, 'fee_cents' => 0, 'total_cents' => 3_000],
        ];
        $debt = app(DebtBook::class)->place($household, $credit, 'Банк', 'Банк-1', null, 0, $rows, DebtDirection::Borrow);
        $line = $debt->installments()->where('sequence', 1)->firstOrFail()->planLine;
        app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2026-11-15'));

        return [$user, $debt, $line, $account];
    }
}
