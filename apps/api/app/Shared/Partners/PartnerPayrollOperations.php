<?php

namespace App\Shared\Partners;

/**
 * EST-3 · Lo que un estudio contable puede pedirle a la planilla de una organización cliente, siempre dentro del
 * contexto de esa organización y con la cuenta delegada de la persona del estudio. Lo implementa el módulo de
 * planilla; el módulo del estudio no conoce sus clases.
 */
interface PartnerPayrollOperations
{
    /**
     * Estado de la planilla por grupo: último periodo regular, su estado y sus fechas (sin montos, RN-EST-05).
     *
     * @return list<array{payroll_group_id: string, group_name: string, legal_entity_id: string, period_id: string|null, period: string|null, status: string|null, starts_on: string|null, ends_on: string|null, payment_date: string|null}>
     */
    public function overview(): array;

    /**
     * Abre el periodo regular mensual del mes (AAAA-MM) en cada grupo mensual activo que aún no lo tenga.
     *
     * @return array{done: int, skipped: int, messages: list<string>}
     */
    public function openMonth(string $month, string $userId): array;

    /**
     * Calcula el periodo regular del mes en cada grupo donde esté abierto o con incidencias cerradas.
     *
     * @return array{done: int, skipped: int, messages: list<string>}
     */
    public function calculateMonth(string $month, string $userId): array;

    /**
     * Genera los archivos de declaración mensuales del paquete de país para cada empresa con planilla cerrada del mes.
     *
     * @return array{done: int, skipped: int, messages: list<string>}
     */
    public function generateMonthFiles(string $month, string $userId): array;
}
