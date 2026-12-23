<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Web Push VAPID keys
    |--------------------------------------------------------------------------
    |
    | Generate a pair with `php artisan push:vapid` and put the values in the
    | environment. Do not commit the private key.
    |
    */

    'public_key' => env('VAPID_PUBLIC_KEY'),

    'private_key' => env('VAPID_PRIVATE_KEY'),

    'subject' => env('VAPID_SUBJECT', 'mailto:rvr@arguss.lv'),

    'morning_hour' => 8,

];
