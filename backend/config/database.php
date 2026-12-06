<?php

$postgres = [
    'driver' => 'pgsql',
    'host' => env('DB_HOST', '127.0.0.1'),
    'port' => env('DB_PORT', 5432),
    'database' => env('DB_DATABASE', 'biophlo_dev'),
    'charset' => 'utf8',
    'prefix' => '',
    'prefix_indexes' => true,
    'search_path' => 'biophlo',
    'timezone' => 'UTC',
    'sslmode' => env('DB_SSLMODE', 'verify-full'),
    'sslrootcert' => env('DB_SSLROOTCERT') ?: '/run/secrets/biophlo-db-ca.pem',
    'options' => [PDO::ATTR_PERSISTENT => false],
];

return [
    'default' => 'pgsql',
    'connections' => [
        'pgsql' => [
            ...$postgres,
            'username' => env('DB_USERNAME', 'biophlo_runtime'),
            'password' => env('DB_PASSWORD', ''),
        ],
        'pgsql_migrations' => [
            ...$postgres,
            'username' => env('DB_MIGRATION_USERNAME', 'biophlo_migrator'),
            'password' => env('DB_MIGRATION_PASSWORD', ''),
        ],
    ],
    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],
];
