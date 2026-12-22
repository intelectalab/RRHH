<?php

namespace App\Shared\Messaging;

/**
 * NOT-5 · Mensaje ya redactado que el adaptador entrega al proveedor. `reference` es la clave
 * de idempotencia de la entrega: un proveedor que la admite no envía dos veces el mismo mensaje.
 */
final class OutboundMessage
{
    /**
     * @param  array<string, string>  $templateValues  valor de cada variable de la plantilla
     * @param  list<string>  $templateOrder  variables en el orden en que aparecen en el texto aprobado
     */
    public function __construct(
        public readonly string $channel,
        public readonly string $to,
        public readonly string $body,
        public readonly string $reference,
        public readonly ?string $providerTemplateRef = null,
        public readonly ?string $templateCode = null,
        public readonly array $templateValues = [],
        public readonly array $templateOrder = [],
    ) {}
}
