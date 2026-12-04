<?php

return [
    'default' => env('APP_ENV') === 'testing' ? env('CACHE_STORE', 'array') : 'database',
    'stores' => [
        'array' => ['driver' => 'array', 'serialize' => false],
        'database' => [
            'driver' => 'database',
            'connection' => 'pgsql',
            'table' => 'biophlo.cache',
            'lock_connection' => 'pgsql',
            'lock_table' => 'biophlo.cache_locks',
        ],
    ],
    'prefix' => 'biophlo-cache-',
];
