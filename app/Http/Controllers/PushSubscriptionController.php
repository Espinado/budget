<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use App\Services\Push\WebPushEndpoint;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PushSubscriptionController extends Controller
{
    public function __construct(private WebPushEndpoint $endpoints) {}

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->payment_reminders_enabled) {
            return response()->json([
                'message' => __('Сначала разрешите уведомления.'),
            ], 422);
        }

        $request->merge([
            'channel' => $request->input('channel', PushSubscription::ChannelWeb),
        ]);

        $channel = $request->string('channel')->toString();

        $rules = [
            'channel' => ['required', Rule::in([PushSubscription::ChannelWeb, PushSubscription::ChannelAndroid])],
            'endpoint' => ['required', 'string', 'max:2048'],
        ];

        if ($channel === PushSubscription::ChannelWeb) {
            $rules['endpoint'][] = function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! $this->endpoints->allowed($value)) {
                    $fail(__('Адрес уведомлений должен быть публичным HTTPS.'));
                }
            };
            $rules['keys.p256dh'] = ['required', 'string', 'max:255'];
            $rules['keys.auth'] = ['required', 'string', 'max:255'];
            $rules['content_encoding'] = ['nullable', 'string', 'max:32'];
        }

        $data = $request->validate($rules, [
            'endpoint.required' => __('Нет адреса устройства для напоминаний.'),
            'keys.p256dh.required' => __('Нет ключа устройства для напоминаний.'),
            'keys.auth.required' => __('Нет ключа устройства для напоминаний.'),
        ]);

        $endpoint = $data['endpoint'];

        PushSubscription::query()->updateOrCreate(
            [
                'user_id' => $user->id,
                'channel' => $data['channel'],
                'endpoint_hash' => PushSubscription::hashEndpoint($endpoint),
            ],
            [
                'endpoint' => $endpoint,
                'public_key' => $data['keys']['p256dh'] ?? null,
                'auth_token' => $data['keys']['auth'] ?? null,
                'content_encoding' => $data['content_encoding'] ?? ($data['channel'] === PushSubscription::ChannelWeb ? 'aes128gcm' : null),
                'user_agent' => substr((string) $request->userAgent(), 0, 255),
                'last_seen_at' => now(),
            ],
        );

        return response()->json(['saved' => true]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:2048'],
            'channel' => ['nullable', Rule::in([PushSubscription::ChannelWeb, PushSubscription::ChannelAndroid])],
        ], [
            'endpoint.required' => __('Нет адреса устройства для напоминаний.'),
        ]);

        $request->user()->pushSubscriptions()
            ->where('channel', $data['channel'] ?? PushSubscription::ChannelWeb)
            ->where('endpoint_hash', PushSubscription::hashEndpoint($data['endpoint']))
            ->delete();

        return response()->json(['deleted' => true]);
    }
}
