<?php

namespace App\Modules\Attendance\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-14 · ASI-9 · Regularización de una marca: solicitada (pending), aprobada, rechazada o cancelada.
 * Aprobar inserta la marca correctiva enlazada a la original (RN-ASI-01); la original no cambia.
 */
final class CorrectionRequestStateMachine extends StateMachine
{
    public const APPROVE = 'approve';

    public const REJECT = 'reject';

    public const CANCEL = 'cancel';

    public function transitions(): array
    {
        return [
            'pending' => [self::APPROVE => 'approved', self::REJECT => 'rejected', self::CANCEL => 'cancelled'],
            'approved' => [],
            'rejected' => [],
            'cancelled' => [],
        ];
    }
}
