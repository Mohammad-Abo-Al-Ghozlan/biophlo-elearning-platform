<?php

$environment = env('APP_ENV', 'production');

return [
    'name' => env('APP_NAME', 'Biophlo API'),
    'env' => $environment,
    'debug' => in_array($environment, ['local', 'testing'], true) && (bool) env('APP_DEBUG', false),
    'url' => env('APP_URL', in_array($environment, ['local', 'testing'], true) ? 'http://127.0.0.1:8000' : 'https://biophlo.example.test'),
    'timezone' => 'UTC',
    'locale' => 'en',
    'fallback_locale' => 'en',
    'faker_locale' => 'en_US',
    'cipher' => 'AES-256-CBC',
    'key' => env('APP_KEY'),
    'previous_keys' => [],
    'maintenance' => ['driver' => 'file'],
];
