<?php

namespace App\Modules\Communications\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * CIN-1 · Ciclo de una publicación:
 *  - borrador → (enviar) en revisión → (aprobar) publicada o programada / (devolver) borrador  (RN-CIN-05)
 *  - borrador → (publicar) publicada o programada, para quien tiene el permiso de publicar y no requiere revisión
 *  - programada → (liberar, al llegar su fecha) publicada
 *  - publicada → (archivar, a mano o al vencer) archivada; (revisar) crea una versión nueva sin cambiar esta (RN-CIN-06)
 * Al aprobar o publicar, el destino «publicada» pasa a «programada» si la fecha de publicación es futura.
 */
final class PostStateMachine extends StateMachine
{
    public const UPDATE = 'update';

    public const SUBMIT = 'submit';

    public const APPROVE = 'approve';

    public const RETURN = 'return';

    public const PUBLISH = 'publish';

    public const RELEASE = 'release';

    public const ARCHIVE = 'archive';

    public const REVISE = 'revise';

    public const READ = 'read';

    public const ACKNOWLEDGE = 'acknowledge';

    public function transitions(): array
    {
        return [
            'draft' => [self::UPDATE => 'draft', self::SUBMIT => 'in_review', self::PUBLISH => 'published', self::ARCHIVE => 'archived'],
            'in_review' => [self::APPROVE => 'published', self::RETURN => 'draft', self::ARCHIVE => 'archived'],
            'scheduled' => [self::UPDATE => 'scheduled', self::RELEASE => 'published', self::ARCHIVE => 'archived'],
            'published' => [self::ARCHIVE => 'archived', self::REVISE => 'published', self::READ => 'published', self::ACKNOWLEDGE => 'published'],
            'archived' => [],
        ];
    }
}
