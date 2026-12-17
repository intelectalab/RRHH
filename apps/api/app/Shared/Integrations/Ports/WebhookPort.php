<?php

namespace App\Shared\Integrations\Ports;

/**
 * API-4 · Envío de un webhook a la dirección de un tercero. El dominio arma el cuerpo y la firma; el adaptador solo
 * hace el POST con un tiempo máximo y devuelve el resultado (nunca lanza por un error del receptor).
 */
interface WebhookPort
{
    /**
     * @param  array<string, string>  $headers
     * @return array{status: int|null, body: string, duration_ms: int, error: string|null}
     */
    public function post(string $url, string $body, array $headers, int $timeoutSeconds): array;

    public function providerName(): string;

    public function isFake(): bool;
}
