<?php

namespace App\Modules\Recruiting\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-05 · Vacante: borrador → en aprobación → aprobada → publicada ⇄ pausada → cubierta; se cancela desde cualquier
 * estado abierto. Devolver regresa la vacante al borrador con observaciones. En base: draft, pending_approval,
 * approved, open (publicada), on_hold (pausada), filled (cubierta), cancelled.
 */
final class JobRequisitionStateMachine extends StateMachine
{
    public function transitions(): array
    {
        return [
            'draft' => ['submit' => 'pending_approval', 'cancel' => 'cancelled'],
            'pending_approval' => ['approve' => 'approved', 'return' => 'draft', 'cancel' => 'cancelled'],
            'approved' => ['publish' => 'open', 'cancel' => 'cancelled'],
            'open' => ['hold' => 'on_hold', 'close' => 'filled', 'cancel' => 'cancelled'],
            'on_hold' => ['publish' => 'open', 'close' => 'filled', 'cancel' => 'cancelled'],
            'filled' => [],
            'cancelled' => [],
        ];
    }
}
