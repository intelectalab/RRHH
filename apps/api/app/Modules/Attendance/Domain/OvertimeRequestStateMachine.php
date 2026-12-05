<?php

namespace App\Modules\Attendance\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-17 · BHO-1 · Horas extra: solicitadas (pending) antes o después de trabajarlas; el jefe las aprueba (indica
 * si se pagan o se compensan) o las rechaza con motivo; quien las pidió puede cancelarlas mientras estén pendientes
 * o, si fueron autorizadas antes de trabajarse, mientras el día no haya llegado.
 */
final class OvertimeRequestStateMachine extends StateMachine
{
    public const APPROVE = 'approve';

    public const REJECT = 'reject';

    public const CANCEL = 'cancel';

    public function transitions(): array
    {
        return [
            'pending' => [self::APPROVE => 'approved', self::REJECT => 'rejected', self::CANCEL => 'cancelled'],
            'approved' => [self::CANCEL => 'cancelled'],
            'rejected' => [],
            'cancelled' => [],
        ];
    }
}
