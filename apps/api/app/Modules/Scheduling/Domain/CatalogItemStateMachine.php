<?php

namespace App\Modules\Scheduling\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * TUR-1 · TUR-3 · TUR-5 · Horarios, turnos y patrones: activo ↔ archivado. Un elemento archivado no se ofrece
 * para nuevas asignaciones; lo ya asignado o planificado no cambia.
 */
final class CatalogItemStateMachine extends StateMachine
{
    public const ARCHIVE = 'archive';

    public const RESTORE = 'restore';

    public function transitions(): array
    {
        return [
            'active' => [self::ARCHIVE => 'archived'],
            'archived' => [self::RESTORE => 'active'],
        ];
    }
}
