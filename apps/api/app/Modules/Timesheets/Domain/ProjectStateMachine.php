<?php

namespace App\Modules\Timesheets\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * TSH-1 · Proyecto: planificado → activo ↔ en pausa → cerrado. Solo un proyecto activo admite imputaciones; uno
 * cerrado ya no admite nuevas (lo imputado se conserva).
 */
final class ProjectStateMachine extends StateMachine
{
    public const ACTIVATE = 'activate';

    public const HOLD = 'hold';

    public const CLOSE = 'close';

    public function transitions(): array
    {
        return [
            'planned' => [self::ACTIVATE => 'active', self::CLOSE => 'closed'],
            'active' => [self::HOLD => 'on_hold', self::CLOSE => 'closed'],
            'on_hold' => [self::ACTIVATE => 'active', self::CLOSE => 'closed'],
            'closed' => [],
        ];
    }
}
