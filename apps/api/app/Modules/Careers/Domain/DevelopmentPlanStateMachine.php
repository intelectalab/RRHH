<?php

namespace App\Modules\Careers\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * CAR-1 · Plan de desarrollo: borrador → (activar, con la conformidad del colaborador) activo → (completar) completado;
 * cancelar desde borrador o activo. Registrar avance de una acción no cambia el estado del plan.
 */
final class DevelopmentPlanStateMachine extends StateMachine
{
    public const ACTIVATE = 'activate';

    public const COMPLETE = 'complete';

    public const CANCEL = 'cancel';

    public const AGREE = 'agree';

    public const ADD_ACTION = 'add_action';

    public function transitions(): array
    {
        return [
            'draft' => [self::AGREE => 'draft', self::ADD_ACTION => 'draft', self::ACTIVATE => 'active', self::CANCEL => 'cancelled'],
            'active' => [self::ADD_ACTION => 'active', self::COMPLETE => 'completed', self::CANCEL => 'cancelled'],
            'completed' => [],
            'cancelled' => [],
        ];
    }
}
