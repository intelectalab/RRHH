<?php

namespace App\Modules\Careers\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * CAR-4 · Plan de sucesión de una posición crítica: activo → (cese o cambio de posición del titular o de un sucesor,
 * RN-CAR-09) por revisar → (dar por revisado) activo; archivar desde activo o por revisar. Los sucesores se proponen y
 * reevalúan mientras no está archivado.
 */
final class SuccessionPlanStateMachine extends StateMachine
{
    public const UPDATE = 'update';

    public const FLAG_REVIEW = 'flag_review';

    public const MARK_REVIEWED = 'mark_reviewed';

    public const ARCHIVE = 'archive';

    public function transitions(): array
    {
        return [
            'active' => [self::UPDATE => 'active', self::FLAG_REVIEW => 'under_review', self::ARCHIVE => 'archived'],
            'under_review' => [self::UPDATE => 'under_review', self::FLAG_REVIEW => 'under_review', self::MARK_REVIEWED => 'active', self::ARCHIVE => 'archived'],
            'archived' => [],
        ];
    }
}
