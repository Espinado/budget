<?php

namespace App\Console\Commands;

use App\Services\Push\WebPushEncryption;
use Illuminate\Console\Command;

class GenerateVapidKeys extends Command
{
    protected $signature = 'push:vapid';

    protected $description = 'Сделать пару VAPID-ключей для push-напоминаний. В git их не класть.';

    public function handle(WebPushEncryption $encryption): int
    {
        $key = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);

        if ($key === false) {
            $this->error('Не удалось создать ключи.');

            return self::FAILURE;
        }

        $details = openssl_pkey_get_details($key);

        if (! is_array($details) || ! isset($details['ec']['d'])) {
            $this->error('Не удалось прочитать ключи.');

            return self::FAILURE;
        }

        $this->line('VAPID_PUBLIC_KEY='.$encryption->encode($encryption->rawPublicKey($key)));
        $this->line('VAPID_PRIVATE_KEY='.$encryption->encode(str_pad($details['ec']['d'], 32, "\0", STR_PAD_LEFT)));
        $this->line('VAPID_SUBJECT="mailto:rvr@arguss.lv"');

        return self::SUCCESS;
    }
}
