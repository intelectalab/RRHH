<?php

namespace App\Shared\Integrations\Ports;

/**
 * ATS-2 · Bolsas de empleo externas. Publicar una oferta devuelve la referencia del proveedor y retirarla la quita de
 * la bolsa. El dominio no llama a la bolsa: la orden sale por outbox y un suscriptor invoca este puerto. En desarrollo
 * y pruebas responde la implementación falsa.
 */
interface JobBoardPort
{
    /**
     * Bolsas que la integración conoce, para elegir dónde publicar.
     *
     * @return array<string, string> código => nombre
     */
    public function boards(): array;

    /**
     * @param  array{title: string, description: string, location: string|null, modality: string|null, url: string, expires_at: string|null}  $posting
     * @return string referencia de la oferta en la bolsa
     */
    public function publish(string $boardCode, string $idempotencyKey, array $posting): string;

    public function withdraw(string $boardCode, string $externalReference): void;

    public function providerName(): string;

    public function isFake(): bool;
}
