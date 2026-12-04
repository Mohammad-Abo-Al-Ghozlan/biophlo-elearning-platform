<?php

$local = in_array(env('APP_ENV', 'production'), ['local', 'testing'], true);

return [
    'driver' => env('APP_ENV') === 'testing' ? env('SESSION_DRIVER', 'array') : 'biophlo-database',
    'lifetime' => 120,
    'expire_on_close' => false,
    'encrypt' => true,
    'connection' => 'pgsql',
    'table' => 'biophlo.sessions',
    'lottery' => [2, 100],
    'cookie' => 'biophlo_session',
    'path' => '/',
    'domain' => null,
    'secure' => ! $local || (bool) env('SESSION_SECURE_COOKIE', false),
    'http_only' => true,
    'same_site' => 'lax',
    'partitioned' => false,
];
