<?php

namespace App\Modules\Learning\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-28 · Inscripción a un curso: no iniciado → en progreso → completado; vencer (fecha límite superada) y completar
 * fuera de plazo; cancelar (manual o al cesar, RN-LMS-07). Además, «failed» cuando se agotan los intentos sin aprobar
 * (RN-LMS-01) y «reset» con learning.enrollments.reset para darle nuevos intentos.
 */
final class EnrollmentStateMachine extends StateMachine
{
    public const START = 'start';

    public const COMPLETE = 'complete';

    public const EXPIRE = 'expire';

    public const FAIL = 'fail';

    public const RESET = 'reset';

    public const CANCEL = 'cancel';

    public const OPEN = ['not_started', 'in_progress', 'overdue'];

    public function transitions(): array
    {
        return [
            'not_started' => [self::START => 'in_progress', self::EXPIRE => 'overdue', self::CANCEL => 'cancelled'],
            'in_progress' => [self::COMPLETE => 'completed', self::EXPIRE => 'overdue', self::FAIL => 'failed', self::CANCEL => 'cancelled'],
            'overdue' => [self::COMPLETE => 'completed', self::FAIL => 'failed', self::CANCEL => 'cancelled'],
            'failed' => [self::RESET => 'in_progress', self::CANCEL => 'cancelled'],
            'completed' => [],
            'cancelled' => [],
        ];
    }
}
