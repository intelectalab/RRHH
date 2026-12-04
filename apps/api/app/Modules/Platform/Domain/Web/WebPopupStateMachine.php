<?php

namespace App\Modules\Platform\Domain\Web;

use App\Shared\StateMachine\StateMachine;

/**
 * WEB-11 · Popup del sitio: activo ⇄ pausado, y archivado desde cualquiera de los dos (ya no se muestra ni se edita).
 */
final class WebPopupStateMachine extends StateMachine
{
    public const PAUSE = 'pause';

    public const ACTIVATE = 'activate';

    public const ARCHIVE = 'archive';

    public function transitions(): array
    {
        return [
            'active' => [self::PAUSE => 'paused', self::ARCHIVE => 'archived'],
            'paused' => [self::ACTIVATE => 'active', self::ARCHIVE => 'archived'],
        ];
    }
}
