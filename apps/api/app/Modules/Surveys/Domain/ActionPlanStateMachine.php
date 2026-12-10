<?php

namespace App\Modules\Surveys\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ENC-7 · Plan de acción: borrador → activo → completado; se puede cancelar con motivo mientras no se complete.
 */
final class ActionPlanStateMachine extends StateMachine
{
    public const ACTIVATE = 'activate';

    public const COMPLETE = 'complete';

    public const CANCEL = 'cancel';

    public function transitions(): array
    {
        return [
            'draft' => [self::ACTIVATE => 'active', self::CANCEL => 'cancelled'],
            'active' => [self::COMPLETE => 'completed', self::CANCEL => 'cancelled'],
            'completed' => [],
            'cancelled' => [],
        ];
    }
}
