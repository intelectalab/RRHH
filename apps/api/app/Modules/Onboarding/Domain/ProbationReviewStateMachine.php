<?php

namespace App\Modules\Onboarding\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ONB-6 · Evaluación del periodo de prueba: pendiente → enviada (el jefe responde y recomienda) → decidida (una persona
 * de RRHH registra la decisión con su autor). RRHH puede decidir sin la evaluación del jefe si el plazo se vence, y
 * cancelarla con motivo (por ejemplo, si la relación laboral terminó antes). Nada se decide de forma automática.
 */
final class ProbationReviewStateMachine extends StateMachine
{
    public const SUBMIT = 'submit';

    public const DECIDE = 'decide';

    public const CANCEL = 'cancel';

    public function transitions(): array
    {
        return [
            'pending' => [self::SUBMIT => 'submitted', self::DECIDE => 'decided', self::CANCEL => 'cancelled'],
            'submitted' => [self::DECIDE => 'decided', self::CANCEL => 'cancelled'],
            'decided' => [],
            'cancelled' => [],
        ];
    }
}
