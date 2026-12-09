<?php

namespace App\Modules\Performance\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-27 · Objetivo: borrador → (enviar) en aprobación → (aprobar) activo ↔ en riesgo → cerrado; devolver regresa a
 * borrador; modificar la meta o el peso de uno aprobado lo vuelve a aprobación (RN-OKR-04); cancelar desde cualquier
 * estado abierto. Registrar avance no cambia de estado salvo que saca de «en riesgo» (actualizar_avance).
 */
final class ObjectiveStateMachine extends StateMachine
{
    public const SUBMIT = 'submit';

    public const APPROVE = 'approve';

    public const RETURN = 'return';

    public const CHECK_IN = 'check_in';

    public const MARK_AT_RISK = 'mark_at_risk';

    public const CHANGE_TARGET = 'change_target';

    public const CLOSE = 'close';

    public const CANCEL = 'cancel';

    public function transitions(): array
    {
        return [
            'draft' => [self::SUBMIT => 'pending_approval', self::CANCEL => 'cancelled'],
            'pending_approval' => [self::APPROVE => 'active', self::RETURN => 'draft', self::CANCEL => 'cancelled'],
            'active' => [self::CHECK_IN => 'active', self::MARK_AT_RISK => 'at_risk', self::CHANGE_TARGET => 'pending_approval', self::CLOSE => 'closed', self::CANCEL => 'cancelled'],
            'at_risk' => [self::CHECK_IN => 'active', self::CHANGE_TARGET => 'pending_approval', self::CLOSE => 'closed', self::CANCEL => 'cancelled'],
            'closed' => [],
            'cancelled' => [],
        ];
    }
}
