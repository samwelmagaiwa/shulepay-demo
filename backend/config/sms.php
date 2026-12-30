<?php

return [
    'driver' => env('SMS_DRIVER', 'kilakona'),
    'enabled' => env('SMS_ENABLED', false),

    // The scheduled SMS jobs (promise and subscription reminders, weekly report) run only
    // when this is on. Separate from `enabled`, which gates every SMS the app sends.
    'scheduled_enabled' => env('SMS_SCHEDULED_ENABLED', false),

    'kilakona' => [
        'api_url' => env('SMS_API_URL', 'https://messaging.kilakona.co.tz/api/v1/vendor/message/send'),
        'balance_url' => env('SMS_BALANCE_URL', 'https://messaging.kilakona.co.tz/api/v1/vendor/message/balance'),
        'api_key' => env('SMS_API_KEY', ''),
        'secret_key' => env('SMS_SECRET_KEY', ''),
        'sender_id' => env('SMS_SENDER_ID', 'ShulePay'),
        'country_code' => env('SMS_COUNTRY_CODE', '255'),
    ],

    // A school's balance is flagged "low" at or below this many messages.
    'low_balance' => (int) env('SMS_LOW_BALANCE', 100),

    'beem' => [
        'api_key' => env('BEEM_API_KEY', ''),
        'secret_key' => env('BEEM_SECRET_KEY', ''),
        'sender_name' => env('BEEM_SENDER_ID', 'ShulePay'),
        'balance_url' => env('BEEM_BALANCE_URL', 'https://apisms.beem.africa/public/v1/vendors/balance'),
    ],
];
