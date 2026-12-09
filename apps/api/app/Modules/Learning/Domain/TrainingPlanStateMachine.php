<?php

namespace App\Modules\Learning\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * LMS-7 · Plan anual: borrador → aprobado → en ejecución (al registrarse la primera capacitación) → cerrado.
 */
final class TrainingPlanStateMachine extends StateMachine
{
    public const APPROVE = 'approve';

    public const START = 'start';

    public const CLOSE = 'close';

    public function transitions(): array
    {
        return [
            'draft' => [self::APPROVE => 'approved'],
            'approved' => [self::START => 'in_progress', self::CLOSE => 'closed'],
            'in_progress' => [self::CLOSE => 'closed'],
            'closed' => [],
        ];
    }

    /**
     * Acciones que se ofrecen a la persona (iniciar la ejecución la hace el sistema).
     *
     * @return list<string>
     */
    public function userActions(string $state): array
    {
        return array_values(array_filter($this->allowedActions($state), fn (string $a): bool => $a !== self::START));
    }
}
