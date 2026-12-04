<?php

namespace App\Modules\Scheduling\Domain;

use App\Shared\StateMachine\StateMachine;

/**
 * TUR-4 · TUR-6 · Turno de un trabajador en una fecha.
 *  - planned (borrador): no rige para asistencia ni se notifica (RN-TUR-04); se edita y se cancela libremente.
 *  - publish: pasa a published y se avisa al trabajador.
 *  - change: un turno publicado que se modifica (reasignación o intercambio aprobado) queda changed, con
 *    autor, historial y aviso al afectado (RN-TUR-05).
 *  - cancel: se retira el turno (si estaba publicado, también con aviso).
 *  - replan: una fecha cancelada vuelve a planificarse como borrador.
 */
final class ShiftAssignmentStateMachine extends StateMachine
{
    public const PUBLISH = 'publish';

    public const CHANGE = 'change';

    public const CANCEL = 'cancel';

    public const REPLAN = 'replan';

    public function transitions(): array
    {
        return [
            'planned' => [self::PUBLISH => 'published', self::CANCEL => 'cancelled'],
            'published' => [self::CHANGE => 'changed', self::CANCEL => 'cancelled'],
            'changed' => [self::CHANGE => 'changed', self::CANCEL => 'cancelled'],
            'cancelled' => [self::REPLAN => 'planned'],
        ];
    }

    /** Lo que rige para asistencia y lo que ve el trabajador. */
    public static function inForce(string $status): bool
    {
        return in_array($status, ['published', 'changed'], true);
    }
}
