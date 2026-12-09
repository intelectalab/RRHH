<?php

namespace App\Modules\Recruiting\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ENT-2 · Guía y formulario de entrevista versionado: borrador → publicado → retirado. Un formulario publicado no se
 * edita: los cambios van en una versión nueva que, al publicarse, retira a la anterior.
 */
final class ScorecardTemplateStateMachine extends StateMachine
{
    public function transitions(): array
    {
        return [
            'draft' => ['publish' => 'active'],
            'active' => ['retire' => 'retired'],
            'retired' => [],
        ];
    }
}
