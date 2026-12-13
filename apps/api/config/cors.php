<?php

/*
 * QA-12 · CORS. La aplicación web y el sitio comercial llaman a la API por su propio origen (proxy de Next.js), así
 * que por defecto ningún otro origen puede leer respuestas desde un navegador. Si una integración necesita llamar
 * desde otro dominio, se lista en CORS_ALLOWED_ORIGINS (separados por comas); nunca con credenciales de sesión.
 */
$origins = array_values(array_filter(array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', '')))));

return [
    'paths' => ['api/*'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => $origins,
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Accept', 'Accept-Language', 'Authorization', 'Content-Type', 'Idempotency-Key', 'X-Request-Id'],
    'exposed_headers' => ['X-Request-Id', 'Retry-After'],
    'max_age' => 600,
    'supports_credentials' => false,
];
