<?php

namespace App\Services\Push;

use RuntimeException;

final class WebPushEncryption
{
    /**
     * Encrypt a payload for one Web Push subscription (RFC 8291, aes128gcm).
     *
     * @param  array{salt?: string, local_private_key?: string, local_public_key?: string}  $fixed
     */
    public function encrypt(string $payload, string $userPublicKey, string $userAuthToken, array $fixed = []): string
    {
        $uaPublic = $this->decode($userPublicKey);
        $authSecret = $this->decode($userAuthToken);

        if (strlen($uaPublic) !== 65 || $uaPublic[0] !== "\x04" || strlen($authSecret) !== 16) {
            throw new RuntimeException('Web Push subscription keys are not valid.');
        }

        if (isset($fixed['local_private_key'], $fixed['local_public_key'])) {
            $localPrivate = $this->privateKeyFromRaw($fixed['local_private_key'], $fixed['local_public_key']);
            $asPublic = $this->rawPublicKey($localPrivate);
        } else {
            $localPrivate = openssl_pkey_new([
                'curve_name' => 'prime256v1',
                'private_key_type' => OPENSSL_KEYTYPE_EC,
            ]);

            if ($localPrivate === false) {
                throw new RuntimeException('Could not create a Web Push key pair.');
            }

            $asPublic = $this->rawPublicKey($localPrivate);
        }

        $peer = $this->publicKeyFromRaw($uaPublic);
        $shared = openssl_pkey_derive($peer, $localPrivate);

        if (! is_string($shared) || $shared === '') {
            throw new RuntimeException('Could not derive the Web Push shared secret.');
        }

        $shared = str_pad($shared, 32, "\0", STR_PAD_LEFT);
        $salt = isset($fixed['salt']) ? $this->decode($fixed['salt']) : random_bytes(16);

        if (strlen($salt) !== 16) {
            throw new RuntimeException('Web Push salt must be 16 bytes.');
        }

        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0".$uaPublic.$asPublic, $authSecret);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $tag = '';
        $cipher = openssl_encrypt($payload."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);

        if (! is_string($cipher) || $tag === '') {
            throw new RuntimeException('Could not encrypt the Web Push payload.');
        }

        $header = $salt.pack('N', 4096).chr(65).$asPublic;

        return $header.$cipher.$tag;
    }

    public function decode(string $value): string
    {
        $padded = strtr($value, '-_', '+/');
        $remainder = strlen($padded) % 4;

        if ($remainder > 0) {
            $padded .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($padded, true);

        if (! is_string($decoded)) {
            throw new RuntimeException('Could not decode a Web Push key.');
        }

        return $decoded;
    }

    public function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * @return \OpenSSLAsymmetricKey
     */
    public function privateKeyFromRaw(string $privateKey, string $publicKey)
    {
        $d = $this->rawScalar($privateKey);
        $point = $this->decode($publicKey);

        if (strlen($point) !== 65 || $point[0] !== "\x04") {
            throw new RuntimeException('Web Push public key is not an uncompressed P-256 point.');
        }

        $sec1 = hex2bin('30770201010420').$d.hex2bin('a00a06082a8648ce3d030107a144034200').$point;
        $pem = "-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode($sec1), 64, "\n")."-----END EC PRIVATE KEY-----\n";
        $key = openssl_pkey_get_private($pem);

        if ($key === false) {
            throw new RuntimeException('Could not read the Web Push private key.');
        }

        return $key;
    }

    /**
     * @param  \OpenSSLAsymmetricKey  $key
     */
    public function rawPublicKey($key): string
    {
        $details = openssl_pkey_get_details($key);

        if (! is_array($details) || ! isset($details['ec']['x'], $details['ec']['y'])) {
            throw new RuntimeException('Could not read the Web Push public key.');
        }

        return "\x04"
            .str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)
            .str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
    }

    /**
     * @return \OpenSSLAsymmetricKey
     */
    public function publicKeyFromRaw(string $raw)
    {
        if (strlen($raw) !== 65 || $raw[0] !== "\x04") {
            throw new RuntimeException('Web Push public key is not an uncompressed P-256 point.');
        }

        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$raw;
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);

        if ($key === false) {
            throw new RuntimeException('Could not read the Web Push public key.');
        }

        return $key;
    }

    private function rawScalar(string $value): string
    {
        if (strlen($value) === 32) {
            return $value;
        }

        $decoded = $this->decode($value);

        if (strlen($decoded) !== 32) {
            throw new RuntimeException('Web Push private key must be 32 bytes.');
        }

        return $decoded;
    }
}
