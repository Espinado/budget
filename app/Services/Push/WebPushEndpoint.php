<?php

namespace App\Services\Push;

final class WebPushEndpoint
{
    public function allowed(string $endpoint): bool
    {
        $parts = parse_url($endpoint);

        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https') {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));

        if ($host === '' || $this->blockedHostName($host)) {
            return false;
        }

        $literal = str_starts_with($host, '[') && str_ends_with($host, ']')
            ? substr($host, 1, -1)
            : $host;

        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            return $this->publicAddress($literal);
        }

        $addresses = $this->resolve($host);

        if ($addresses === []) {
            return false;
        }

        foreach ($addresses as $address) {
            if (! $this->publicAddress($address)) {
                return false;
            }
        }

        return true;
    }

    private function blockedHostName(string $host): bool
    {
        return $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local');
    }

    /**
     * @return list<string>
     */
    private function resolve(string $host): array
    {
        $addresses = gethostbynamel($host) ?: [];
        $aaaa = @dns_get_record($host, DNS_AAAA);

        if (is_array($aaaa)) {
            foreach ($aaaa as $record) {
                if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $addresses[] = $record['ipv6'];
                }
            }
        }

        return array_values(array_unique($addresses));
    }

    private function publicAddress(string $ip): bool
    {
        $packed = @inet_pton($ip);

        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            $packed = substr($packed, 12);
        }

        if (strlen($packed) === 4) {
            return $this->publicIpv4($packed);
        }

        return $this->publicIpv6($packed);
    }

    private function publicIpv4(string $packed): bool
    {
        $first = ord($packed[0]);
        $second = ord($packed[1]);

        if ($first === 0 || $first === 10 || $first === 127) {
            return false;
        }

        if ($first === 169 && $second === 254) {
            return false;
        }

        if ($first === 172 && $second >= 16 && $second <= 31) {
            return false;
        }

        if ($first === 192 && $second === 168) {
            return false;
        }

        return true;
    }

    private function publicIpv6(string $packed): bool
    {
        if ($packed === str_repeat("\0", 16) || $packed === str_repeat("\0", 15)."\x01") {
            return false;
        }

        $first = ord($packed[0]);
        $second = ord($packed[1]);

        if (($first & 0xFE) === 0xFC) {
            return false;
        }

        if ($first === 0xFE && ($second & 0xC0) === 0x80) {
            return false;
        }

        return true;
    }
}
