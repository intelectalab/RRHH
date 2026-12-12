<?php

namespace App\Shared\Payroll;

/**
 * GAS-6 · Puerto de lectura del asiento contable (misma presentación y exportación que el de la planilla) para los
 * módulos que generan asientos propios (fuente «expense»). El módulo de nómina lo implementa.
 */
interface JournalEntryViews
{
    /** @return array<string, mixed> */
    public function show(string $id): array;
}
