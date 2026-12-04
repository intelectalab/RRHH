<?php

namespace App\Modules\Platform\Domain\Web;

use App\Shared\StateMachine\StateMachine;

/**
 * WEB-8 · Comentario de un artículo: llega pendiente y solo se publica cuando la consola lo aprueba. Uno aprobado
 * se puede retirar (rechazar) y uno rechazado, aprobar después de revisarlo otra vez.
 */
final class WebCommentStateMachine extends StateMachine
{
    public const APPROVE = 'approve';

    public const REJECT = 'reject';

    public function transitions(): array
    {
        return [
            'pending' => [self::APPROVE => 'approved', self::REJECT => 'rejected'],
            'approved' => [self::REJECT => 'rejected'],
            'rejected' => [self::APPROVE => 'approved'],
        ];
    }
}
