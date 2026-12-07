<?php

namespace App\Modules\Offboarding\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ME-09 · Proceso de salida. Valores en base (onboarding_processes de tipo offboarding):
 * not_started (Iniciado) → in_progress (En curso) → pending_settlement (Pendiente de liquidación) → completed; se cancela
 * solo antes de la fecha efectiva del cese (RN-OFF-08). «Esperar liquidación» la ejecuta el sistema al quedar completas
 * las tareas obligatorias con la liquidación sin pagar.
 */
final class OffboardingStateMachine extends StateMachine
{
    public const START = 'start';              // planificar

    public const WAIT_SETTLEMENT = 'wait_settlement'; // esperar_liquidacion (sistema)

    public const COMPLETE = 'complete';        // cerrar

    public const CANCEL = 'cancel';            // cancelar

    public function transitions(): array
    {
        return [
            'not_started' => [self::START => 'in_progress', self::CANCEL => 'cancelled'],
            'in_progress' => [self::WAIT_SETTLEMENT => 'pending_settlement', self::COMPLETE => 'completed', self::CANCEL => 'cancelled'],
            'pending_settlement' => [self::COMPLETE => 'completed'],
            'completed' => [],
            'cancelled' => [],
        ];
    }
}
