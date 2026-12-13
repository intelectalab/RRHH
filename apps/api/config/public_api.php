<?php

/*
 * API-2 · API-3 · Portal de desarrolladores y política de versiones de la API pública.
 *
 * RN-API-06 · Un cambio incompatible sale en una versión nueva; la anterior convive hasta su fecha de retiro (sunset)
 * anunciada en el registro de cambios. Mientras convive, cada respuesta de esa versión lleva las cabeceras
 * Deprecation y Sunset (RFC 8594) y un enlace al registro de cambios.
 */
return [
    // Dirección del entorno de pruebas: una organización de demostración (tenants.is_demo) con datos ficticios.
    'sandbox_url' => env('PUBLIC_API_SANDBOX_URL'),

    // API-4 · Envío de webhooks: «http» (real) o «fake» (guarda lo enviado). Sin valor: http en producción, fake en el resto.
    'webhooks_driver' => env('WEBHOOKS_DRIVER'),

    // Días mínimos de convivencia entre el anuncio de retiro de una versión y su retiro.
    'deprecation_notice_days' => (int) env('PUBLIC_API_DEPRECATION_NOTICE_DAYS', 180),

    'versions' => [
        'v1' => ['status' => 'current', 'released_on' => '2026-12-14', 'deprecated_on' => null, 'sunset_on' => null],
    ],

    // Registro de cambios (lo más reciente primero). Los textos están en lang/*/public_api.php (changelog.<clave>).
    'changelog' => [
        ['date' => '2026-12-14', 'version' => 'v1', 'kind' => 'added', 'key' => 'v1_public_api'],
        ['date' => '2026-12-14', 'version' => 'v1', 'kind' => 'added', 'key' => 'v1_webhooks'],
        ['date' => '2026-12-14', 'version' => 'v1', 'kind' => 'added', 'key' => 'v1_mcp'],
    ],
];
