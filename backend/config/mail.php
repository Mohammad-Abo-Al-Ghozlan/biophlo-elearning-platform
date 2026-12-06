<?php

$local = in_array(env('APP_ENV', 'production'), ['local', 'testing'], true);

return [
    'delivery' => [
        'enabled' => (bool) env('BIOPHLO_MAIL_ENABLED', false),
        'key' => env('RESEND_API_KEY', ''),
        'webhook_secret' => env('RESEND_WEBHOOK_SECRET', ''),
    ],
    'default' => env('MAIL_MAILER', $local ? 'array' : 'smtp'),
    'mailers' => [
        'array' => ['transport' => 'array'],
        'smtp' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'host' => env('MAIL_HOST', '127.0.0.1'),
            'port' => env('MAIL_PORT', 1025),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            'timeout' => 10,
        ],
    ],
    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'no-reply@biophlo.example.test'),
        'name' => env('APP_NAME', 'Biophlo API'),
    ],
];
