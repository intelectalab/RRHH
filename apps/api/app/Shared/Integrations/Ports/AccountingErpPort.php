<?php

namespace App\Shared\Integrations\Ports;

/**
 * PRV-3 · RN-PRV-08 · Envío de un asiento contable al ERP de la empresa. El proveedor real se conecta por
 * organización después; fuera de producción se usa la implementación falsa. La clave de idempotencia evita
 * que un reintento registre el asiento dos veces en el ERP.
 */
interface AccountingErpPort
{
    /**
     * @param  array<string, mixed>  $entry  cabecera y líneas agrupadas del asiento
     * @return array{accepted: bool, reference: string|null, message: string}
     */
    public function send(array $entry, string $idempotencyKey): array;

    public function providerName(): string;

    public function isFake(): bool;
}
