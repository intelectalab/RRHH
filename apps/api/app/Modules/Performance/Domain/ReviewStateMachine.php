<?php

namespace App\Modules\Performance\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-26 · Evaluación individual: asignada → en progreso → enviada; RRHH la reabre con motivo mientras la campaña sigue
 * en evaluación; la calibración la marca calibrada y la publicación de la campaña la publica; el evaluado da acuse.
 * Se cancela mientras no se envía (RRHH o el cese del evaluado o del evaluador, RN-DES-07). En base: pending,
 * in_progress, submitted, calibrated, published, acknowledged, cancelled («declined» = par propuesto y rechazado).
 */
final class ReviewStateMachine extends StateMachine
{
    public function transitions(): array
    {
        return [
            'pending' => ['start' => 'in_progress', 'submit' => 'submitted', 'cancel' => 'cancelled'],
            'in_progress' => ['submit' => 'submitted', 'cancel' => 'cancelled'],
            'submitted' => ['reopen' => 'in_progress', 'calibrate' => 'calibrated', 'publish' => 'published'],
            'calibrated' => ['publish' => 'published'],
            'published' => ['acknowledge' => 'acknowledged'],
            'acknowledged' => [],
            'declined' => [],
            'cancelled' => [],
        ];
    }
}
