<?php

namespace App\Modules\Careers\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * CAR-2 · Ruta de carrera: activa ↔ archivada. Una ruta archivada no se muestra al colaborador ni se edita.
 */
final class CareerPathStateMachine extends StateMachine
{
    public const UPDATE = 'update';

    public const ARCHIVE = 'archive';

    public const RESTORE = 'restore';

    public function transitions(): array
    {
        return [
            'active' => [self::UPDATE => 'active', self::ARCHIVE => 'archived'],
            'archived' => [self::RESTORE => 'active'],
        ];
    }
}
