<?php

namespace App\Modules\Payroll\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-22 · Adelanto: solicitado → aprobado → pagado (su descuento queda como incidencia del periodo indicado) →
 * descontado al cerrar ese periodo (RN-PRE-02). Rechazar desde solicitado; cancelar antes del pago.
 */
final class SalaryAdvanceStateMachine extends StateMachine
{
    public function transitions(): array
    {
        return [
            'requested' => ['approve' => 'approved', 'reject' => 'rejected', 'cancel' => 'cancelled'],
            'approved' => ['pay' => 'paid', 'cancel' => 'cancelled'],
            'paid' => ['deduct' => 'deducted'],
            'rejected' => [],
            'cancelled' => [],
            'deducted' => [],
        ];
    }
}
