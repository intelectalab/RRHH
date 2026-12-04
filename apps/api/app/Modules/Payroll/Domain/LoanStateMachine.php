<?php

namespace App\Modules\Payroll\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-21 · Préstamo: solicitado → aprobado → desembolsado (genera el cronograma) → en pago (primera cuota
 * descontada) → pagado al llegar a saldo cero. Refinanciar cierra el cronograma y crea otro préstamo enlazado
 * (RN-PRE-08); el pago anticipado lo deja pagado con registro. Rechazar y cancelar solo antes del desembolso.
 */
final class LoanStateMachine extends StateMachine
{
    public function transitions(): array
    {
        return [
            'requested' => ['approve' => 'approved', 'reject' => 'rejected', 'cancel' => 'cancelled'],
            'approved' => ['disburse' => 'disbursed', 'cancel' => 'cancelled'],
            'disbursed' => ['start' => 'active', 'refinance' => 'refinanced', 'prepay' => 'paid', 'settle' => 'settled_on_termination'],
            'active' => ['refinance' => 'refinanced', 'prepay' => 'paid', 'pay_off' => 'paid', 'settle' => 'settled_on_termination'],
            'rejected' => [],
            'cancelled' => [],
            'paid' => [],
            'refinanced' => [],
            'settled_on_termination' => [],
        ];
    }
}
