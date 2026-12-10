<?php

namespace App\Modules\Performance\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * FBK-1 · Reunión 1:1: programada → realizada (con notas compartidas) o cancelada (con motivo). Al cerrarse una
 * reunión de una serie activa se programa la siguiente según la frecuencia de la pareja.
 */
final class OneOnOneMeetingStateMachine extends StateMachine
{
    public const COMPLETE = 'complete';

    public const CANCEL = 'cancel';

    public function transitions(): array
    {
        return [
            'scheduled' => [self::COMPLETE => 'held', self::CANCEL => 'cancelled'],
            'held' => [],
            'cancelled' => [],
        ];
    }
}
