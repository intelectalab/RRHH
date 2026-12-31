<?php

return [
    'default' => env('CACHE_STORE', 'redis'),
    'stores' => [
        'array' => [
            'driver' => 'array',
            'serialize' => false,
        ],
        'redis' => [
            'driver' => 'redis',
            'connection' => 'cache',
        ],
    ],
    'prefix' => env('CACHE_PREFIX', 'aynihr_cache_'),
    // La caché guarda solo textos, números y arreglos: ningún objeto se reconstruye al leerla.
    'serializable_classes' => false,
];
