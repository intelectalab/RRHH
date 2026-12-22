<?php

namespace App\Shared\Messaging;

/** NOT-5 · Avisos del proveedor sobre mensajes ya enviados y plantillas en aprobación. */
interface ProviderUpdates
{
    /**
     * @param  list<array{id: string, status: string, error: string|null}>  $statuses
     * @param  list<array{ref: string, status: string, reason: string|null}>  $templates
     */
    public function apply(array $statuses, array $templates): void;
}
