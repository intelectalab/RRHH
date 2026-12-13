<?php

namespace App\Shared\Payroll;

/**
 * WHA-3 · Contrato público para entregar al titular su boleta por un canal externo sin pasar los montos por el chat.
 * Lo implementa el módulo de planilla: abrir el archivo cuenta como vista y descarga del titular (RN-BOL-02) y deja la
 * entrega por ese canal registrada (payslip_deliveries) y el acceso a datos de sueldo (RN-BOL-06).
 */
interface PayslipDelivery
{
    /**
     * Última boleta visible para el titular (publicada o posterior, no anulada) entre sus relaciones.
     *
     * @param  list<string>  $employmentIds
     * @return array{id: string, number: string, period: string}|null
     */
    public function latestFor(array $employmentIds): ?array;

    /**
     * El titular abre la boleta desde el canal: devuelve el PDF y registra la entrega y el acceso.
     *
     * @return array{contents: string, name: string, mime: string}
     */
    public function openFor(string $payslipId, string $userId, string $channel, ?string $ip): array;
}
