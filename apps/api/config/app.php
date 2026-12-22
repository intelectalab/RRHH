<?php

return [
    'name' => env('APP_NAME', 'GestiaHR'),
    'env' => env('APP_ENV', 'production'),
    'debug' => (bool) env('APP_DEBUG', false),
    'url' => env('APP_URL', 'http://localhost'),
    'timezone' => 'UTC',

    /*
     * P-01 · Zona de las fechas laborales cuando no hay organización activa (consola y tareas globales).
     * Cada organización usa la suya (tenants.timezone).
     */
    'labor_timezone' => env('LABOR_TIMEZONE', 'America/Lima'),

    /* P-01 · P-19 · Las tareas diarias se programan en hora local: 00:10 es medianoche en Perú, no las 19:10. */
    'schedule_timezone' => env('SCHEDULE_TIMEZONE', 'America/Lima'),
    'locale' => 'es',
    'fallback_locale' => 'es',
    'faker_locale' => 'es_PE',
    'cipher' => 'AES-256-CBC',
    'key' => env('APP_KEY'),
    'previous_keys' => [
        ...array_filter(
            explode(',', (string) env('APP_PREVIOUS_KEYS', ''))
        ),
    ],
    'maintenance' => [
        'driver' => 'file',
    ],
];
