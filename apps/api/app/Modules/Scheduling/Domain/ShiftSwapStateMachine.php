<?php

namespace App\Modules\Scheduling\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * TUR-6 · Intercambio de turno entre compañeros.
 *  pending → accept (el compañero acepta: entra al flujo de aprobación del jefe) → accepted
 *  pending → decline (el compañero no acepta) → rejected
 *  accepted → approve (decisión final del flujo: se intercambian ambos turnos) → approved
 *  accepted → reject (el flujo lo rechaza) → rejected
 *  pending | accepted → cancel (quien lo pidió lo retira) → cancelled
 */
final class ShiftSwapStateMachine extends StateMachine
{
    public const ACCEPT = 'accept';

    public const DECLINE = 'decline';

    public const APPROVE = 'approve';

    public const REJECT = 'reject';

    public const CANCEL = 'cancel';

    public function transitions(): array
    {
        return [
            'pending' => [self::ACCEPT => 'accepted', self::DECLINE => 'rejected', self::CANCEL => 'cancelled'],
            'accepted' => [self::APPROVE => 'approved', self::REJECT => 'rejected', self::CANCEL => 'cancelled'],
        ];
    }
}
