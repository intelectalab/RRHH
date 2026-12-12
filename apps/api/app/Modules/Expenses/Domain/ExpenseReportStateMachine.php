<?php

namespace App\Modules\Expenses\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-32 · Informe de gastos: borrador → enviado (jefe) → en revisión de finanzas → aprobado → pagado, con observación
 * (devuelve al titular) y rechazo. Un informe pagado no se modifica (RN-GAS-10).
 */
final class ExpenseReportStateMachine extends StateMachine
{
    public const SUBMIT = 'submit';

    public const APPROVE = 'approve';

    public const FINANCE_APPROVE = 'finance_approve';

    public const OBSERVE = 'observe';

    public const REJECT = 'reject';

    public const PAY = 'pay';

    public const CANCEL = 'cancel';

    public function transitions(): array
    {
        return [
            'draft' => [self::SUBMIT => 'submitted', self::CANCEL => 'cancelled'],
            'observed' => [self::SUBMIT => 'submitted', self::CANCEL => 'cancelled'],
            'submitted' => [self::APPROVE => 'manager_approved', self::OBSERVE => 'observed', self::REJECT => 'rejected'],
            'manager_approved' => [self::FINANCE_APPROVE => 'finance_approved', self::OBSERVE => 'observed', self::REJECT => 'rejected'],
            'finance_approved' => [self::PAY => 'paid'],
            'paid' => [],
            'rejected' => [],
            'cancelled' => [],
        ];
    }
}
