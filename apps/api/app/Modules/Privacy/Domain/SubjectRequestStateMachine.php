<?php

namespace App\Modules\Privacy\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-39 · PRI-2 · Solicitud de derechos sobre datos personales (acceso, rectificación, cancelación, oposición,
 * portabilidad, información): recibida → (verificación de identidad) → en atención → atendida o denegada → cerrada.
 * El formulario público entra directamente en verificación de identidad.
 */
final class SubjectRequestStateMachine extends StateMachine
{
    public const VERIFY_IDENTITY = 'verify_identity';

    public const ADMIT = 'admit';

    public const RESOLVE = 'resolve';

    public const REJECT = 'reject';

    public const CLOSE = 'close';

    public const UPDATE = 'update';

    public const EXPORT = 'export';

    public function transitions(): array
    {
        return [
            'received' => [self::VERIFY_IDENTITY => 'verifying_identity', self::ADMIT => 'in_progress', self::UPDATE => 'received'],
            'verifying_identity' => [self::ADMIT => 'in_progress', self::REJECT => 'rejected', self::UPDATE => 'verifying_identity'],
            'in_progress' => [self::RESOLVE => 'answered', self::REJECT => 'rejected', self::UPDATE => 'in_progress', self::EXPORT => 'in_progress'],
            'answered' => [self::CLOSE => 'closed'],
            'rejected' => [self::CLOSE => 'closed'],
        ];
    }
}
