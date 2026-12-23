<?php

namespace Tests\Feature;

use App\Livewire\Budget\Settings;
use App\Models\Household;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PushSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_store_a_subscription(): void
    {
        $this->postJson('/push/subscriptions', [
            'endpoint' => 'https://push.example/guest',
            'keys' => ['p256dh' => 'abc', 'auth' => 'def'],
        ])->assertUnauthorized();
    }

    public function test_allowed_user_can_store_a_web_subscription(): void
    {
        $user = $this->member();

        $this->actingAs($user)
            ->postJson('/push/subscriptions', [
                'endpoint' => 'https://push.example/phone',
                'keys' => ['p256dh' => 'public-key', 'auth' => 'auth-token'],
            ])
            ->assertOk()
            ->assertJson(['saved' => true]);

        $this->assertDatabaseHas('push_subscriptions', [
            'user_id' => $user->id,
            'channel' => 'web',
            'endpoint' => 'https://push.example/phone',
        ]);
    }

    public function test_turned_off_notifications_refuse_a_new_subscription(): void
    {
        $user = $this->member();
        $user->forceFill(['payment_reminders_enabled' => false])->save();

        $this->actingAs($user)
            ->postJson('/push/subscriptions', [
                'endpoint' => 'https://push.example/phone',
                'keys' => ['p256dh' => 'public-key', 'auth' => 'auth-token'],
            ])
            ->assertStatus(422)
            ->assertJson(['message' => 'Сначала разрешите уведомления.']);

        $this->assertSame(0, PushSubscription::query()->count());
    }

    public function test_turning_the_switch_off_deletes_stored_subscriptions(): void
    {
        $user = $this->member();
        PushSubscription::query()->create([
            'user_id' => $user->id,
            'channel' => PushSubscription::ChannelWeb,
            'endpoint_hash' => PushSubscription::hashEndpoint('https://push.example/phone'),
            'endpoint' => 'https://push.example/phone',
            'public_key' => 'public-key',
            'auth_token' => 'auth-token',
        ]);

        Livewire::actingAs($user)
            ->test(Settings::class)
            ->set('paymentRemindersEnabled', false);

        $this->assertSame(0, PushSubscription::query()->count());
        $this->assertFalse($user->fresh()->payment_reminders_enabled);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unsafeWebPushEndpoints(): array
    {
        return [
            'plain http' => ['http://push.example/phone'],
            'localhost' => ['https://localhost/phone'],
            'loopback' => ['https://127.0.0.1/phone'],
            'private network' => ['https://192.168.1.8/phone'],
            'link local' => ['https://169.254.10.2/phone'],
            'ipv6 loopback' => ['https://[::1]/phone'],
        ];
    }

    #[DataProvider('unsafeWebPushEndpoints')]
    public function test_unsafe_web_push_endpoint_is_rejected_with_422(string $endpoint): void
    {
        $user = $this->member();

        $this->actingAs($user)
            ->postJson('/push/subscriptions', [
                'endpoint' => $endpoint,
                'keys' => ['p256dh' => 'public-key', 'auth' => 'auth-token'],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['endpoint'])
            ->assertJsonFragment(['Адрес уведомлений должен быть публичным HTTPS.']);

        $this->assertSame(0, PushSubscription::query()->count());
    }

    public function test_android_channel_can_be_stored_without_browser_keys(): void
    {
        $user = $this->member();

        $this->actingAs($user)
            ->postJson('/push/subscriptions', [
                'channel' => 'android',
                'endpoint' => 'fcm-token-1',
            ])
            ->assertOk();

        $this->assertDatabaseHas('push_subscriptions', [
            'user_id' => $user->id,
            'channel' => 'android',
            'endpoint' => 'fcm-token-1',
        ]);
    }

    private function member(): User
    {
        $household = Household::query()->create([
            'name' => 'Наша семья',
            'currency' => 'EUR',
            'timezone' => 'Europe/Riga',
            'anchor_day' => 1,
        ]);
        $user = User::factory()->create(['email' => 'anna@family.test']);
        $user->households()->attach($household->id, ['role' => 'owner']);
        $household->accounts()->create([
            'name' => 'Наличные',
            'kind' => 'cash',
            'role' => 'operating',
            'balance_cents' => 0,
            'sort' => 10,
        ]);

        return $user;
    }
}
