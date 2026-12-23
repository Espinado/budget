<?php

namespace App\Services\Push;

use App\Models\PushSubscription;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class WebPushClient
{
    public function __construct(
        private WebPushEncryption $encryption,
        private WebPushEndpoint $endpoints,
    ) {}

    public function configured(): bool
    {
        return is_string(config('webpush.public_key'))
            && config('webpush.public_key') !== ''
            && is_string(config('webpush.private_key'))
            && config('webpush.private_key') !== '';
    }

    /**
     * @param  array{title: string, body: string, url: string}  $payload
     */
    public function send(PushSubscription $subscription, array $payload): bool
    {
        if (! $this->configured() || $subscription->public_key === null || $subscription->auth_token === null) {
            return false;
        }

        if (! $this->endpoints->allowed($subscription->endpoint)) {
            return false;
        }

        $body = $this->encryption->encrypt(
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $subscription->public_key,
            $subscription->auth_token,
        );

        $response = Http::connectTimeout(3)
            ->timeout(8)
            ->withoutRedirecting()
            ->withHeaders([
                'Authorization' => $this->vapidHeader($subscription->endpoint),
                'Content-Encoding' => 'aes128gcm',
                'Content-Type' => 'application/octet-stream',
                'TTL' => '86400',
                'Urgency' => 'normal',
            ])
            ->withBody($body, 'application/octet-stream')
            ->post($subscription->endpoint);

        if (in_array($response->status(), [404, 410], true)) {
            $subscription->delete();

            return false;
        }

        return $response->successful();
    }

    public function vapidHeader(string $endpoint): string
    {
        $public = (string) config('webpush.public_key');
        $private = (string) config('webpush.private_key');
        $subject = (string) config('webpush.subject', 'mailto:rvr@arguss.lv');
        $origin = $this->origin($endpoint);
        $header = $this->encryption->encode(json_encode(['typ' => 'JWT', 'alg' => 'ES256'], JSON_THROW_ON_ERROR));
        $claims = $this->encryption->encode(json_encode([
            'aud' => $origin,
            'exp' => time() + 12 * 3600,
            'sub' => $subject,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $input = $header.'.'.$claims;
        $key = $this->encryption->privateKeyFromRaw($private, $public);
        $der = '';

        if (! openssl_sign($input, $der, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Could not sign the Web Push token.');
        }

        return 'vapid t='.$input.'.'.$this->encryption->encode($this->derToRaw($der)).', k='.$public;
    }

    private function origin(string $endpoint): string
    {
        $parts = parse_url($endpoint);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw new RuntimeException('Web Push endpoint is not a URL.');
        }

        $origin = $parts['scheme'].'://'.$parts['host'];

        if (isset($parts['port'])) {
            $origin .= ':'.$parts['port'];
        }

        return $origin;
    }

    private function derToRaw(string $der): string
    {
        $offset = 2;

        if ((ord($der[1]) & 0x80) !== 0) {
            $offset += ord($der[1]) & 0x7F;
        }

        $raw = '';

        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$offset + 1]);
            $integer = substr($der, $offset + 2, $length);
            $raw .= str_pad(ltrim($integer, "\0"), 32, "\0", STR_PAD_LEFT);
            $offset += 2 + $length;
        }

        return $raw;
    }
}
