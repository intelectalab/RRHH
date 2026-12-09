<?php

namespace App\Modules\Careers\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * CAR-6 · Cuestionario de potencial: activo → archivado. Un cuestionario ya usado en una valoración no se edita, para
 * que cada ubicación conserve los criterios con que se hizo.
 */
final class PotentialQuestionnaireStateMachine extends StateMachine
{
    public const UPDATE = 'update';

    public const ARCHIVE = 'archive';

    public function transitions(): array
    {
        return [
            'active' => [self::UPDATE => 'active', self::ARCHIVE => 'archived'],
            'archived' => [],
        ];
    }
}
