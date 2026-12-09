<?php

namespace App\Modules\Recruiting\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ENT-1 · Entrevista: agendada → realizada | inasistencia | cancelada. Reprogramar mantiene la entrevista agendada con
 * nuevo horario (queda contado en reschedule_count y avisado a todos).
 */
final class InterviewStateMachine extends StateMachine
{
    public function transitions(): array
    {
        return [
            'scheduled' => ['reschedule' => 'scheduled', 'complete' => 'completed', 'no_show' => 'no_show', 'cancel' => 'cancelled'],
            'completed' => [],
            'no_show' => [],
            'cancelled' => [],
        ];
    }
}
