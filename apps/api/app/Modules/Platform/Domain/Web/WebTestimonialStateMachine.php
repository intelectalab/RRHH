<?php

namespace App\Modules\Platform\Domain\Web;

use App\Shared\StateMachine\StateMachine;

/**
 * WEB-13 · Prueba social (testimonio, logo o cifra): borrador → publicado → archivado, y un archivado se puede volver
 * a publicar. Publicar exige el permiso del cliente confirmado (RN-WEB-12); esa condición la valida el caso de uso.
 */
final class WebTestimonialStateMachine extends StateMachine
{
    public const PUBLISH = 'publish';

    public const ARCHIVE = 'archive';

    public function transitions(): array
    {
        return [
            'draft' => [self::PUBLISH => 'published', self::ARCHIVE => 'archived'],
            'published' => [self::ARCHIVE => 'archived'],
            'archived' => [self::PUBLISH => 'published'],
        ];
    }
}
