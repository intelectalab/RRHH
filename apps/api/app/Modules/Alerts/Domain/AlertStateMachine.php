<?php

namespace App\Modules\Alerts\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * ALE-1 · ALE-3 · Ciclo de una alerta: abierta → (asignada = reconocida) → pospuesta, resuelta o descartada con motivo.
 * La pospuesta reaparece sola en su fecha (RN-ALE-04); el motor la resuelve si la causa desaparece (RN-ALE-03).
 * Ninguna transición ejecuta acciones sobre personas (RN-ALE-08): solo cambia el estado de la alerta.
 */
final class AlertStateMachine extends StateMachine
{
    public const ASSIGN = 'assign';

    public const SNOOZE = 'snooze';

    public const DISMISS = 'dismiss';

    public const RESOLVE = 'resolve';

    public const WAKE = 'wake';

    public function transitions(): array
    {
        return [
            'open' => [self::ASSIGN => 'acknowledged', self::SNOOZE => 'snoozed', self::DISMISS => 'dismissed', self::RESOLVE => 'resolved'],
            'acknowledged' => [self::ASSIGN => 'acknowledged', self::SNOOZE => 'snoozed', self::DISMISS => 'dismissed', self::RESOLVE => 'resolved'],
            'snoozed' => [self::WAKE => 'open', self::ASSIGN => 'snoozed', self::DISMISS => 'dismissed', self::RESOLVE => 'resolved'],
            'resolved' => [],
            'dismissed' => [],
            'expired' => [],
        ];
    }

    /**
     * Acciones de usuario (sin la reactivación del sistema).
     *
     * @return list<string>
     */
    public function userActions(string $status): array
    {
        return array_values(array_filter($this->allowedActions($status), fn (string $a): bool => $a !== self::WAKE));
    }
}
