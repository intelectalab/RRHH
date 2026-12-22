<?php

namespace App\Shared\Integrations\Ports;

/**
 * WHA-1 · Para proveedores que envían todo en un sobre propio (Meta): separa los mensajes entrantes, los avisos de
 * entrega y las decisiones sobre plantillas. Un proveedor sin sobre no lo implementa.
 */
interface WebhookEnvelope
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     messages: list<array<string, mixed>>,
     *     statuses: list<array{id: string, status: string, error: string|null}>,
     *     templates: list<array{ref: string, status: string, reason: string|null}>
     * }
     */
    public function open(array $payload): array;
}
