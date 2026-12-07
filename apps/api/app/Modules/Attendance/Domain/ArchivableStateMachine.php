<?php

namespace App\Modules\Attendance\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ASI-3 · ASI-5 · Geocercas y cuadrillas: activa ↔ archivada. Una geocerca archivada no valida marcas nuevas y una
 * cuadrilla archivada no admite marcas de su supervisor; lo ya marcado no cambia.
 */
final class ArchivableStateMachine extends StateMachine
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
