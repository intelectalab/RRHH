<?php

namespace App\Modules\Offboarding\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * OFF-2 · Plantilla de salida: borrador → publicada (activa) → retirada; una retirada puede volver a publicarse.
 * Solo una plantilla publicada se usa al iniciar un proceso.
 */
final class OffboardingTemplateStateMachine extends StateMachine
{
    public const PUBLISH = 'publish';

    public const RETIRE = 'retire';

    public function transitions(): array
    {
        return [
            'draft' => [self::PUBLISH => 'active'],
            'active' => [self::RETIRE => 'inactive'],
            'inactive' => [self::PUBLISH => 'active'],
        ];
    }
}
