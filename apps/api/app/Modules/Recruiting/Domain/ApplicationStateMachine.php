<?php

namespace App\Modules\Recruiting\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-06 · Postulación: nuevo → en proceso (etapas configurables de la vacante) → oferta → contratado; se descarta
 * (con motivo de catálogo) o se retira desde cualquier estado abierto. Mover de etapa no cambia el estado: es una
 * transición en proceso → en proceso que deja su movimiento en la actividad. Pasar a oferta, volver a proceso y
 * contratar son de M-ENT (oferta aceptada, RN-ATS-08). En base: new, active (en proceso), offer, hired, rejected,
 * withdrawn.
 */
final class ApplicationStateMachine extends StateMachine
{
    public function transitions(): array
    {
        return [
            'new' => ['start-review' => 'active', 'reject' => 'rejected', 'withdraw' => 'withdrawn'],
            'active' => ['move-stage' => 'active', 'to-offer' => 'offer', 'reject' => 'rejected', 'withdraw' => 'withdrawn'],
            'offer' => ['back-to-process' => 'active', 'hire' => 'hired', 'reject' => 'rejected', 'withdraw' => 'withdrawn'],
            'hired' => [],
            'rejected' => [],
            'withdrawn' => [],
        ];
    }
}
