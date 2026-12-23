<?php

namespace Tests\Feature;

use App\Enums\CashflowType;
use App\Enums\DebtDirection;
use App\Enums\DebtKind;
use App\Livewire\Budget\Settings;
use App\Models\Category;
use App\Models\Debt;
use App\Models\DebtInstallment;
use App\Models\Household;
use App\Models\PaymentReminderSend;
use App\Models\PlanLine;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\Budget\PeriodGenerator;
use App\Services\Budget\UpcomingPaymentReminders;
use App\Services\Push\WebPushEncryption;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class PaymentReminderTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_account_starts_with_notifications_allowed(): void
    {
        [$user] = $this->family();

        $this->assertTrue($user->fresh()->payment_reminders_enabled);

        $this->actingAs($user)
            ->get('/settings')
            ->assertOk()
            ->assertSee('Разрешить уведомления')
            ->assertSee('role="switch"', false);
    }

    public function test_dated_unpaid_expense_gets_a_morning_reminder_on_the_day_and_the_day_before(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-22 08:30:00', 'Europe/Riga'));
        [$user, $household, $category] = $this->family();
        $line = $this->planLine($household, $category, 'Аренда', 45000, '2026-12-23');
        $reminders = app(UpcomingPaymentReminders::class);

        $dayBefore = $reminders->dueFor($user);
        $this->assertCount(1, $dayBefore);
        $this->assertSame(PaymentReminderSend::KindDayBefore, $dayBefore[0]['kind']);
        $this->assertSame('Завтра платёж: Аренда, 450,00 €, 23/12/2026.', $dayBefore[0]['body']);
        $this->assertSame('plan-line:'.$line->id, $dayBefore[0]['occurrence_key']);

        $this->travelTo(CarbonImmutable::parse('2026-12-23 08:30:00', 'Europe/Riga'));
        $onDay = $reminders->dueFor($user->fresh());
        $this->assertCount(1, $onDay);
        $this->assertSame(PaymentReminderSend::KindOnDay, $onDay[0]['kind']);
        $this->assertSame('Сегодня платёж: Аренда, 450,00 €, 23/12/2026.', $onDay[0]['body']);
    }

    public function test_a_payment_without_a_date_gets_no_reminder(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-23 08:30:00', 'Europe/Riga'));
        [$user, $household, $category] = $this->family();
        $this->planLine($household, $category, 'Питание', 20000, null);

        $this->assertSame([], app(UpcomingPaymentReminders::class)->dueFor($user));
    }

    public function test_a_paid_occurrence_gets_no_reminder(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-23 08:30:00', 'Europe/Riga'));
        [$user, $household, $category] = $this->family();
        $line = $this->planLine($household, $category, 'Аренда', 45000, '2026-12-23');
        $account = $household->accounts()->firstOrFail();

        app(PeriodGenerator::class)->record(
            $household,
            $category,
            CashflowType::Expense,
            45000,
            CarbonImmutable::parse('2026-12-23'),
            null,
            $line,
            $user->id,
            $account,
        );

        $this->assertSame([], app(UpcomingPaymentReminders::class)->dueFor($user));
    }

    public function test_turning_the_switch_off_stops_reminders(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-23 08:30:00', 'Europe/Riga'));
        [$user, $household, $category] = $this->family();
        $this->planLine($household, $category, 'Аренда', 45000, '2026-12-23');

        Livewire::actingAs($user)
            ->test(Settings::class)
            ->assertSet('paymentRemindersEnabled', true)
            ->set('paymentRemindersEnabled', false)
            ->assertSet('paymentRemindersEnabled', false);

        $this->assertFalse($user->fresh()->payment_reminders_enabled);
        $this->assertSame([], app(UpcomingPaymentReminders::class)->dueFor($user->fresh()));
    }

    public function test_income_with_a_date_is_not_a_payment_reminder(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-23 08:30:00', 'Europe/Riga'));
        [$user, $household] = $this->family();
        $income = $household->categories()->where('type', CashflowType::Income)->firstOrFail();
        $this->planLine($household, $income, 'Зарплата', 100000, '2026-12-23');

        $this->assertSame([], app(UpcomingPaymentReminders::class)->dueFor($user));
    }

    public function test_an_undated_debt_installment_gets_no_reminder_and_a_dated_unpaid_one_does(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-23 08:30:00', 'Europe/Riga'));
        [$user, $household, $category] = $this->family();
        $undated = $this->installment($household, $category, 'Сосед', null, 12000);
        $dated = $this->installment($household, $category, 'Банк', '2026-12-23', 8000);

        $due = app(UpcomingPaymentReminders::class)->dueFor($user);
        $keys = array_column($due, 'occurrence_key');

        $this->assertNotContains('installment:'.$undated->id, $keys);
        $this->assertContains('installment:'.$dated->id, $keys);
        $this->assertSame('Сегодня платёж: Банк, 80,00 €, 23/12/2026.', $due[0]['body']);
    }

    public function test_latvian_interface_gets_the_latvian_reminder_text(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-23 08:30:00', 'Europe/Riga'));
        [$user, $household, $category] = $this->family();
        $user->forceFill(['locale' => 'lv'])->save();
        $this->planLine($household, $category, 'Īre', 45000, '2026-12-23');

        $due = app(UpcomingPaymentReminders::class)->dueFor($user->fresh());

        $this->assertSame('Šodien maksājums: Īre, 450,00 €, 23/12/2026.', $due[0]['body']);
    }

    public function test_the_scheduled_command_sends_only_when_notifications_are_allowed(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-23 08:30:00', 'Europe/Riga'));
        [$user, $household, $category] = $this->family();
        $this->planLine($household, $category, 'Аренда', 45000, '2026-12-23');
        $this->configureWebPush();
        $this->storeWebSubscription($user, 'https://push.example/one');
        Http::fake([
            'https://push.example/*' => Http::response('', 201),
        ]);

        $this->artisan('payments:send-reminders')->assertSuccessful();
        $this->assertSame(1, PaymentReminderSend::query()->count());
        Http::assertSentCount(1);

        $user->forceFill(['payment_reminders_enabled' => false])->save();
        $this->travelTo(CarbonImmutable::parse('2026-12-24 08:30:00', 'Europe/Riga'));
        $this->planLine($household, $category, 'Связь', 1500, '2026-12-24');

        $this->artisan('payments:send-reminders')->assertSuccessful();
        $this->assertSame(1, PaymentReminderSend::query()->count());
        Http::assertSentCount(1);
    }

    public function test_a_rescheduled_unpaid_payment_gets_a_reminder_for_the_new_date(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-22 08:30:00', 'Europe/Riga'));
        [$user, $household, $category] = $this->family();
        $line = $this->planLine($household, $category, 'Аренда', 45000, '2026-12-23');
        $reminders = app(UpcomingPaymentReminders::class);

        $first = $reminders->dueFor($user);
        $this->assertCount(1, $first);
        $reminders->markSent($user, $first[0]['occurrence_key'], $first[0]['payment_on'], $first[0]['kind']);
        $this->assertSame([], $reminders->dueFor($user));

        $line->forceFill(['expected_on' => '2026-12-25'])->save();
        $this->travelTo(CarbonImmutable::parse('2026-12-24 08:30:00', 'Europe/Riga'));

        $moved = $reminders->dueFor($user->fresh());
        $this->assertCount(1, $moved);
        $this->assertSame(PaymentReminderSend::KindDayBefore, $moved[0]['kind']);
        $this->assertSame('2026-12-25', $moved[0]['payment_on']);
        $this->assertSame('Завтра платёж: Аренда, 450,00 €, 25/12/2026.', $moved[0]['body']);
    }

    public function test_the_scheduled_command_does_not_post_to_a_private_stored_endpoint(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-23 08:30:00', 'Europe/Riga'));
        [$user, $household, $category] = $this->family();
        $this->planLine($household, $category, 'Аренда', 45000, '2026-12-23');
        $this->configureWebPush();
        $this->storeWebSubscription($user, 'https://127.0.0.1/internal');
        Http::fake();

        $this->artisan('payments:send-reminders')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(0, PaymentReminderSend::query()->count());
    }

    public function test_help_describes_the_notification_switch(): void
    {
        $this->get('/help')
            ->assertOk()
            ->assertSee('Разрешить уведомления')
            ->assertSee('Сначала он включён')
            ->assertSee('Переключатель следует разрешению телефона или браузера')
            ->assertSee('накануне и в день платежа')
            ->assertSee('У платежа без даты напоминания нет')
            ->assertSee('Если телефон запретил уведомления, переключатель выключен');
    }

    /**
     * @return array{0: User, 1: Household, 2: Category}
     */
    private function family(): array
    {
        $household = Household::query()->create([
            'name' => 'Наша семья',
            'currency' => 'EUR',
            'timezone' => 'Europe/Riga',
            'anchor_day' => 1,
        ]);
        $user = User::factory()->create([
            'email' => 'anna@family.test',
            'locale' => 'ru',
        ]);
        $user->households()->attach($household->id, ['role' => 'owner']);
        $household->accounts()->create([
            'name' => 'Наличные',
            'kind' => 'cash',
            'role' => 'operating',
            'balance_cents' => 100000,
            'sort' => 10,
        ]);
        $household->categories()->create([
            'type' => CashflowType::Income,
            'name' => 'Зарплата',
            'sort' => 10,
        ]);
        $expense = $household->categories()->create([
            'type' => CashflowType::Expense,
            'name' => 'Жильё',
            'sort' => 20,
        ]);
        app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::parse('2026-12-23'));

        return [$user, $household, $expense];
    }

    private function planLine(Household $household, Category $category, string $title, int $cents, ?string $expectedOn): PlanLine
    {
        $period = app(PeriodGenerator::class)->periodFor(
            $household,
            CarbonImmutable::parse($expectedOn ?? '2026-12-23'),
        );

        return app(PeriodGenerator::class)->addPlanLine(
            $period,
            $category,
            $title,
            $cents,
            $expectedOn === null ? null : CarbonImmutable::parse($expectedOn),
        );
    }

    private function installment(Household $household, Category $category, string $counterparty, ?string $dueOn, int $cents): DebtInstallment
    {
        $debt = Debt::query()->create([
            'household_id' => $household->id,
            'category_id' => $category->id,
            'direction' => DebtDirection::Borrow,
            'kind' => DebtKind::Personal,
            'counterparty' => $counterparty,
            'annual_rate_bps' => 0,
            'principal_cents' => $cents,
        ]);

        return $debt->installments()->create([
            'sequence' => 1,
            'due_on' => $dueOn,
            'principal_before_cents' => $cents,
            'principal_cents' => $cents,
            'interest_cents' => 0,
            'other_cents' => 0,
            'fee_cents' => 0,
            'total_cents' => $cents,
        ]);
    }

    private function configureWebPush(): void
    {
        $encryption = app(WebPushEncryption::class);
        $key = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        $details = openssl_pkey_get_details($key);

        config([
            'webpush.public_key' => $encryption->encode($encryption->rawPublicKey($key)),
            'webpush.private_key' => $encryption->encode(str_pad($details['ec']['d'], 32, "\0", STR_PAD_LEFT)),
            'webpush.subject' => 'mailto:rvr@arguss.lv',
        ]);
    }

    private function storeWebSubscription(User $user, string $endpoint): void
    {
        $encryption = app(WebPushEncryption::class);
        $key = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);

        PushSubscription::query()->create([
            'user_id' => $user->id,
            'channel' => PushSubscription::ChannelWeb,
            'endpoint_hash' => PushSubscription::hashEndpoint($endpoint),
            'endpoint' => $endpoint,
            'public_key' => $encryption->encode($encryption->rawPublicKey($key)),
            'auth_token' => $encryption->encode(random_bytes(16)),
        ]);
    }
}
