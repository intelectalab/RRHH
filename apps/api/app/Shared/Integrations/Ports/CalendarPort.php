<?php

namespace App\Shared\Integrations\Ports;

/**
 * ENT-1 · Calendario externo de los entrevistadores (Google, Microsoft). Agendar, mover o cancelar una entrevista sale
 * por outbox y un suscriptor invoca este puerto; el dominio nunca llama al proveedor. Sin proveedor conectado, la
 * invitación igual llega por correo con su archivo de calendario (.ics). En desarrollo y pruebas responde la
 * implementación falsa.
 */
interface CalendarPort
{
    /**
     * Crea o actualiza el evento (idempotente por clave) y devuelve su referencia en el proveedor.
     *
     * @param  array{title: string, starts_at: string, ends_at: string, location: string|null, meeting_url: string|null, attendees: list<string>}  $event
     */
    public function upsertEvent(string $idempotencyKey, array $event, ?string $externalReference): string;

    public function cancelEvent(string $externalReference): void;

    public function providerName(): string;

    public function isFake(): bool;
}
