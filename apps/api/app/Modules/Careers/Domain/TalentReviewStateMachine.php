<?php

namespace App\Modules\Careers\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * CAR-6 · CAR-7 · Sesión de revisión de talento: borrador → (iniciar) en sesión → (cerrar, con la foto de los datos)
 * cerrada. Se ubica en la 9-box en borrador o en sesión; los acuerdos se registran en sesión. Cerrada no cambia.
 */
final class TalentReviewStateMachine extends StateMachine
{
    public const UPDATE = 'update';

    public const START = 'start';

    public const PLACE = 'place';

    public const AGREE = 'agree';

    public const CLOSE = 'close';

    public function transitions(): array
    {
        return [
            'draft' => [self::UPDATE => 'draft', self::PLACE => 'draft', self::START => 'in_session'],
            'in_session' => [self::UPDATE => 'in_session', self::PLACE => 'in_session', self::AGREE => 'in_session', self::CLOSE => 'closed'],
            'closed' => [],
        ];
    }
}
