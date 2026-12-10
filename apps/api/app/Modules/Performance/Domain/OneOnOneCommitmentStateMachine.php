<?php

namespace App\Modules\Performance\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * FBK-2 · Compromiso de un 1:1: abierto → cumplido o descartado. Mientras está abierto se arrastra a la agenda de la
 * siguiente reunión de la serie (RN-FBK-03).
 */
final class OneOnOneCommitmentStateMachine extends StateMachine
{
    public const COMPLETE = 'complete';

    public const DROP = 'drop';

    public function transitions(): array
    {
        return [
            'open' => [self::COMPLETE => 'done', self::DROP => 'dropped'],
            'done' => [],
            'dropped' => [],
        ];
    }
}
