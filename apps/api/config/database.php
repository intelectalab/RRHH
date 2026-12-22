<?php

return [
    'default' => env('DB_CONNECTION', 'pgsql'),
    'connections' => [
        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'postgres'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'aynihr'),
            'username' => env('DB_USERNAME', 'ayni'),
            'password' => env('DB_PASSWORD', 'secret'),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            // P-20 · Las horas se guardan y leen en UTC, sin depender de la zona del servidor.
            'timezone' => 'UTC',
            'sslmode' => 'prefer',
        ],
        'testing' => [
            'driver' => 'pgsql',
            'host' => env('DB_TEST_HOST', env('DB_HOST', 'postgres')),
            'port' => env('DB_TEST_PORT', env('DB_PORT', '5432')),
            'database' => env('DB_TEST_DATABASE', 'aynihr_test'),
            'username' => env('DB_TEST_USERNAME', env('DB_USERNAME', 'ayni')),
            'password' => env('DB_TEST_PASSWORD', env('DB_PASSWORD', 'secret')),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            // P-20 · Las horas se guardan y leen en UTC, sin depender de la zona del servidor.
            'timezone' => 'UTC',
            'sslmode' => 'prefer',
        ],
    ],
    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],
    'redis' => [
        'client' => env('REDIS_CLIENT', 'phpredis'),
        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', 'aynihr_database_'),
        ],
        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', 'redis'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ],
        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', 'redis'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
        ],
    ],
];
