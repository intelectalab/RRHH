<?php

namespace App\Modules\Benefits\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * BNF-1 · Beneficio del catálogo y ventana de inscripción: activo ↔ archivado. Archivar no borra el historial: las
 * inscripciones vigentes siguen hasta su fin, pero el beneficio deja de ofrecerse.
 */
final class BenefitStateMachine extends StateMachine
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
