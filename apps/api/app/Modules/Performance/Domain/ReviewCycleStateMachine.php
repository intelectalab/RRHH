<?php

namespace App\Modules\Performance\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-25 · Campaña de evaluación: borrador → en evaluación → en calibración → resultados publicados → cerrada; se
 * cancela desde borrador o en evaluación (con motivo). En base: draft, in_progress, calibration, results_published,
 * closed, cancelled («nomination» queda reservado: la propuesta de pares ocurre durante la evaluación).
 */
final class ReviewCycleStateMachine extends StateMachine
{
    public function transitions(): array
    {
        return [
            'draft' => ['launch' => 'in_progress', 'cancel' => 'cancelled'],
            'nomination' => ['launch' => 'in_progress', 'cancel' => 'cancelled'],
            'in_progress' => ['start-calibration' => 'calibration', 'cancel' => 'cancelled'],
            'calibration' => ['publish' => 'results_published'],
            'results_published' => ['close' => 'closed'],
            'closed' => [],
            'cancelled' => [],
        ];
    }
}
