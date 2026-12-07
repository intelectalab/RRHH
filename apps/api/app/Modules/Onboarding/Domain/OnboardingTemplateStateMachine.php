<?php

namespace App\Modules\Onboarding\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ONB-3 · Plantilla de onboarding: borrador → activa (publicar) → inactiva (retirar). Una plantilla activa no se
 * edita: se crea una versión nueva en borrador que, al publicarse, retira a la anterior.
 */
final class OnboardingTemplateStateMachine extends StateMachine
{
    public const PUBLISH = 'publish';

    public const RETIRE = 'retire';

    public function transitions(): array
    {
        return [
            'draft' => [self::PUBLISH => 'active', self::RETIRE => 'inactive'],
            'active' => [self::RETIRE => 'inactive'],
            'inactive' => [],
        ];
    }
}
