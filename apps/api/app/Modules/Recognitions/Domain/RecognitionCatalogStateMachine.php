<?php

namespace App\Modules\Recognitions\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * REC-1 · Valor de la empresa o insignia: activo ↔ inactivo. Desactivar no borra el historial: los reconocimientos
 * ya dados conservan su valor e insignia; solo deja de ofrecerse al reconocer.
 */
final class RecognitionCatalogStateMachine extends StateMachine
{
    public const UPDATE = 'update';

    public const DEACTIVATE = 'deactivate';

    public const ACTIVATE = 'activate';

    public function transitions(): array
    {
        return [
            'active' => [self::UPDATE => 'active', self::DEACTIVATE => 'inactive'],
            'inactive' => [self::UPDATE => 'inactive', self::ACTIVATE => 'active'],
        ];
    }
}
