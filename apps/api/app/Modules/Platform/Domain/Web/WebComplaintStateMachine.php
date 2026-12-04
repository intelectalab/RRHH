<?php

namespace App\Modules\Platform\Domain\Web;

use App\Shared\StateMachine\StateMachine;

/**
 * WEB-12 · Hoja del libro de reclamaciones: recibida → en revisión → respondida → cerrada. Se puede responder sin
 * pasar por revisión; una hoja cerrada no cambia más (el libro conserva todas las hojas).
 */
final class WebComplaintStateMachine extends StateMachine
{
    public const REVIEW = 'review';

    public const ANSWER = 'answer';

    public const CLOSE = 'close';

    public function transitions(): array
    {
        return [
            'received' => [self::REVIEW => 'in_review', self::ANSWER => 'answered'],
            'in_review' => [self::ANSWER => 'answered'],
            'answered' => [self::CLOSE => 'closed'],
        ];
    }
}
