<?php

namespace App\Shared\Integrations\Ports;

/**
 * PRE-5 · Desembolso a una billetera digital (adelantos y pagos menores). El dominio nunca llama al proveedor: el
 * pago sale por outbox y un suscriptor invoca este puerto con una clave de idempotencia (RN-PRE-09), de modo que
 * repetir la llamada no paga dos veces. En desarrollo y pruebas responde la implementación falsa.
 */
interface WalletPayoutPort
{
    /**
     * Ordena el pago. «confirmed»: el dinero llegó; «rejected»: el proveedor lo rechazó (con motivo); «pending»: se
     * confirma después (se concilia con status()).
     *
     * @return array{status: 'confirmed'|'rejected'|'pending', external_id: string, reason: string|null}
     */
    public function pay(string $idempotencyKey, string $walletAccount, string $amount, string $currency, string $description): array;

    /**
     * Estado de un pago ya ordenado, para conciliar los que quedaron pendientes.
     *
     * @return array{status: 'confirmed'|'rejected'|'pending', external_id: string, reason: string|null}
     */
    public function status(string $externalId): array;

    public function providerName(): string;

    public function isFake(): bool;
}
