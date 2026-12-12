<?php

namespace App\Shared\Partners;

/**
 * EST-5 · Con un estudio contable vinculado, el periodo de planilla no se cierra sin la aprobación registrada de la
 * empresa cliente (parámetro estudio.aprobacion_cliente_obligatoria). Lo implementa el módulo del estudio y lo
 * consulta la planilla al cerrar.
 */
interface ClientApprovalGate
{
    /** true si el cierre del periodo debe esperar la aprobación de la empresa cliente. */
    public function blocksClose(string $payrollPeriodId): bool;
}
