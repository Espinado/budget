<?php

namespace App\Services\Push;

use App\Models\PushSubscription;

final class PushDelivery
{
    public function __construct(private WebPushClient $webPush) {}

    /**
     * Deliver one reminder to a stored device. The reminder rules stay the same
     * when a later Android client stores a different channel.
     *
     * @param  array{title: string, body: string, url: string}  $payload
     */
    public function send(PushSubscription $subscription, array $payload): bool
    {
        return match ($subscription->channel) {
            PushSubscription::ChannelWeb => $this->webPush->send($subscription, $payload),
            default => false,
        };
    }
}
